<?php
	namespace Tests\Feature;

	use App\APIs\NibeAPI;
	use App\Http\Controllers\NibeController;
	use App\Models\ActivityLog;
	use App\Models\HolidaySchedule;
	use App\Models\Setting;
	use App\Services\HotWaterControl;
	use App\Services\TariffPeriods;
	use Carbon\CarbonImmutable;
	use Mockery;
	use PHPUnit\Framework\Attributes\DataProvider;
	use RuntimeException;
	use Tests\Support\ControlPanelDatabase;
	use Tests\TestCase;

	class HotWaterControlTest extends TestCase
	{
		use ControlPanelDatabase;

		private array $patches = [];
		private bool $failPatch = false;
		private NibeAPI $api;
		private HotWaterControl $control;

		protected function setUp() : void
		{
			parent::setUp();
			$this->prepareControlPanelDatabase();
			config()->set('nibe.hotWaterControl', true);
			config()->set('weather.useForecast', false);
			$this->at('2026-10-24 10:00');
			$api = Mockery::mock(NibeAPI::class);
			$api->shouldReceive('isReadOnly')->andReturn(false)->byDefault();
			$api->shouldReceive('setParameterData')->andReturnUsing(function(array $parameters)
			{
				$this->patches[] = $parameters;

				if ($this->failPatch)
				{
					throw new RuntimeException('Simulated controller failure.');
				}

				return true;
			});
			$this->control = new HotWaterControl($api);
			$this->api = $api;
		}

		protected function tearDown() : void
		{
			CarbonImmutable::setTestNow();
			parent::tearDown();
		}

		public function test_collect_data_only_suspends_pending_recharge_and_reassesses_when_resumed() : void
		{
			$this->api->shouldReceive('isReadOnly')->andReturn(false, true, false);
			$this->poll(30, 32);
			$this->assertNotNull($this->state()['request']);
			$this->at('2026-10-24 10:05');
			$this->poll(30, 44);
			$this->assertSame([[47041 => 1]], $this->patches);
			$this->assertNull($this->state()['request']);
			$this->assertSame('Hot water control paused by Collect Data Only.', $this->state()['reason']);

			$this->at('2026-10-24 10:10');
			$this->poll(30, 44);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
			$this->assertNull($this->state()['request']);
		}

		public function test_overlapping_zone_holidays_cancel_unstarted_recharges_and_resume_at_the_end() : void
		{
			$now = CarbonImmutable::now('UTC');
			HolidaySchedule::create(
			[
				'starts_at'     => $now,
				'ends_at'       => $now->addHour(),
				'rad_reduction' => 3,
			]);
			HolidaySchedule::create(
			[
				'starts_at'     => $now->addMinutes(5),
				'ends_at'       => $now->addMinutes(20),
				'ufh_reduction' => 0,
			]);

			$this->poll(10, 19);
			$this->assertNotNull($this->state()['request']);
			$this->at('2026-10-24 10:05');
			$this->poll(10, 19);
			$this->assertNull($this->state()['request']);
			$this->assertStringContainsString('both zones are on holiday', $this->state()['reason']);
			$this->at('2026-10-24 10:10');
			$this->poll(10, 19);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);

			$this->at('2026-10-24 10:20');
			$this->poll(10, 19);
			$this->assertSame([[47041 => 1], [47041 => 0], [47041 => 1]], $this->patches);
		}

		public function test_holiday_allows_an_in_progress_recharge_to_finish() : void
		{
			$now = CarbonImmutable::now('UTC');
			HolidaySchedule::create(
			[
				'starts_at'     => $now->addMinutes(5),
				'ends_at'       => $now->addDay(),
				'rad_reduction' => 3,
				'ufh_reduction' => 2,
			]);

			$this->poll(10, 32);
			$this->at('2026-10-24 10:05');
			$this->poll(20, 32);
			$this->assertSame([[47041 => 1]], $this->patches);
			$this->assertNotNull($this->state()['request']['startedAt']);

			$this->at('2026-10-24 11:00');
			$this->poll(10, 41);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
			$this->assertSame('2026-10-24', $this->state()['completed']['afternoon']);
		}

		#[DataProvider('startWindows')]
		public function test_start_windows_thresholds_and_peak_admission(string $time, float $temperature, ?bool $heating, bool $start) : void
		{
			$this->at($time);
			$this->poll(10, $temperature, $heating);
			$this->assertSame([[47041 => $start ? 1 : 0]], $this->patches);
			$this->assertSame($start, $this->state()['request'] !== null);
		}

		public static function startWindows() : array
		{
			return
			[
				'heating permits evening'        => ['2026-10-24 22:00', 36, true, true],
				'quiet evening'                  => ['2026-10-24 22:00', 36, false, true],
				'quiet evening threshold'        => ['2026-10-24 22:00', 37, false, false],
				'early night'                    => ['2026-10-24 00:00', 36, true, true],
				'02:00 overnight check'          => ['2026-10-24 02:00', 36, true, true],
				'after old overnight cutoff'     => ['2026-10-24 02:05', 36, true, true],
				'quiet night permits recharge'   => ['2026-10-24 00:00', 36, false, true],
				'morning dip permits recharge'   => ['2026-10-24 04:30', 36, true, true],
				'early shower without recharge'  => ['2026-10-24 06:45', 36, true, true],
				'last scheduled overnight check' => ['2026-10-24 06:55', 36, false, true],
				'overnight closes at 07:00'       => ['2026-10-24 07:00', 36, true, false],
				'overnight not yet open'         => ['2026-10-24 21:55', 36, true, false],
				'early afternoon'                => ['2026-10-24 10:00', 32, true, true],
				'last early afternoon check'     => ['2026-10-24 12:00', 32, true, true],
				'heating can use last start'     => ['2026-10-24 13:00', 32, true, true],
				'quiet afternoon waits'          => ['2026-10-24 10:00', 32, false, false],
				'quiet afternoon'                => ['2026-10-24 13:00', 32, false, true],
				'scheduler seconds at 13:00'      => ['2026-10-24 13:00:12', 32, false, true],
				'late afternoon risks peak'      => ['2026-10-24 13:05', 32, false, false],
				'ordinary afternoon threshold'   => ['2026-10-24 10:00', 33, true, false],
				'Sunday higher threshold'        => ['2026-10-25 10:00', 36, true, true],
				'Sunday exact threshold'         => ['2026-10-25 10:00', 37, true, false],
				'urgent morning'                 => ['2026-10-24 08:00', 19, true, true],
				'urgent last fitting start'       => ['2026-10-24 13:00', 19, true, true],
				'urgent too close to peak'       => ['2026-10-24 14:30', 19, true, false],
				'urgent during peak'             => ['2026-10-24 18:55', 19, true, false],
				'urgent waits for heating'       => ['2026-10-24 19:00', 19, true, false],
				'urgent unknown demand waits'    => ['2026-10-24 19:00', 19, null, false],
				'normal after actual peak'       => ['2026-11-03 19:00', 32.5, true, false],
				'quiet post-peak waits'          => ['2026-11-03 19:00', 32.5, false, false],
				'unknown post-peak demand'       => ['2026-11-03 19:00', 32.5, null, false],
				'normal before actual peak end'  => ['2026-11-03 18:55', 32.5, false, false],
				'post-peak strict threshold'     => ['2026-11-03 19:00', 33, true, false],
				'post-peak before overnight'     => ['2026-11-03 21:55', 32.5, true, false],
				'quiet waits until overnight'    => ['2026-11-03 21:55', 32.5, false, false],
				'quiet below day threshold'      => ['2026-11-03 22:00', 32.5, false, true],
				'post-peak below overnight only' => ['2026-11-03 21:55', 36, true, false],
				'Sunday post-peak threshold'     => ['2026-11-08 19:00', 36.5, true, false],
				'Sunday fresh drop after peak'   => ['2026-11-08 19:05', 36.5, true, false],
				'Sunday quiet post-peak waits'   => ['2026-11-08 19:00', 36.5, false, false],
				'urgent quiet early afternoon'   => ['2026-11-03 10:00', 19, false, true],
				'urgent quiet before cheap'      => ['2026-11-03 12:55', 19, false, true],
				'urgent quiet after peak'        => ['2026-11-03 19:00', 19, false, true],
				'urgent quiet before overnight'  => ['2026-11-03 21:55', 19, false, true],
				'urgent quiet strict threshold'  => ['2026-11-03 19:00', 20, false, false],
				'Sunday post-peak equality'      => ['2026-11-08 19:00', 37, true, false],
				'urgent strict threshold'        => ['2026-10-24 08:00', 20, true, false],
				'unknown permits overnight'      => ['2026-10-24 22:00', 36, null, true],
				'unknown permits early recharge' => ['2026-10-24 10:00', 32, null, true],
			];
		}

		#[DataProvider('continuousDaytimeStarts')]
		public function test_first_daytime_recharge_uses_continuous_starts_until_the_duration_cutoff(string $time, ?bool $heating, int $duration, bool $expected) : void
		{
			config()->set('nibe.hotWaterDurationMinutes', $duration);
			$this->at('2026-11-02 '.$time);
			$this->poll(10, 32, $heating);
			$this->assertSame($expected ? [[47041 => 1]] : [[47041 => 0]], $this->patches);
			$this->assertSame($expected, $this->state()['request'] !== null);
		}

		public static function continuousDaytimeStarts() : array
		{
			return
			[
				'heating before start'         => ['09:55', true, 120, false],
				'heating earliest start'       => ['10:00', true, 120, true],
				'heating in former gap'        => ['12:30', true, 120, true],
				'unknown demand in former gap' => ['12:30', null, 120, true],
				'quiet waits through gap'      => ['12:30', false, 120, false],
				'quiet starts at 13'           => ['13:00', false, 120, true],
				'heating after cheap start'    => ['13:30', true, 120, true],
				'heating latest start'         => ['14:00', true, 120, true],
				'quiet latest start'           => ['14:00', false, 120, true],
				'latency at latest start'      => ['14:00:45', true, 120, true],
				'heating after cutoff'         => ['14:01', true, 120, false],
				'quiet after cutoff'           => ['14:01', false, 120, false],
				'three-hour latest start'      => ['13:00', true, 180, true],
				'three-hour cutoff'            => ['13:05', true, 180, false],
				'four-hour quiet has no slot'  => ['12:00', false, 240, false],
				'four-hour heating last start' => ['12:00', true, 240, true],
			];
		}

		public function test_temperature_crossing_in_the_former_gap_starts_when_heating_needs_the_cheap_period() : void
		{
			config()->set('nibe.hotWaterDurationMinutes', 120);
			$this->at('2026-11-02 10:00');
			$this->poll(10, 34, true);
			$this->at('2026-11-02 12:30');
			$this->poll(10, 32, true);
			$this->assertSame([[47041 => 0], [47041 => 1]], $this->patches);
		}

		public function test_daytime_cutoff_follows_live_peak_and_duration_settings() : void
		{
			config()->set('nibe.hotWaterDurationMinutes', 120);
			$values = TariffPeriods::settings();
			$values['daily']['peak']['start'] = '17:00';
			Setting::create(['key' => TariffPeriods::KEY, 'value' => json_encode($values)]);
			$this->at('2026-11-02 14:30');
			$this->poll(10, 32, true);
			$this->assertSame([[47041 => 1]], $this->patches);
			$this->assertSame('15:00', TariffPeriods::hotWaterLatestDaytimeStart(CarbonImmutable::now())->format('H:i'));
		}

		public function test_legacy_daytime_finish_settings_do_not_reintroduce_the_gap() : void
		{
			config()->set('nibe.hotWaterDurationMinutes', 120);
			$values = TariffPeriods::settings();
			$values['hot_water']['early']['end'] = '12:00';
			$values['hot_water']['quiet']['end'] = '13:15';
			Setting::create(['key' => TariffPeriods::KEY, 'value' => json_encode($values)]);
			$this->at('2026-11-02 13:30');
			$this->poll(10, 32, true);
			$this->assertSame([[47041 => 1]], $this->patches);
		}

		public function test_a_drop_after_the_daytime_cutoff_waits_until_evening_heating_finishes() : void
		{
			config()->set('nibe.hotWaterDurationMinutes', 120);
			$this->at('2026-11-03 14:00');
			$this->poll(10, 34);
			$this->at('2026-11-03 14:05');
			$this->poll(10, 32.5);
			$this->assertNull($this->state()['request']);
			$this->at('2026-11-03 18:55');
			$this->poll(30, 32.5);
			$this->assertSame([[47041 => 0]], $this->patches);
			$this->at('2026-11-03 19:00');
			$this->control = new HotWaterControl($this->api);
			$this->poll(30, 32.5);
			$this->assertNull($this->state()['request']);
			$this->at('2026-11-03 22:00');
			$this->poll(30, 32.5, true, true);
			$this->assertNull($this->state()['request']);
			$this->at('2026-11-04 00:00');
			$this->poll(30, 32.5, true, true);
			$this->assertSame([[47041 => 0], [47041 => 1]], $this->patches);
			$this->assertSame('overnight:2026-11-04', $this->state()['request']['opportunity']);
			$this->assertSame(0, ActivityLog::where('level', 'error')->count());
		}

		public function test_no_heating_demand_defers_a_late_temperature_drop_until_the_overnight_window() : void
		{
			$this->at('2026-11-06 19:00');
			$this->poll(10, 34.7, false);
			$this->at('2026-11-06 20:00');
			$this->poll(10, 32.5, false);
			$this->assertNull($this->state()['request']);
			$this->assertStringContainsString('waiting until 22:00', $this->state()['reason']);
			$this->at('2026-11-06 21:55');
			$this->poll(10, 32.5, false);
			$this->assertSame([[47041 => 0]], $this->patches);
			$this->at('2026-11-06 22:00');
			$this->poll(10, 32.5, false);
			$this->assertSame([[47041 => 0], [47041 => 1]], $this->patches);
			$this->assertSame('overnight:2026-11-07', $this->state()['request']['opportunity']);
		}

		public function test_a_new_drop_after_peak_waits_until_the_evening_heating_window_ends() : void
		{
			config()->set('nibe.hotWaterDurationMinutes', 120);
			$this->at('2026-11-10 13:10');
			$this->poll(30, 32.4);
			$this->at('2026-11-10 13:15');
			$this->poll(20, 33);
			$this->at('2026-11-10 14:40');
			$this->poll(30, 40);
			$this->assertSame('2026-11-10', $this->state()['completed']['afternoon']);
			$this->at('2026-11-10 19:10');
			$this->poll(30, 22.9, true, true);
			$this->assertNull($this->state()['request']);
			$this->assertStringContainsString('waiting until 22:00', $this->state()['reason']);
			$this->at('2026-11-10 19:15');
			$points = $this->points(30, 19.9);
			$points[2]['value'] = 39.5;
			$this->control->run($points, fn() => true);
			$this->assertNull($this->state()['request']);
			$this->at('2026-11-10 22:00');
			$this->poll(30, 22, true, true);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
			$this->assertStringContainsString('reserved for space heating until 00:00', $this->state()['reason']);
			$this->at('2026-11-11 00:00');
			$this->poll(30, 22, true, true);
			$this->assertSame([[47041 => 1], [47041 => 0], [47041 => 1]], $this->patches);
			$this->assertSame('overnight:2026-11-11', $this->state()['request']['opportunity']);
		}

		public function test_urgent_post_peak_starts_are_allowed_only_when_heating_is_not_expected() : void
		{
			$this->at('2026-11-06 19:00');
			$this->poll(30, 19, true);
			$this->assertNull($this->state()['request']);
			$this->assertStringContainsString('post-peak space heating', $this->state()['reason']);
			$this->at('2026-11-06 19:05');
			$this->poll(10, 19, false);
			$this->assertSame([[47041 => 0], [47041 => 1]], $this->patches);
			$this->assertSame('afternoon:2026-11-06', $this->state()['request']['opportunity']);
		}

		public function test_quiet_evening_wait_follows_the_configured_overnight_start() : void
		{
			$values = TariffPeriods::settings();
			$values['hot_water']['overnight']['start'] = '21:00';
			Setting::create(['key' => TariffPeriods::KEY, 'value' => json_encode($values)]);
			$this->at('2026-11-06 20:55');
			$this->poll(10, 32.5, false);
			$this->assertNull($this->state()['request']);
			$this->assertStringContainsString('waiting until 21:00', $this->state()['reason']);
			$this->at('2026-11-06 21:00');
			$this->poll(10, 32.5, false);
			$this->assertSame([[47041 => 0], [47041 => 1]], $this->patches);
		}

		public function test_an_earlier_afternoon_recharge_does_not_enable_a_post_peak_top_up() : void
		{
			$this->at('2026-11-03 10:00');
			$this->poll(10, 32);
			$this->at('2026-11-03 10:05');
			$this->poll(20, 32);
			$this->at('2026-11-03 12:00');
			$this->poll(10, 40);
			$this->assertSame('2026-11-03', $this->state()['completed']['afternoon']);
			$this->at('2026-11-03 19:00');
			$this->poll(10, 32.5, false);
			$this->assertNull($this->state()['request']);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
			$this->at('2026-11-03 19:05');
			$this->poll(30, 32.5);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
			$this->assertNull($this->state()['request']);
		}

		public function test_post_peak_wait_uses_configured_actual_peak_end_and_overnight_start() : void
		{
			$values = TariffPeriods::settings();
			$values['daily']['peak']['end'] = '20:00';
			$values['hot_water']['overnight']['start'] = '21:00';
			Setting::create(['key' => TariffPeriods::KEY, 'value' => json_encode($values)]);
			config()->set('nibe.peakImportEndOffsetMinutes', -90);
			$this->at('2026-11-03 19:55');
			$this->poll(10, 32.5);
			$this->assertNull($this->state()['request']);
			$this->at('2026-11-03 20:00');
			$this->poll(10, 32.5);
			$this->assertNull($this->state()['request']);
			$this->at('2026-11-03 21:00');
			$this->poll(10, 34);
			$this->assertSame([[47041 => 0], [47041 => 1]], $this->patches);
			$this->assertSame('overnight:2026-11-04', $this->state()['request']['opportunity']);
		}

		public function test_a_saving_session_blocks_an_urgent_post_peak_start_until_it_can_fit() : void
		{
			config()->set('nibe.hotWaterDurationMinutes', 120);
			$values = TariffPeriods::settings();
			$values['extra'] = [['name' => 'Evening saving', 'type' => 'peak', 'start' => '2026-11-03T20:00', 'end' => '2026-11-03T21:00']];
			Setting::create(['key' => TariffPeriods::KEY, 'value' => json_encode($values)]);
			$this->at('2026-11-03 19:00');
			$this->poll(10, 19, false);
			$this->assertNull($this->state()['request']);
			$this->at('2026-11-03 21:00');
			$this->poll(10, 19, false);
			$this->assertSame([[47041 => 0], [47041 => 1]], $this->patches);
		}

		public function test_a_manual_post_peak_recharge_finishes_and_returns_to_economy() : void
		{
			config()->set('nibe.hotWaterDurationMinutes', 120);
			$this->at('2026-11-03 19:00');
			$this->poll(20, 32.5);
			$this->at('2026-11-03 22:00');
			$this->poll(20, 36);
			$this->at('2026-11-03 22:15');
			$this->poll(20, 38);
			$this->assertSame([], $this->patches);
			$this->assertStringContainsString('still running beyond its expected duration', $this->state()['reason']);
			$this->at('2026-11-03 22:20');
			$this->poll(30, 40);
			$this->assertSame([[47041 => 0]], $this->patches);
			$this->assertArrayNotHasKey('overnight', $this->state()['completed']);
		}

		public function test_request_waits_for_start_and_running_cycle_survives_boundaries_and_restart() : void
		{
			$this->at('2026-10-24 22:00');
			$this->poll(10, 36, false);
			$this->at('2026-10-24 22:05');
			$this->poll(10, 36, false);
			$this->assertSame([[47041 => 1]], $this->patches);
			$this->at('2026-10-24 22:10');
			$this->poll(20, 37);
			$this->at('2026-10-25 00:05');
			$this->control = new HotWaterControl($this->api);
			$this->poll(20, 40);
			$this->assertSame([[47041 => 1]], $this->patches);
			$this->at('2026-10-25 01:00');
			$this->poll(30, 44);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
			$this->assertSame('2026-10-25', $this->state()['completed']['overnight']);
			$this->at('2026-10-25 01:35');
			$this->poll(10, 36);
			$this->assertCount(2, $this->patches);
			$this->assertNull($this->state()['request']);
		}

		#[DataProvider('earlyShowerTemperatures')]
		public function test_completed_overnight_recharge_is_not_repeated_after_an_early_shower(float $temperature) : void
		{
			$this->at('2026-10-24 22:00');
			$this->poll(30, 36);
			$this->at('2026-10-24 22:05');
			$this->poll(20, 36);
			$this->at('2026-10-25 00:30');
			$this->poll(30, 44);
			$this->assertSame('2026-10-25', $this->state()['completed']['overnight']);
			$this->at('2026-10-25 06:45');
			$this->poll(30, $temperature);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
			$this->assertSame('Overnight recharge opportunity already completed.', $this->state()['reason']);
			$this->at('2026-10-25 22:00');
			$this->poll(30, 36);
			$this->assertSame([47041 => 1], $this->patches[2]);
			$this->assertSame('overnight:2026-10-26', $this->state()['request']['opportunity']);
		}

		public static function earlyShowerTemperatures() : array
		{
			return ['below overnight threshold' => [36], 'below urgent threshold' => [19]];
		}

		public function test_late_overnight_recharge_starts_even_when_it_will_overlap_morning_cosy() : void
		{
			$this->at('2026-10-25 03:55');
			$this->control->run($this->points(30, 36), function()
			{
				throw new RuntimeException('A recharge outside the evening window does not need a heating prediction.');
			});
			$this->assertSame([[47041 => 1]], $this->patches);
			$this->assertSame(0, ActivityLog::where('level', 'error')->count());
		}

		#[DataProvider('reservedEveningScenarios')]
		public function test_evening_heating_reserves_the_window_until_midnight(float $temperature, ?bool $demand) : void
		{
			$this->at('2026-11-06 22:00');
			$this->poll(10, $temperature, false, $demand);
			$this->assertSame([[47041 => 0]], $this->patches);
			$this->assertStringContainsString('reserved for space heating until 00:00', $this->state()['reason']);
			$this->at('2026-11-06 23:55');
			$this->control = new HotWaterControl($this->api);
			$this->poll(10, $temperature, false, false);
			$this->assertNull($this->state()['request']);
			$this->at('2026-11-07 00:00');
			$this->poll(30, $temperature, true, true);
			$this->assertSame([[47041 => 0], [47041 => 1]], $this->patches);
			$this->assertSame('overnight:2026-11-07', $this->state()['request']['opportunity']);
		}

		public static function reservedEveningScenarios() : array
		{
			return
			[
				'normal recharge'   => [36, true],
				'urgent recharge'   => [19, true],
				'unknown heating'   => [36, null],
			];
		}

		#[DataProvider('unstartedRequestResponses')]
		public function test_an_urgent_post_peak_request_is_cancelled_if_heating_becomes_required_before_it_starts(bool $failedPatch) : void
		{
			config()->set('nibe.hotWaterDurationMinutes', 120);
			$this->at('2026-11-06 20:00');
			$this->failPatch = $failedPatch;
			$this->poll(10, 19, false, false);
			$this->assertSame([[47041 => 1]], $this->patches);
			$this->at('2026-11-06 20:05');
			$this->failPatch = false;
			$this->poll(30, 19, true, true);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
			$this->assertNull($this->state()['request']);
			$this->assertStringContainsString('post-peak space heating', $this->state()['reason']);
		}

		public static function unstartedRequestResponses() : array
		{
			return ['accepted request' => [false], 'ambiguous response' => [true]];
		}

		public function test_evening_reservation_follows_an_edited_window_that_ends_after_midnight() : void
		{
			$values = TariffPeriods::settings();
			$values['daily']['evening'] = ['start' => '23:00', 'end' => '02:00'];
			Setting::create(['key' => TariffPeriods::KEY, 'value' => json_encode($values)]);
			$this->at('2026-11-06 22:00');
			$this->poll(10, 36, false, true);
			$this->assertNull($this->state()['request']);
			$this->at('2026-11-07 01:55');
			$this->poll(30, 36, false, true);
			$this->assertStringContainsString('reserved for space heating until 02:00', $this->state()['reason']);
			$this->at('2026-11-07 02:00');
			$this->poll(30, 36, false, true);
			$this->assertSame([[47041 => 0], [47041 => 1]], $this->patches);
		}

		public function test_late_overnight_recharge_continues_beyond_07_and_is_recorded_against_its_night() : void
		{
			$this->at('2026-10-25 06:45');
			$this->poll(30, 36);
			$this->at('2026-10-25 06:50');
			$this->poll(20, 36);
			$this->at('2026-10-25 07:30');
			$this->poll(20, 40);
			$this->assertSame([[47041 => 1]], $this->patches);
			$this->at('2026-10-25 08:30');
			$this->poll(30, 44);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
			$this->assertSame('2026-10-25', $this->state()['completed']['overnight']);
			$this->assertArrayNotHasKey('afternoon', $this->state()['completed']);
		}

		public function test_never_requests_economy_while_priority_is_20_even_when_disabled_or_overlong() : void
		{
			$this->poll(20, 30);
			config()->set('nibe.hotWaterControl', false);
			$this->at('2026-10-24 18:00');
			$this->poll(20, 42);
			$this->assertSame([], $this->patches);
			$this->assertTrue(HotWaterControl::handlesControl());
			$this->at('2026-10-24 18:05');
			$this->poll(10, 44);
			$this->assertSame([[47041 => 0]], $this->patches);
			$this->at('2026-10-24 18:10');
			$this->poll(10, 44);
			$this->assertFalse(HotWaterControl::handlesControl());
			$this->assertCount(1, $this->patches);
		}

		public function test_economy_and_unchanged_decisions_are_not_repeated() : void
		{
			$this->poll(10, 40);
			$this->at('2026-10-24 10:05');
			$this->poll(10, 40);
			$this->assertSame([[47041 => 0]], $this->patches);
			$this->assertSame(1, ActivityLog::count());
		}

		public function test_adopting_an_external_run_invalidates_the_old_economy_confirmation() : void
		{
			$this->poll(10, 40);
			$this->at('2026-10-24 10:05');
			$this->poll(20, 32);
			$this->assertSame([[47041 => 0]], $this->patches);
			$this->at('2026-10-24 12:00');
			$this->poll(10, 44);
			$this->assertSame([[47041 => 0], [47041 => 0]], $this->patches);
			$this->assertSame([], $this->state()['completed']);
		}

		public function test_failed_standard_patch_is_retried_without_recording_success() : void
		{
			$this->failPatch = true;
			$this->poll(10, 32);
			$this->assertNull($this->state()['mode']);
			$this->assertSame(1, $this->state()['pendingMode']);
			$this->assertNotNull($this->state()['request']);
			$this->failPatch = false;
			$this->at('2026-10-24 10:05');
			$this->poll(10, 32);
			$this->assertSame(1, $this->state()['mode']);
			$this->assertNull($this->state()['pendingMode']);
			$this->assertSame([[47041 => 1], [47041 => 1]], $this->patches);
		}

		public function test_failed_restore_is_retried_before_completing_the_opportunity() : void
		{
			$this->poll(10, 32);
			$this->at('2026-10-24 10:05');
			$this->poll(20, 32);
			$this->failPatch = true;
			$this->at('2026-10-24 12:00');
			$this->poll(30, 44);
			$this->assertSame([], $this->state()['completed']);
			$this->assertSame(1, $this->state()['mode']);
			$this->failPatch = false;
			$this->at('2026-10-24 12:05');
			$this->poll(30, 44);
			$this->assertSame('2026-10-24', $this->state()['completed']['afternoon']);
			$this->assertSame([[47041 => 1], [47041 => 0], [47041 => 0]], $this->patches);
		}

		public function test_ambiguous_start_followed_by_production_still_restores_economy() : void
		{
			$this->poll(10, 40);
			$this->failPatch = true;
			$this->at('2026-10-24 10:05');
			$this->poll(10, 32);
			$this->failPatch = false;
			$this->at('2026-10-24 10:10');
			$this->poll(20, 32);
			$this->at('2026-10-24 12:00');
			$this->poll(10, 44);
			$this->assertSame([[47041 => 0], [47041 => 1], [47041 => 0]], $this->patches);
		}

		public function test_failed_start_times_out_without_consuming_an_opportunity() : void
		{
			$this->poll(10, 32);
			$this->at('2026-10-24 10:30');
			$this->poll(10, 32);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
			$this->assertNull($this->state()['request']);
			$this->assertSame([], $this->state()['completed']);
			$this->at('2026-10-24 10:35');
			$this->poll(10, 32);
			$this->assertCount(2, $this->patches);
			$this->at('2026-10-24 11:00');
			$this->poll(10, 32);
			$this->assertSame([47041 => 1], $this->patches[2]);
		}

		public function test_a_failed_start_is_not_retried_when_it_would_enter_peak() : void
		{
			$this->failPatch = true;
			$this->at('2026-10-24 13:00');
			$this->poll(10, 19);
			$this->failPatch = false;
			$this->at('2026-10-24 13:05');
			$this->poll(10, 19);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
			$this->assertNull($this->state()['request']);
		}

		public function test_economy_failure_is_retried_and_does_not_record_a_success() : void
		{
			$this->failPatch = true;
			$this->poll(10, 40);
			$this->assertNull($this->state()['mode']);
			$this->assertSame(0, $this->state()['pendingMode']);
			$this->failPatch = false;
			$this->at('2026-10-24 10:05');
			$this->poll(10, 40);
			$this->assertSame([[47041 => 0], [47041 => 0]], $this->patches);
			$this->assertSame(0, $this->state()['mode']);
		}

		public function test_running_recharge_is_not_stopped_at_the_tariff_peak() : void
		{
			$this->at('2026-10-24 13:00');
			$this->poll(10, 32, false);
			$this->at('2026-10-24 13:05');
			$this->poll(20, 32);
			$this->at('2026-10-24 16:05');
			$this->poll(20, 42);
			$this->assertSame([[47041 => 1]], $this->patches);
		}

		public function test_clock_change_does_not_offer_a_completed_overnight_opportunity_twice() : void
		{
			CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-25T00:00:00Z'));
			$this->poll(10, 36);
			CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-25T00:05:00Z'));
			$this->poll(20, 36);
			CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-25T00:30:00Z'));
			$this->poll(10, 44);
			CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-25T01:05:00Z'));
			$this->poll(10, 36);
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
		}

		#[DataProvider('unusableReadings')]
		public function test_missing_stale_invalid_and_future_readings_never_cause_writes(string $kind) : void
		{
			$points = $this->points(10, 32);

			if ($kind === 'missing')
			{
				unset($points[1]);
			}
			elseif ($kind === 'invalid')
			{
				$points[0]['value'] = 'unknown';
			}
			elseif ($kind === 'unknown priority')
			{
				$points[0]['value'] = 99;
			}
			elseif ($kind === 'stale')
			{
				foreach ($points as &$point)
				{
					$point['timestamp'] = CarbonImmutable::now()->subMinutes(11)->toIso8601String();
				}
				unset($point);
			}
			else
			{
				$points[0]['timestamp'] = CarbonImmutable::now()->addMinute()->toIso8601String();
			}

			$this->control->run($points, fn() => true);
			$this->assertSame([], $this->patches);
		}

		public static function unusableReadings() : array
		{
			return ['missing' => ['missing'], 'invalid' => ['invalid'], 'unknown priority' => ['unknown priority'], 'stale' => ['stale'], 'future' => ['future']];
		}

		public function test_old_unchanged_priority_and_charging_values_are_usable_in_a_live_poll() : void
		{
			$points = $this->points(30, 32);

			foreach ($points as &$point)
			{
				$point['timestamp'] = CarbonImmutable::now()->subHours(3)->toIso8601String();
			}
			unset($point);
			$points[] = ['parameterId' => 40940, 'value' => -166, 'timestamp' => CarbonImmutable::now()->subMinute()->toIso8601String()];
			$this->control->run($points, fn() => true);
			$this->assertSame([[47041 => 1]], $this->patches);
			$this->assertNotNull($this->state()['request']);
		}

		public function test_a_recent_setting_change_does_not_make_old_live_telemetry_fresh() : void
		{
			$points = $this->points(30, 32);

			foreach ($points as &$point)
			{
				$point['timestamp'] = CarbonImmutable::now()->subHours(3)->toIso8601String();
			}
			unset($point);
			$points[] = ['parameterId' => 47041, 'value' => 0, 'timestamp' => CarbonImmutable::now()->toIso8601String()];
			$this->control->run($points, fn() => true);
			$this->assertSame([], $this->patches);
		}

		public function test_a_poll_held_too_long_before_evaluation_cannot_change_the_controller() : void
		{
			$this->control->run($this->points(30, 32), fn() => true, null, CarbonImmutable::now()->subMinutes(11));
			$this->assertSame([], $this->patches);
		}

		public function test_identical_decisions_still_record_the_latest_evaluation_time() : void
		{
			$this->poll(10, 40);
			$first = $this->state()['lastEvaluatedAt'];
			$this->at('2026-10-24 10:05');
			$this->poll(10, 40);
			$this->assertGreaterThan($first, $this->state()['lastEvaluatedAt']);
			$this->assertSame(CarbonImmutable::now()->getTimestamp(), $this->state()['lastPolledAt']);
			$this->assertSame(1, ActivityLog::count());
			$this->assertSame([[47041 => 0]], $this->patches);
		}

		public function test_recorded_clock_change_night_starts_when_below_threshold_arrives_after_02() : void
		{
			// Real source change times from the first trial; the priority stayed at heating overnight.
			CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-25T01:00:00Z'));
			$points =
			[
				['parameterId' => 49994, 'value' => 30, 'timestamp' => '2026-10-25T00:18:41Z'],
				['parameterId' => 40014, 'value' => 37, 'timestamp' => '2026-10-25T00:09:12Z'],
				['parameterId' => 40940, 'value' => -158, 'timestamp' => '2026-10-25T00:54:40Z'],
			];
			$this->control->run($points, fn() => true);
			$this->assertStringContainsString('start threshold of 37', $this->state()['reason']);
			CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-10-25T02:05:00Z'));
			$points[1] = ['parameterId' => 40014, 'value' => 36.5, 'timestamp' => '2026-10-25T01:59:55Z'];
			$this->control->run($points, fn() => true);
			$this->assertStringContainsString('Overnight recharge below 37', $this->state()['reason']);
			$this->assertSame([[47041 => 0], [47041 => 1]], $this->patches);
			$this->assertSame('overnight:2026-10-25', $this->state()['request']['opportunity']);
		}

		public function test_old_non_hot_water_sample_cannot_complete_an_observed_run() : void
		{
			$this->poll(20, 32);
			$points = $this->points(10, 44);
			$this->control->run($points, fn() => true);
			$this->assertSame([], $this->patches);
			$this->assertNotNull($this->state()['request']);
		}

		public function test_manual_mode_readback_is_reconciled_without_trusting_pre_patch_values() : void
		{
			$this->poll(10, 40);
			$this->at('2026-10-24 10:05');
			$points = $this->points(10, 40);
			$points[] = ['parameterId' => 47041, 'value' => 1, 'timestamp' => CarbonImmutable::now()->toIso8601String()];
			$this->control->run($points, fn() => true);
			$this->assertSame([[47041 => 0], [47041 => 0]], $this->patches);
		}

		public function test_fresh_readback_can_resolve_an_ambiguous_restore_response() : void
		{
			$this->failPatch = true;
			$this->poll(10, 40);
			$this->failPatch = false;
			$this->at('2026-10-24 10:05');
			$points = $this->points(10, 40);
			$points[] = ['parameterId' => 47041, 'value' => 0, 'timestamp' => CarbonImmutable::now()->toIso8601String()];
			$this->control->run($points, fn() => true);
			$this->assertSame([[47041 => 0]], $this->patches);
			$this->assertSame(0, $this->state()['mode']);
			$this->assertNull($this->state()['pendingMode']);
		}

		public function test_disabling_an_unstarted_request_cleans_up_before_legacy_control() : void
		{
			Setting::create(['key' => 'hotWaterSet', 'value' => 'true']);
			$this->poll(10, 32);
			config()->set('nibe.hotWaterControl', false);
			$this->at('2026-10-24 10:05');
			$this->poll(10, 32);
			$this->assertTrue(HotWaterControl::handlesControl());
			$this->at('2026-10-24 10:10');
			$this->poll(10, 32);
			$this->assertFalse(HotWaterControl::handlesControl());
			$this->assertSame('false', Setting::where('key', 'hotWaterSet')->value('value'));
			$this->assertSame([[47041 => 1], [47041 => 0]], $this->patches);
		}

		public function test_out_of_order_hot_water_priority_does_not_confirm_a_new_start() : void
		{
			$this->poll(10, 32);
			$this->at('2026-10-24 10:05');
			$points = $this->points(20, 32);
			$points[0]['timestamp'] = CarbonImmutable::now()->subMinutes(6)->toIso8601String();
			$this->control->run($points, fn() => true);
			$this->assertNull($this->state()['request']['startedAt']);
			$this->assertSame([[47041 => 1]], $this->patches);
		}

		#[DataProvider('urgentTopReadings')]
		public function test_urgent_recharge_requires_the_top_temperature_below_its_limit(mixed $top, ?float $limit, bool $starts) : void
		{
			if ($limit !== null)
			{
				Setting::create(['key' => 'control.nibe.hotWaterUrgentTopTemperature', 'value' => json_encode($limit)]);
			}

			$this->at('2026-11-06 19:00');
			$points = $this->points(10, 19);
			if ($top === null)
			{
				unset($points[2]);
			}
			else
			{
				$points[2]['value'] = $top;
			}

			$this->control->run($points, fn() => false);
			$this->assertSame([[47041 => $starts ? 1 : 0]], $this->patches);
			$this->assertSame($starts, $this->state()['request'] !== null);
		}

		public static function urgentTopReadings() : array
		{
			return
			[
				'below default limit' => [37.9, null, true],
				'exactly at limit'    => [38.0, null, false],
				'above limit'         => [39.0, null, false],
				'missing top'         => [null, null, false],
				'invalid top'         => ['unknown', null, false],
				'implausible top'     => [-20.0, null, false],
				'raised saved limit'  => [39.0, 39.5, true],
			];
		}

		public function test_normal_overnight_recharge_can_start_without_a_top_reading() : void
		{
			$this->at('2026-11-06 22:00');
			$points = $this->points(10, 19);
			unset($points[2]);
			$this->control->run($points, fn() => false);
			$this->assertSame([[47041 => 1]], $this->patches);
			$this->assertStringContainsString('Overnight recharge below 37°C', $this->state()['reason']);
		}

		public function test_urgent_recharge_can_override_a_used_opportunity_but_has_a_recovery_interval() : void
		{
			$this->poll(10, 32);
			$this->at('2026-10-24 10:05');
			$this->poll(20, 32);
			$this->at('2026-10-24 11:00');
			$this->poll(10, 44);
			$this->at('2026-10-24 11:05');
			$points = $this->points(10, 19);
			$points[1]['timestamp'] = '2026-10-24T09:59:00Z';
			$this->control->run($points, fn() => true);
			$this->assertCount(2, $this->patches);
			$this->at('2026-10-24 11:30');
			$this->poll(10, 19);
			$this->assertSame([47041 => 1], $this->patches[2]);
		}

		#[DataProvider('repeatAfternoonScenarios')]
		public function test_repeat_afternoon_top_ups_use_the_day_threshold_and_peak_guard(string $date, string $time, float $temperature, ?bool $heating, int $duration, bool $expected) : void
		{
			config()->set('nibe.hotWaterDurationMinutes', $duration);
			$this->at($date.' 10:00');
			$this->poll(30, 32);
			$this->at($date.' 10:05');
			$this->poll(20, 32);
			$this->at($date.' 12:00');
			$this->poll(30, 44);
			$this->at($date.' '.$time);
			$this->poll(30, $temperature, $heating);
			$this->assertSame($expected ? [[47041 => 1], [47041 => 0], [47041 => 1]] : [[47041 => 1], [47041 => 0]], $this->patches);
			$this->assertSame($expected, $this->state()['request'] !== null);
		}

		public static function repeatAfternoonScenarios() : array
		{
			return
			[
				'heating at 12:35'         => ['2026-10-24', '12:35', 32, true, 120, true],
				'no heating before 13:00'  => ['2026-10-24', '12:35', 32, false, 120, false],
				'no heating at 13:00'      => ['2026-10-24', '13:00', 32, false, 120, true],
				'urgent before 13:00'      => ['2026-10-24', '12:35', 19, false, 120, true],
				'unknown heating demand'   => ['2026-10-24', '12:35', 32, null, 120, true],
				'late shower at 13:55'     => ['2026-10-24', '13:55', 32, true, 120, true],
				'normal repeat at 14:00'   => ['2026-10-24', '14:00', 32, false, 120, true],
				'after repeat cutoff'     => ['2026-10-24', '14:05', 32, true, 120, false],
				'Sunday threshold'        => ['2026-10-25', '13:30', 36, true, 120, true],
				'Sunday exact threshold'  => ['2026-10-25', '13:30', 37, true, 120, false],
				'weekday exact threshold' => ['2026-10-24', '13:30', 33, true, 120, false],
				'long run risks peak'     => ['2026-10-24', '13:05', 32, true, 180, false],
				'long run fits peak'      => ['2026-10-24', '12:55', 32, true, 180, true],
				'urgent cutoff unchanged' => ['2026-10-24', '14:00', 19, true, 120, true],
			];
		}

		public function test_a_new_low_temperature_after_completion_bypasses_the_recovery_delay() : void
		{
			config()->set('nibe.hotWaterDurationMinutes', 120);
			$this->at('2026-10-25 11:45');
			$this->poll(30, 36);
			$this->at('2026-10-25 11:50');
			$this->poll(20, 36);
			$this->at('2026-10-25 13:45');
			$points = $this->points(30, 36);
			// The controller finished at 13:40 and a shower lowered the temperature at 13:42,
			// before the app observed completion at 13:45.
			$points[0]['timestamp'] = '2026-10-25T13:40:00Z';
			$points[1]['timestamp'] = '2026-10-25T13:42:00Z';
			$this->control->run($points, fn() => true);
			$this->at('2026-10-25 13:50');
			$this->control->run($points, function()
			{
				throw new RuntimeException('Repeat afternoon top-ups must not depend on heating predictions.');
			});
			$this->assertSame([[47041 => 1], [47041 => 0], [47041 => 1]], $this->patches);
			$this->assertSame(0, ActivityLog::where('level', 'error')->count());
		}

		public function test_quiet_repeat_top_ups_follow_the_configured_afternoon_start() : void
		{
			config()->set('nibe.hotWaterDurationMinutes', 120);
			$values = TariffPeriods::settings();
			$values['hot_water']['quiet']['start'] = '14:00';
			Setting::create(['key' => TariffPeriods::KEY, 'value' => json_encode($values)]);
			$this->poll(30, 32);
			$this->at('2026-10-24 10:05');
			$this->poll(20, 32);
			$this->at('2026-10-24 12:00');
			$this->poll(10, 44);
			$this->at('2026-10-24 13:30');
			$this->poll(10, 32, false);
			$this->assertNull($this->state()['request']);
			$this->assertStringContainsString('waiting until 14:00', $this->state()['reason']);
			$this->at('2026-10-24 14:00');
			$this->poll(10, 32, false);
			$this->assertSame([[47041 => 1], [47041 => 0], [47041 => 1]], $this->patches);
		}

		public function test_multiple_afternoon_top_ups_can_complete_on_the_same_day() : void
		{
			config()->set('nibe.hotWaterDurationMinutes', 120);
			$this->poll(30, 32);
			$this->at('2026-10-24 10:05');
			$this->poll(20, 32);
			$this->at('2026-10-24 11:00');
			$this->poll(30, 44);
			$this->at('2026-10-24 11:10');
			$this->poll(30, 32);
			$this->at('2026-10-24 11:15');
			$this->poll(20, 32);
			$this->at('2026-10-24 12:30');
			$this->poll(30, 44);
			$this->at('2026-10-24 12:35');
			$this->poll(30, 32);
			$this->assertSame([[47041 => 1], [47041 => 0], [47041 => 1], [47041 => 0], [47041 => 1]], $this->patches);
			$this->assertSame('afternoon:2026-10-24', $this->state()['request']['opportunity']);
		}

		public function test_shorter_duration_allows_a_later_afternoon_start_and_ignores_heating_peak_offsets() : void
		{
			config()->set('nibe.hotWaterDurationMinutes', 120);
			config()->set('nibe.peakImportEndOffsetMinutes', -25);
			$this->at('2026-10-24 14:00');
			$this->poll(10, 32, false);
			$this->assertSame([[47041 => 1]], $this->patches);
		}

		public function test_a_saving_session_defers_a_new_recharge_that_would_overlap_it() : void
		{
			$values = TariffPeriods::settings();
			$values['extra'] = [['name' => 'Saving', 'type' => 'peak', 'start' => '2026-10-24T14:00', 'end' => '2026-10-24T15:00']];
			Setting::create(['key' => TariffPeriods::KEY, 'value' => json_encode($values)]);
			$this->at('2026-10-24 11:05');
			$this->poll(10, 19, false);
			$this->assertSame([[47041 => 0]], $this->patches);
			$this->assertNull($this->state()['request']);
		}

		public function test_extra_cheap_offer_can_allow_hot_water_outside_its_normal_quiet_window() : void
		{
			$values = TariffPeriods::settings();
			$values['daily']['peak'] = ['start' => '19:00', 'end' => '22:00'];
			$values['hot_water']['quiet']['start'] = '17:00';
			$values['extra'] = [['name' => 'Extra cheap', 'type' => 'cheap', 'start' => '2026-10-24T15:00', 'end' => '2026-10-24T16:00']];
			Setting::create(['key' => TariffPeriods::KEY, 'value' => json_encode($values)]);
			$this->at('2026-10-24 14:55');
			$this->poll(10, 32, false);
			$this->assertNull($this->state()['request']);
			$this->at('2026-10-24 15:00');
			$this->poll(10, 32, false);
			$this->assertSame([[47041 => 0], [47041 => 1]], $this->patches);
		}

		public function test_hot_water_start_preferences_are_read_from_saved_tariff_settings() : void
		{
			$values = TariffPeriods::settings();
			$values['hot_water']['overnight'] = ['start' => '21:00', 'end' => '08:00'];
			Setting::create(['key' => TariffPeriods::KEY, 'value' => json_encode($values)]);
			$this->at('2026-10-24 21:05');
			$this->poll(10, 36, true);
			$this->assertSame([[47041 => 1]], $this->patches);
			$this->assertSame('overnight:2026-10-25', $this->state()['request']['opportunity']);
		}

		private function poll(int $priority, float $temperature, ?bool $heating = true, ?bool $eveningHeating = false) : void
		{
			$this->control->run($this->points($priority, $temperature), fn($time, ?array $window = null) => $window === null ? $heating : $eveningHeating);
		}

		private function points(int $priority, float $temperature) : array
		{
			return
			[
				['parameterId' => 49994, 'value' => $priority, 'timestamp' => CarbonImmutable::now()->toIso8601String()],
				['parameterId' => 40014, 'value' => $temperature, 'timestamp' => CarbonImmutable::now()->toIso8601String()],
				['parameterId' => 40013, 'value' => max(37, $temperature), 'timestamp' => CarbonImmutable::now()->toIso8601String()],
			];
		}

		private function at(string $time) : void
		{
			CarbonImmutable::setTestNow(CarbonImmutable::parse($time, 'Europe/London'));
		}

		private function state() : array
		{
			return json_decode(Setting::where('key', HotWaterControl::STATE_KEY)->value('value'), true, 512, JSON_THROW_ON_ERROR);
		}
	}
