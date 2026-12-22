<?php
	namespace App\Services;

	class SolaXChargeObservation
	{
		public function summarise(array $samples, array $session, int $cutoff, array $settings) : array
		{
			$gap = $settings['telemetry_gap_minutes'] * 60;
			$planned = $session['scheduled_start_at'];
			$start = null;
			$end = null;
			$reached = null;
			$previous = null;
			$idleSince = null;
			$interrupted = false;
			$hasGap = false;
			$hasStartBaseline = false;

			foreach ($samples as $sample)
			{
				if ($sample['at'] > $cutoff)
				{
					break;
				}

				$end = $sample;

				if ($start === null && $sample['watts'] >= $settings['charging_detection_watts'])
				{
					$start = $sample;
					$hasStartBaseline = $previous !== null && $sample['at'] - $previous['at'] <= $gap;
				}

				if ($start !== null)
				{
					$hasGap = $hasGap || ($previous !== null && $sample['at'] - $previous['at'] > $gap);

					if ($reached === null)
					{
						if ($sample['soc'] >= $session['target_soc'])
						{
							$reached = $sample['at'];
						}
						elseif ($sample['watts'] <= 0)
						{
							$idleSince ??= $sample['at'];
							$interrupted = $interrupted || $sample['at'] - $idleSince >= $settings['interruption_minutes'] * 60;
						}
						else
						{
							$idleSince = null;
						}
					}
				}

				$previous = $sample;
			}

			$end = $end !== null && $cutoff - $end['at'] <= $gap ? $end : null;
			$effectiveStartSoc = max($settings['starting_soc'], $start['soc'] ?? 0);

			$reason = match (true)
			{
				!$session['schedule_applied'] => 'The afternoon schedule was never verified.',
				$session['manual_override'] => 'Window 1 was changed manually.',
				$session['decision_soc'] === null || $session['decision_temperature'] === null => 'Scheduling telemetry was incomplete.',
				$start === null || $end === null || !$hasStartBaseline || $hasGap => 'Charging start or end telemetry was missing or incomplete.',
				$start['at'] < $planned || $start['at'] > $planned + $gap => 'Charging started outside the expected window.',
				$interrupted => 'Charging stopped before reaching the target SOC.',
				abs($start['temperature'] - $session['decision_temperature']) > $settings['learning_temperature_gap'] => 'The starting temperature differed from the forecast temperature.',
				$effectiveStartSoc < $settings['learning_min_soc'] || $effectiveStartSoc > $settings['learning_max_soc'] => 'Starting SOC was outside the learning range.',
				$effectiveStartSoc >= $session['target_soc'] || $end['soc'] <= $effectiveStartSoc => 'The session did not show a usable SOC increase.',
				$reached !== null && $end['soc'] < $session['target_soc'] => 'SOC dropped back below the target before 16:00.',
				default => null,
			};

			return
			[
				'actual_start_at'          => $start['at'] ?? null,
				'actual_start_temperature' => $start['temperature'] ?? null,
				'actual_start_soc'         => $start['soc'] ?? null,
				'target_reached_at'        => $reached,
				'end_reading_at'           => $end['at'] ?? null,
				'end_temperature'          => $end['temperature'] ?? null,
				'end_soc'                  => $end['soc'] ?? null,
				'interrupted'              => $start === null ? null : $interrupted,
				'learning_valid'           => $reason === null,
				'learning_exclusion'       => $reason,
			];
		}
	}
