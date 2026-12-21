<?php
	namespace Tests\Feature;

	use App\APIs\HomeAssistantAPI;
	use App\Http\Controllers\HomeAssistantController;
	use App\Http\Controllers\NibeController;
	use App\Models\ActivityLog;
	use App\Models\NibeFeedItem;
	use App\Models\Setting;
	use App\Models\User;
	use App\Services\HiveFeedback;
	use App\Services\RadiatorHeatDemand;
	use App\Services\RoomTemperature;
	use Carbon\CarbonImmutable;
	use Carbon\CarbonInterface;
	use GuzzleHttp\Client;
	use GuzzleHttp\Handler\MockHandler;
	use GuzzleHttp\HandlerStack;
	use GuzzleHttp\Psr7\Response;
	use Illuminate\Support\Arr;
	use Illuminate\Support\Facades\DB;
	use Mockery;
	use PHPUnit\Framework\Attributes\DataProvider;
	use Tests\Support\ControlPanelDatabase;
	use Tests\TestCase;

	class HiveFeedbackTest extends TestCase
	{
		use ControlPanelDatabase;

		protected function setUp() : void
		{
			parent::setUp();
			$this->prepareControlPanelDatabase();
			CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-22 12:00:00 UTC'));
			config()->set('homeAssistant.hiveEntityId', 'climate.petit_pois');
			config()->set('weather.useForecast', false);
			config()->set('nibe.allowBoosts', false);
			config()->set('nibe.loadCompTempOff', 21.5);
			config()->set('nibe.loadCompTempIntermittent', 21);
			config()->set('nibe.loadCompTempOn', 20);
			config()->set('nibe.loadCompTempLevel1', 19);
		}

		protected function tearDown() : void
		{
			CarbonImmutable::setTestNow();
			parent::tearDown();
		}

		public function test_report_and_receipt_both_use_the_live_room_history_limit() : void
		{
			$this->feedback();
			CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinutes(180));
			$this->assertSame(20.8, HiveFeedback::latest()['temperature']);
			CarbonImmutable::setTestNow(CarbonImmutable::now()->addSecond());
			$this->assertNull(HiveFeedback::latest());
			$this->feedback(['payload.last_reported' => CarbonImmutable::now()->subMinutes(180)->subSecond()->toIso8601String()]);
			$this->assertNull(HiveFeedback::latest());
			$this->feedback(['receivedAt' => CarbonImmutable::now()->subMinutes(180)->subSecond()->toIso8601String()]);
			$this->assertNull(HiveFeedback::latest());

			$this->feedback(['payload.last_reported' => CarbonImmutable::now()->subMinutes(20)->toIso8601String()]);
			$setting = Setting::create(['key' => 'control.nibe.roomTemperatureLookbackMinutes', 'value' => '10']);
			$this->assertNull(HiveFeedback::latest());
			$setting->update(['value' => '30']);
			$this->assertNotNull(HiveFeedback::latest());
		}

		#[DataProvider('unusableFeedback')]
		public function test_unusable_reports_are_not_used_for_control(array $changes) : void
		{
			$this->feedback($changes);
			$this->assertNull(HiveFeedback::latest());
		}

		public static function unusableFeedback() : array
		{
			return
			[
				'other thermostat'       => [['payload.entity_id' => 'climate.somewhere_else']],
				'offline'                => [['payload.available' => false]],
				'availability string'    => [['payload.available' => 'true']],
				'unavailable state'      => [['payload.state' => 'unavailable']],
				'unknown state'          => [['payload.state' => 'unknown']],
				'Fahrenheit'             => [['payload.temperature_unit' => '°F']],
				'missing unit'           => [['payload.temperature_unit' => null]],
				'missing report time'    => [['payload.last_reported' => null, 'payload.last_updated' => null]],
				'invalid report time'    => [['payload.last_reported' => 'not a timestamp']],
				'relative timestamp'     => [['payload.last_reported' => 'today']],
				'missing receipt time'   => [['receivedAt' => null]],
				'invalid receipt time'   => [['receivedAt' => 'not a timestamp']],
				'future report'          => [['payload.last_reported' => '2026-11-22T12:01:01+00:00']],
				'future receipt'         => [['receivedAt' => '2026-11-22T12:01:01+00:00']],
			];
		}

		public function test_unchanged_state_is_not_stale_and_older_ha_can_use_last_updated() : void
		{
			$this->feedback(['payload.last_changed' => '2026-11-01T00:00:00+00:00']);
			$this->assertNotNull(HiveFeedback::latest());
			$this->feedback(['payload.last_reported' => null]);
			$this->assertNotNull(HiveFeedback::latest());
			$this->feedback(['payload.last_reported' => '2026-11-22T12:00:01.123456+00:00']);
			$this->assertNotNull(HiveFeedback::latest());
			$this->feedback(['payload.current_temperature' => 'invalid']);
			$this->assertNull(HiveFeedback::latest()['temperature']);
			$this->assertTrue(HiveFeedback::targetConfirmed(30, HiveFeedback::latest()));
			$this->feedback(['payload.target_temperature' => null]);
			$this->assertSame(20.8, HiveFeedback::latest()['temperature']);
			$this->assertFalse(HiveFeedback::targetConfirmed(30, HiveFeedback::latest()));
		}

		public function test_malformed_and_probe_payloads_do_not_break_control() : void
		{
			foreach (['not JSON', 'null', '[]', '{"payload":{"message":"hello"}}'] as $value)
			{
				Setting::updateOrCreate(['key' => HiveFeedback::SETTING_KEY], ['value' => $value]);
				$this->assertNull(HiveFeedback::latest());
			}
		}

		#[DataProvider('roomFallbackCases')]
		public function test_real_heating_calculation_uses_rad_emon_then_hive_then_ufh(?float $rad, ?float $hive, ?float $ufh, bool $staleHive, string $mode, string $source, bool $compensation) : void
		{
			$this->feedback(['payload.current_temperature' => $hive, 'payload.last_reported' => CarbonImmutable::now()->subMinutes($staleHive ? 181 : 0)->toIso8601String()]);
			$this->emon([$rad, $ufh]);
			HiveRoomModeProbe::resetRooms();
			$this->assertSame($mode, HiveRoomModeProbe::calculateHeatingMode(10, 10, 10));
			$this->assertSame($compensation ? 'true' : 'false', Setting::firstWhere('key', 'allowLoadCompensation')->value);
			$reading = json_decode(Setting::firstWhere('key', RoomTemperature::RADIATOR_SOURCE_KEY)->value, true);
			$this->assertSame($source, $reading['source']);
		}

		public static function roomFallbackCases() : array
		{
			return
			[
				'emon wins over colder Hive' => [22, 18, 22, false, 'off', 'emonTH', true],
				'Hive uses radiator bands'   => [null, 20.5, 22, false, 'on', 'Hive', true],
				'stale Hive uses UFH'        => [null, 20.5, 19.8, true, 'intermittent', 'unavailable', true],
				'invalid Hive uses UFH'      => [null, null, 19.8, false, 'intermittent', 'unavailable', true],
				'no rooms uses fallback'     => [null, 20.5, null, true, 'intermittent', 'unavailable', false],
			];
		}

		public function test_hot_water_prediction_uses_hive_without_recording_a_control_source() : void
		{
			$this->feedback(['payload.current_temperature' => 20.5]);
			$this->emon([null, 22]);
			$points = [];
			foreach ([49994 => 10, 40004 => 10, 40067 => 10] as $id => $value)
			{
				$points[] = ['parameterId' => $id, 'value' => $value, 'timestamp' => CarbonImmutable::now()->toIso8601String()];
			}
			$before = Setting::pluck('value', 'key')->all();
			$this->assertTrue(HiveRoomModeProbe::predict($points));
			$this->assertSame($before, Setting::pluck('value', 'key')->all());
		}

		public function test_confirmed_target_skips_the_write_without_needing_a_room_temperature() : void
		{
			$this->feedback(['payload.current_temperature' => null]);
			$this->priority(30);
			$api = Mockery::mock(HomeAssistantAPI::class);
			$api->shouldNotReceive('adjustHiveThermostat');
			$this->app->instance(HomeAssistantAPI::class, $api);
			HomeAssistantController::adjustHiveThermostat();
			$this->assertNull(Setting::firstWhere('key', HiveFeedback::REQUEST_KEY));
			$this->assertSame(1, ActivityLog::where('message', 'like', '%Hive target confirmed; no command needed.%')->count());
		}

		public function test_old_matching_feedback_cannot_acknowledge_intervening_off_and_on_commands() : void
		{
			$this->feedback();
			$this->priority(10);
			$api = Mockery::mock(HomeAssistantAPI::class);
			$api->shouldReceive('adjustHiveThermostat')->once()->with(16);
			$api->shouldReceive('adjustHiveThermostat')->twice()->with(30);
			$this->app->instance(HomeAssistantAPI::class, $api);
			HomeAssistantController::adjustHiveThermostat();

			CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
			$this->priority(30);
			$this->feedback(['payload.last_reported' => '2026-11-22T12:00:00+00:00']);
			HomeAssistantController::adjustHiveThermostat();
			CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
			$this->feedback(['payload.last_reported' => '2026-11-22T12:00:00+00:00']);
			HomeAssistantController::adjustHiveThermostat();

			CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
			$this->feedback();
			HomeAssistantController::adjustHiveThermostat();
			$this->assertSame(1, ActivityLog::where('message', 'like', '%Hive target confirmed; no command needed.%')->count());
		}

		public function test_stale_feedback_retains_repeated_commands() : void
		{
			$this->feedback(['payload.last_reported' => CarbonImmutable::now()->subMinutes(181)->toIso8601String()]);
			$this->priority(30);
			$api = Mockery::mock(HomeAssistantAPI::class);
			$api->shouldReceive('adjustHiveThermostat')->twice()->with(30);
			$this->app->instance(HomeAssistantAPI::class, $api);
			HomeAssistantController::adjustHiveThermostat();
			HomeAssistantController::adjustHiveThermostat();
		}

		public function test_switched_off_thermostat_cannot_confirm_an_on_target() : void
		{
			$this->feedback(['payload.state' => 'off']);
			$this->priority(30);
			$api = Mockery::mock(HomeAssistantAPI::class);
			$api->shouldReceive('adjustHiveThermostat')->once()->with(30);
			$this->app->instance(HomeAssistantAPI::class, $api);
			HomeAssistantController::adjustHiveThermostat();
			$this->assertNotNull(Setting::firstWhere('key', HiveFeedback::REQUEST_KEY));
		}

		public function test_corrupt_command_history_is_replaced_without_trusting_old_confirmation() : void
		{
			$this->feedback();
			Setting::create(['key' => HiveFeedback::REQUEST_KEY, 'value' => 'invalid JSON']);
			$this->priority(30);
			$api = Mockery::mock(HomeAssistantAPI::class);
			$api->shouldReceive('adjustHiveThermostat')->once()->with(30);
			$this->app->instance(HomeAssistantAPI::class, $api);
			HomeAssistantController::adjustHiveThermostat();
			$this->assertSame(30, json_decode(Setting::firstWhere('key', HiveFeedback::REQUEST_KEY)->value, true)['targetTemperature']);
		}

		public function test_failed_write_is_retried_until_a_new_report_confirms_it() : void
		{
			$this->feedback(['payload.target_temperature' => 16]);
			$this->priority(30);
			$api = Mockery::mock(HomeAssistantAPI::class);
			$api->shouldReceive('adjustHiveThermostat')->once()->with(30)->andThrow(new \RuntimeException('Simulated HA connection failure.'));
			$this->app->instance(HomeAssistantAPI::class, $api);
			HomeAssistantController::adjustHiveThermostat();
			$this->assertNotNull(Setting::firstWhere('key', HiveFeedback::REQUEST_KEY));

			CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
			$api = Mockery::mock(HomeAssistantAPI::class);
			$api->shouldReceive('adjustHiveThermostat')->once()->with(30);
			$this->app->instance(HomeAssistantAPI::class, $api);
			HomeAssistantController::adjustHiveThermostat();
			CarbonImmutable::setTestNow(CarbonImmutable::now()->addMinute());
			$this->feedback();
			HomeAssistantController::adjustHiveThermostat();
			$this->assertSame(1, ActivityLog::where('level', 'error')->count());
		}

		#[DataProvider('collectDataOnlyTargets')]
		public function test_collect_data_only_uses_the_on_target_during_heating_even_at_peak(bool $heatRadZone, int $priority, int $expected) : void
		{
			CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-22 16:30:00 Europe/London'));
			config()->set('nibe.dmOverride', true);
			config()->set('nibe.heatRadZone', $heatRadZone);
			config()->set('hive.targetOnTemp', 29);
			RadiatorHeatDemand::record(false);
			$this->priority($priority);
			$setting = Setting::create(['key' => 'control.nibe.collectDataOnly', 'value' => 'true']);

			$api = Mockery::mock(HomeAssistantAPI::class);
			$api->shouldReceive('adjustHiveThermostat')->once()->with($expected)->ordered();
			$api->shouldReceive('adjustHiveThermostat')->once()->with(16)->ordered();
			$this->app->instance(HomeAssistantAPI::class, $api);
			HomeAssistantController::adjustHiveThermostat();
			$this->assertSame($expected, json_decode(Setting::firstWhere('key', HiveFeedback::REQUEST_KEY)->value, true)['targetTemperature']);

			$setting->update(['value' => 'false']);
			HomeAssistantController::adjustHiveThermostat();
			$this->assertSame(16, json_decode(Setting::firstWhere('key', HiveFeedback::REQUEST_KEY)->value, true)['targetTemperature']);
		}

		public static function collectDataOnlyTargets() : array
		{
			return
			[
				'heating with no calculated demand' => [true, 30, 29],
				'heating with Heat Rad Zone off'    => [false, 30, 29],
				'idle'                             => [true, 10, 16],
				'hot water'                        => [true, 20, 16],
			];
		}

		public function test_heat_rad_zone_off_uses_confirmation_and_clears_the_boost_hold() : void
		{
			config()->set('nibe.heatRadZone', false);
			$this->feedback(['payload.target_temperature' => 16]);
			$api = Mockery::mock(HomeAssistantAPI::class);
			$api->shouldNotReceive('adjustHiveThermostat');
			$this->app->instance(HomeAssistantAPI::class, $api);
			HomeAssistantController::adjustHiveThermostat();
			$this->assertFalse(\App\Services\RadiatorHeatDemand::current());
			$this->assertNull(Setting::firstWhere('key', HiveFeedback::REQUEST_KEY));
		}

		public function test_dashboard_and_feedback_show_the_selected_source_and_report_status() : void
		{
			$this->feedback();
			RoomTemperature::recordRadiatorSource(['source' => 'Hive', 'temperature' => 20.8]);
			RoomTemperature::recordRadiatorSource(['source' => 'Hive', 'temperature' => 20.9]);
			$this->assertSame(1, ActivityLog::where('controller', RoomTemperature::class)->count());
			$this->actingAs(User::factory()->create());
			$this->get('/')->assertOk()->assertSee('Last control reading: 20.9°C · Hive');
			$this->get('/settings/hive')->assertOk()->assertSee('Recent report from an available thermostat.')->assertSee('180 minutes');
		}

		private function feedback(array $changes = []) : void
		{
			$value =
			[
				'receivedAt' => CarbonImmutable::now()->toIso8601String(),
				'payload'    =>
				[
					'entity_id'           => 'climate.petit_pois',
					'available'           => true,
					'state'               => 'heat',
					'temperature_unit'    => '°C',
					'current_temperature' => 20.8,
					'target_temperature'  => 30,
					'last_reported'       => CarbonImmutable::now()->toIso8601String(),
					'last_updated'        => CarbonImmutable::now()->toIso8601String(),
				],
			];
			foreach ($changes as $key => $field)
			{
				Arr::set($value, $key, $field);
			}
			Setting::updateOrCreate(['key' => HiveFeedback::SETTING_KEY], ['value' => json_encode($value, JSON_THROW_ON_ERROR)]);
		}

		private function priority(int $priority) : void
		{
			NibeFeedItem::create(
			[
				'parameterId' => 49994,
				'timestamp'   => CarbonImmutable::now()->getTimestamp(),
				'rawValue'    => $priority,
				'syncStatus'  => 'success',
			]);
		}

		private function emon(array $temperatures) : void
		{
			(require database_path('migrations/2023_10_12_122805_create_api_logs_table.php'))->up();
			config()->set('emon.emonHpLocalEndpoint', 'https://emon.example.test');
			config()->set('emon.emonHpLocalReadKey', 'test-key');
			DB::table('emon_feed_maps')->insert(
			[
				['localFeedId' => 1, 'localName' => 'Rad_temperature', 'remoteFeedId' => 101, 'remoteName' => 'Rad_temperature'],
				['localFeedId' => 2, 'localName' => 'UFH_temperature', 'remoteFeedId' => 102, 'remoteName' => 'UFH_temperature'],
			]);
			$responses = new MockHandler();
			foreach ($temperatures as $temperature)
			{
				$data = $temperature === null ? [] : [[CarbonImmutable::now()->getTimestamp() * 1000, $temperature]];
				$responses->append(new Response(200, [], json_encode($data)));
			}
			$stack = HandlerStack::create($responses);
			$this->app->bind(Client::class, function($app, array $parameters) use ($stack)
			{
				return new Client($parameters['config'] + ['handler' => $stack]);
			});
		}
	}

	class HiveRoomModeProbe extends NibeController
	{
		public static function resetRooms() : void
		{
			foreach (['loadCompensationOn', 'loadCompTempOff', 'loadCompTempIntermittent', 'loadCompTempOn', 'loadCompTempLevel1'] as $property)
			{
				static::${$property} = null;
			}
			static::$roomTemperature = null;
		}

		public static function predict(array $points) : ?bool
		{
			return static::hotWaterHeatingRequired($points, CarbonImmutable::now());
		}

		public static function isBoostActive(float $outdoorTemp, float $avgOutdoorTemp) : bool
		{
			return false;
		}

		public static function isPeakImport(CarbonInterface $time, int $leadMinutes = 0) : bool
		{
			return false;
		}

		public static function isReducingDefrosts() : bool
		{
			return false;
		}
	}
