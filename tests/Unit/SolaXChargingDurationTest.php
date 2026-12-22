<?php
	namespace Tests\Unit;

	use App\Services\SolaXChargingDuration;
	use Carbon\CarbonImmutable;
	use PHPUnit\Framework\Attributes\DataProvider;
	use PHPUnit\Framework\TestCase;

	class SolaXChargingDurationTest extends TestCase
	{
		#[DataProvider('temperatures')]
		public function test_estimates_use_floored_temperature_and_quarter_hour_starts(float $temperature, int $watts, string $start) : void
		{
			$duration = new SolaXChargingDuration();
			$settings = $this->settings();
			$cutoff = CarbonImmutable::parse('2026-07-01 16:00', 'Europe/London');
			$this->assertSame($watts, $duration->power($temperature, $settings['power_watts']));
			$planned = $duration->startTime($cutoff, $duration->estimatedMinutes($watts, $settings));
			$this->assertSame($start.' BST', $planned->format('H:i T'));
		}

		public static function temperatures() : array
		{
			return [[10, 500, '10:15'], [11.99, 500, '10:15'], [12.99, 500, '10:15'], [13, 600, '11:00'], [14.99, 700, '11:45'],
				[15, 900, '12:30'], [16.99, 900, '12:30'], [17.99, 1000, '12:45'], [18, 1200, '13:00'], [19, 1600, '13:00'], [20, 1800, '13:00'], [21, 2000, '13:00'], [31, 2000, '13:00']];
		}

		public function test_no_estimate_below_the_power_table_and_latest_start_also_applies_to_learned_durations() : void
		{
			$duration = new SolaXChargingDuration();
			$settings = $this->settings();
			$this->assertNull($duration->power(9.999, $settings['power_watts']));
			$this->assertNull($duration->power(NAN, $settings['power_watts']));
			$this->assertSame('13:00 GMT', $duration->startTime(CarbonImmutable::parse('2026-12-03 16:00', 'Europe/London'), 30)->format('H:i T'));
		}

		public function test_shorten_only_after_multiple_comparable_early_sessions() : void
		{
			$duration = new SolaXChargingDuration();
			$settings = $this->settings();
			$actualStart = 10000;
			$session =
			[
				'duration_minutes'  => 210,
				'actual_start_soc'  => 10,
				'actual_start_at'   => $actualStart,
				'target_soc'        => 97,
				'target_reached_at' => $actualStart + 180 * 60,
				'end_at'            => $actualStart + 210 * 60,
			];
			$this->assertSame(210, $duration->recommendation($session, [$session], $settings)['minutes']);
			$this->assertSame(195, $duration->recommendation($session, [$session, $session], $settings)['minutes']);
			$higherSoc = array_replace($session, ['actual_start_soc' => 15]);
			$this->assertSame(210, $duration->recommendation($higherSoc, [$session, $session], $settings)['minutes']);
			$failed = array_replace($session, ['target_reached_at' => null, 'duration_minutes' => 195]);
			$this->assertSame(210, $duration->recommendation($session, [$session, $session, $failed], $settings)['minutes']);
			$justBeforePeak = array_replace($session, ['target_reached_at' => $session['end_at'] - 5 * 60]);
			$this->assertSame(225, $duration->recommendation($justBeforePeak, [], $settings)['minutes']);
		}

		private function settings() : array
		{
			return require dirname(__DIR__, 2).'/config/solax-afternoon.php';
		}
	}
