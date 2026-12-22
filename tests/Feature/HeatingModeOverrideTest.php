<?php
	namespace Tests\Feature;

	use App\Http\Controllers\NibeController;
	use App\Models\ActivityLog;
	use App\Models\Setting;
	use Carbon\CarbonImmutable;
	use GuzzleHttp\Client;
	use GuzzleHttp\Handler\MockHandler;
	use GuzzleHttp\HandlerStack;
	use GuzzleHttp\Middleware;
	use GuzzleHttp\Psr7\Response;
	use Illuminate\Database\Eloquent\Collection;
	use PHPUnit\Framework\Attributes\DataProvider;
	use Tests\Support\ControlPanelDatabase;
	use Tests\TestCase;

	class HeatingModeOverrideTest extends TestCase
	{
		use ControlPanelDatabase;
		private array $requests = [];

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
			$stack->push(Middleware::history($this->requests));
			$this->app->bind(Client::class, function($app, array $parameters) use ($stack)
			{
				return new Client($parameters['config'] + ['handler' => $stack]);
			});
			ModeOverrideController::$calculations = 0;
			ModeOverrideController::$reducingDefrosts = false;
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

		#[DataProvider('dmRangeScenarios')]
		public function test_dm_ranges_prefer_zero_inside_the_band_and_keep_fixed_targets_for_other_paths(bool $enabled, string $mode, int $priority, int $dm, float $actualFlow, float $calculatedFlow, int $currentOffset, ?int $expectedOffset, bool $usesRange, bool $reducingDefrosts = false) : void
		{
			ModeOverrideController::$reducingDefrosts = $reducingDefrosts;

			if ($enabled)
			{
				Setting::create(['key' => 'control.nibe.useSpaceHeatingDmRanges', 'value' => 'true']);
			}
			Setting::create(['key' => 'control.nibe.heatingModeOverride', 'value' => json_encode($mode)]);

			ModeOverrideController::dmOverride($this->points(
			[
				40071 => $actualFlow,
				40940 => $dm,
				43009 => $calculatedFlow,
				47011 => $currentOffset,
				47015 => 10,
				49994 => $priority,
			]));

			$this->assertSame([], ActivityLog::where('level', 'error')->pluck('message')->all());
			$this->assertSame($usesRange ? [] : [$mode], ModeOverrideController::$targetModes);
			$this->assertCount($expectedOffset === null ? 0 : 1, $this->requests);

			if ($expectedOffset !== null)
			{
				$this->assertSame([47011 => $expectedOffset], json_decode((string)$this->requests[0]['request']->getBody(), true));
			}
		}

		public static function dmRangeScenarios() : array
		{
			return
			[
				'default off uses fixed on target'                => [false, 'on', 30, -300, 30, 30, 0, -2, false],
				'on returns a negative offset to zero'           => [true, 'on', 30, -300, 30, 30, -2, 0, true],
				'boost returns a positive offset to zero'        => [true, 'boost', 30, -390, 30, 36, 2, 0, true],
				'intermittent can drift towards off'              => [true, 'intermittent', 30, -5, 38, 32, 0, null, true],
				'intermittent steers near its upper limit'        => [true, 'intermittent', 30, -5, 40, 32, 0, 1, true],
				'on keeps zero at its upper limit'               => [true, 'on', 30, -180, 30, 30, 0, null, true],
				'on steers when DM is above minus 180'            => [true, 'on', 30, -150, 30, 30, 0, 1, true],
				'on steers before DM crosses minus 180'          => [true, 'on', 30, -185, 32, 30, 0, 1, true],
				'boost steers down towards its range'             => [true, 'boost', 30, -300, 30, 30, 0, 1, true],
				'guard intervenes before reaching minus 480'      => [true, 'on', 30, -450, 28, 36, 0, -1, true],
				'guard steers back from below minus 480'          => [true, 'on', 30, -510, 30, 34, 0, -3, true],
				'negative offset can survive hot-water handover'  => [true, 'on', 30, -465, 28, 30, -2, null, true],
				'on keeps zero at minus 420 without defrost risk' => [true, 'on', 30, -420, 30, 30, 0, null, true],
				'defrost reduction restores the fixed on target'  => [true, 'on', 30, -420, 30, 30, 0, -4, false, true],
				'defrost reduction also bypasses intermittent'    => [true, 'intermittent', 30, -420, 30, 30, 0, -4, false, true],
				'hot water keeps the fixed on target'             => [true, 'on', 20, -480, 30, 30, 0, -5, false],
				'idle keeps the fixed on target'                  => [true, 'on', 10, -300, 30, 30, 0, -2, false],
				'off keeps the fixed target during space heating' => [true, 'off', 30, -180, 30, 30, 0, -4, false],
				'extraBoost keeps the fixed target'               => [true, 'extraBoost', 30, -360, 30, 30, 0, 2, false],
			];
		}

		private function points(array $overrides = []) : Collection
		{
			return new Collection($overrides +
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
		public static bool $reducingDefrosts = false;
		public static array $targetModes = [];

		public static function calculateHeatingMode(int $priority, float $outdoorTemp, float $avgOutdoorTemp) : string
		{
			self::$calculations++;

			return 'extraBoost';
		}

		public static function isReducingDefrosts() : bool
		{
			return self::$reducingDefrosts;
		}

		public static function calculateTargetDm(int $priority, string $htgMode, float $outdoorTemp) : int
		{
			self::$targetModes[] = $htgMode;

			return parent::calculateTargetDm($priority, $htgMode, $outdoorTemp);
		}
	}
