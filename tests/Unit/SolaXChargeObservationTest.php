<?php
	namespace Tests\Unit;

	use App\Services\SolaXChargeObservation;
	use PHPUnit\Framework\TestCase;

	class SolaXChargeObservationTest extends TestCase
	{
		public function test_it_keeps_measured_soc_and_the_first_target_reading_before_the_cutoff() : void
		{
			$observation = new SolaXChargeObservation();
			$samples = [$this->sample(55, 8, 0), $this->sample(60, 8), $this->sample(70, 50), $this->sample(80, 97), $this->sample(90, 98), $this->sample(100, 99), $this->sample(101, 100)];
			$result = $observation->summarise($samples, $this->session(), 100 * 60, $this->settings());
			$this->assertTrue($result['learning_valid']);
			$this->assertSame(8.0, $result['actual_start_soc']);
			$this->assertSame(60 * 60, $result['actual_start_at']);
			$this->assertSame(80 * 60, $result['target_reached_at']);
			$this->assertSame(99.0, $result['end_soc']);
		}

		public function test_learning_excludes_high_soc_telemetry_gaps_interruptions_and_overrides() : void
		{
			$observation = new SolaXChargeObservation();
			$settings = $this->settings();
			$samples = [$this->sample(55, 16, 0), $this->sample(60, 16), $this->sample(70, 59), $this->sample(80, 85), $this->sample(90, 97), $this->sample(100, 98)];
			$high = $observation->summarise($samples, $this->session(), 100 * 60, $settings);
			$this->assertSame('Starting SOC was outside the learning range.', $high['learning_exclusion']);

			$samples[1]['soc'] = 10;
			$gap = $observation->summarise(array_slice($samples, 0, 4), $this->session(), 100 * 60, $settings);
			$this->assertFalse($gap['learning_valid']);
			$this->assertNull($gap['end_soc']);

			$interrupted = [$this->sample(55, 10, 0), $this->sample(60, 10), $this->sample(70, 25, 0), $this->sample(80, 25, 0),
				$this->sample(90, 24, 0), $this->sample(100, 40)];
			$result = $observation->summarise($interrupted, $this->session(), 100 * 60, $settings);
			$this->assertTrue($result['interrupted']);
			$this->assertFalse($result['learning_valid']);
			$override = $observation->summarise($samples, array_replace($this->session(), ['manual_override' => true]), 100 * 60, $settings);
			$this->assertSame('Window 1 was changed manually.', $override['learning_exclusion']);
			$failed = $observation->summarise($samples, array_replace($this->session(), ['schedule_applied' => false]), 100 * 60, $settings);
			$this->assertFalse($failed['learning_valid']);
		}

		private function settings() : array
		{
			return require dirname(__DIR__, 2).'/config/solax-afternoon.php';
		}

		private function session() : array
		{
			return
			[
				'scheduled_start_at'   => 60 * 60,
				'decision_temperature' => 15.5,
				'decision_soc'         => 60,
				'target_soc'           => 97,
				'schedule_applied'     => true,
				'manual_override'      => null,
			];
		}

		private function sample(int $minute, float $soc, int $watts = 900) : array
		{
			return ['at' => $minute * 60, 'temperature' => 15.4, 'soc' => $soc, 'watts' => $watts];
		}
	}
