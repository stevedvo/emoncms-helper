<?php
	namespace Tests\Feature;

	use App\Http\Controllers\NibeController;
	use App\Models\ActivityLog;
	use App\Models\Setting;
	use Carbon\CarbonImmutable;
	use GuzzleHttp\Client;
	use GuzzleHttp\Handler\MockHandler;
	use GuzzleHttp\HandlerStack;
	use GuzzleHttp\Psr7\Response;
	use Illuminate\Database\Eloquent\Collection;
	use PHPUnit\Framework\Attributes\DataProvider;
	use Tests\Support\ControlPanelDatabase;
	use Tests\TestCase;

	class HeatingModeOverrideTest extends TestCase
	{
		use ControlPanelDatabase;

		protected function setUp() : void
		{
			parent::setUp();
			$this->prepareControlPanelDatabase();
			(require database_path('migrations/2023_10_12_122805_create_api_logs_table.php'))->up();
			CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-24 12:00:00 UTC'));
			config()->set('nibe.functionUrl', 'https://nibe.example.test/v2');
			config()->set('nibe.deviceId', 'test-device');
			Setting::create(['key' => 'nibe_token_current', 'value' => 'fake-test-token']);
			Setting::create(['key' => 'nibe_token_expiry', 'value' => (string)CarbonImmutable::now()->addHour()->timestamp]);
			$stack = HandlerStack::create(new MockHandler(array_fill(0, 3, new Response(200, [], '{"47011":"modified","47015":"modified"}'))));
			$this->app->bind(Client::class, function($app, array $parameters) use ($stack)
			{
				return new Client($parameters['config'] + ['handler' => $stack]);
			});
			ModeOverrideController::$calculations = 0;
			ModeOverrideController::$targetModes = [];
		}

		protected function tearDown() : void
		{
			CarbonImmutable::setTestNow();
			parent::tearDown();
		}

		#[DataProvider('overrides')]
		public function test_override_is_applied_after_calculation_and_before_dm_target_selection(?string $override, string $expected) : void
		{
			if ($override !== null)
			{
				Setting::create(['key' => 'control.nibe.heatingModeOverride', 'value' => json_encode($override)]);
			}

			ModeOverrideController::dmOverride($this->points());
			$this->assertSame(1, ModeOverrideController::$calculations);
			$this->assertSame([$expected], ModeOverrideController::$targetModes);
			$this->assertSame($expected, Setting::firstWhere('key', 'htgMode')->value);
			$logs = ActivityLog::where('message', 'like', 'Heating Mode Override active:%')->pluck('message')->all();
			$this->assertSame($override === null || $override === 'none' ? [] : ['Heating Mode Override active: calculated mode "extraBoost" replaced with "'.$override.'".'], $logs);
			$this->assertSame([], ActivityLog::where('level', 'error')->pluck('message')->all());
		}

		public static function overrides() : array
		{
			return
			[
				'unset'        => [null, 'extraBoost'],
				'no override'  => ['none', 'extraBoost'],
				'off'          => ['off', 'off'],
				'intermittent' => ['intermittent', 'intermittent'],
				'on'           => ['on', 'on'],
				'boost'        => ['boost', 'boost'],
				'extraBoost'   => ['extraBoost', 'extraBoost'],
			];
		}

		public function test_saved_changes_and_removing_the_override_take_effect_in_the_same_process() : void
		{
			$setting = Setting::create(['key' => 'control.nibe.heatingModeOverride', 'value' => json_encode('boost')]);
			ModeOverrideController::dmOverride($this->points());
			$setting->update(['value' => json_encode('off')]);
			ModeOverrideController::dmOverride($this->points());
			$setting->update(['value' => json_encode('none')]);
			ModeOverrideController::dmOverride($this->points());
			$this->assertSame(['boost', 'off', 'extraBoost'], ModeOverrideController::$targetModes);
			$this->assertSame(3, ModeOverrideController::$calculations);
			$this->assertSame([], ActivityLog::where('level', 'error')->pluck('message')->all());
		}

		private function points() : Collection
		{
			return new Collection(
			[
				40004 => 5,
				40067 => 5,
				40071 => 30,
				40940 => -180,
				43009 => 30,
				47007 => 1,
				47011 => 0,
				47015 => 20,
				49994 => 30,
				44270 => 18,
				48739 => 0,
			]);
		}
	}

	class ModeOverrideController extends NibeController
	{
		public static int $calculations = 0;
		public static array $targetModes = [];

		public static function calculateHeatingMode(int $priority, float $outdoorTemp, float $avgOutdoorTemp) : string
		{
			self::$calculations++;

			return 'extraBoost';
		}

		public static function calculateTargetDm(int $priority, string $htgMode, float $outdoorTemp) : int
		{
			self::$targetModes[] = $htgMode;

			return parent::calculateTargetDm($priority, $htgMode, $outdoorTemp);
		}
	}
