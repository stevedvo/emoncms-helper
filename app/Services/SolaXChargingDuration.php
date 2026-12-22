<?php
	namespace App\Services;

	use Carbon\CarbonImmutable;

	class SolaXChargingDuration
	{
		public const END_TIME = '16:00';
		public const LATEST_START = '13:00';
		public const START_INTERVAL = 15;

		public function power(float $temperature, array $powerWatts) : ?int
		{
			if (!is_finite($temperature))
			{
				return null;
			}

			krsort($powerWatts, SORT_NUMERIC);

			foreach ($powerWatts as $threshold => $watts)
			{
				if (floor($temperature) >= $threshold)
				{
					return (int)$watts;
				}
			}

			return null;
		}

		public function estimatedMinutes(int $watts, array $settings) : float
		{
			$energyKwh = $settings['capacity_kwh'] * ($settings['target_soc'] - $settings['starting_soc']) / 100;
			return 60 * $energyKwh / ($watts / 1000) + $settings['allowance_minutes'];
		}

		public function startTime(CarbonImmutable $end, float $minutes) : CarbonImmutable
		{
			$rounded = ceil($minutes / self::START_INTERVAL) * self::START_INTERVAL;
			$start = $end->subMinutes($rounded);
			return $start->min($end->setTimeFromTimeString(self::LATEST_START));
		}

		public function profile(int $watts, array $settings) : string
		{
			return hash('sha256', json_encode([$watts, $settings['capacity_kwh'], $settings['starting_soc'], $settings['target_soc'], $settings['allowance_minutes']], JSON_THROW_ON_ERROR));
		}

		// A clock start can only move in 15-minute increments, even if a different learning step is configured.
		public function recommendation(array $session, array $recent, array $settings) : array
		{
			$step = (int)(ceil($settings['learning_step_minutes'] / self::START_INTERVAL) * self::START_INTERVAL);
			$minutes = (int)$session['duration_minutes'];
			$margin = $settings['safety_margin_minutes'];

			if ($session['target_reached_at'] === null)
			{
				$elapsed = ($session['end_reading_at'] - $session['actual_start_at']) / 60;
				$startSoc = max($settings['starting_soc'], $session['actual_start_soc']);
				$gain = $session['end_soc'] - $startSoc;
				$remaining = $session['target_soc'] - $session['end_soc'] + $startSoc - $settings['starting_soc'];
				$extra = $remaining * $elapsed / $gain * $settings['near_full_time_factor'];

				return
				[
					'minutes' => (int)max($minutes + $step, ceil(($elapsed + $extra + $margin) / self::START_INTERVAL) * self::START_INTERVAL),
					'reason'  => 'The observed SOC gain implies about '.round($extra).' more charging minutes after allowing for taper.',
				];
			}

			$slack = ($session['end_at'] - $session['target_reached_at']) / 60;

			if ($slack < $margin)
			{
				return ['minutes' => $minutes + $step, 'reason' => 'The observed finish was inside the '.$margin.'-minute safety margin.'];
			}

			$candidate = $minutes - $step;

			if ($candidate < 180 || !$this->earlyEnough($session, $candidate, $settings))
			{
				return ['minutes' => $minutes, 'reason' => 'There was no shorter start that preserved both the safety margin and the 13:00 limit.'];
			}

			$earlySessions = 1;

			foreach ($recent as $previous)
			{
				if ($previous['target_reached_at'] === null && $candidate <= $previous['duration_minutes'])
				{
					return ['minutes' => $minutes, 'reason' => 'A recent comparable session missed the target with '.$previous['duration_minutes'].' minutes.'];
				}

				if ((int)$previous['duration_minutes'] === $minutes && $this->earlyEnough($previous, $candidate, $settings))
				{
					$earlySessions++;
				}
			}

			return
			[
				'minutes' => $earlySessions >= $settings['minimum_early_sessions'] ? $candidate : $minutes,
				'reason'  => $earlySessions.' of '.$settings['minimum_early_sessions'].' required comparable early finishes observed.',
			];
		}

		private function earlyEnough(array $session, int $candidate, array $settings) : bool
		{
			if ($session['target_reached_at'] === null)
			{
				return false;
			}

			$elapsed = ($session['target_reached_at'] - $session['actual_start_at']) / 60;
			$startSoc = max($settings['starting_soc'], $session['actual_start_soc']);
			$normalised = $elapsed * ($session['target_soc'] - $settings['starting_soc']) / ($session['target_soc'] - $startSoc);

			return max($elapsed, $normalised) + $settings['safety_margin_minutes'] <= $candidate;
		}
	}
