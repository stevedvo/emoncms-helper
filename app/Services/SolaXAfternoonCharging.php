<?php
	namespace App\Services;

	use App\APIs\SolaXAPI;
	use App\Mail\SolaXAfternoonReview;
	use App\Models\ActivityLog;
	use App\Models\SolaXChargeSession;
	use App\Models\SolaXScheduleRun;
	use Carbon\CarbonImmutable;
	use Illuminate\Support\Facades\DB;
	use Illuminate\Support\Facades\Mail;
	use Throwable;

	class SolaXAfternoonCharging
	{
		public function __construct(private SolaXAPI $api, private SolaXChargingDuration $duration, private SolaXChargeObservation $observation) { }

		public function prepare(CarbonImmutable $now, string $morningEnd, int $retrySeconds) : void
		{
			$settings = config('solax-afternoon');
			$cutoff = $now->setTimeFromTimeString(SolaXChargingDuration::END_TIME);
			$latestStart = $now->setTimeFromTimeString(SolaXChargingDuration::LATEST_START);
			$dispatch = $now->setTimeFromTimeString($settings['plan_at']);

			if ($now < $dispatch || $now >= $cutoff || SolaXChargeSession::where('charge_date', $now->toDateString())->exists())
			{
				return;
			}

			$previousEvening = $now->subDay()->setTime(17, 0)->timestamp;
			$morningEnd = SolaXScheduleRun::where('scheduled_at', $previousEvening)->where('status', 'succeeded')->value('end_time') ?? $morningEnd;
			$availableAfterMorning = $dispatch->max($now->setTimeFromTimeString($morningEnd));
			// Finish all five write opportunities and keep a five-minute buffer before charging starts.
			$earliestStart = $availableAfterMorning->addSeconds($retrySeconds)->addMinutes(5)->ceilMinutes(SolaXChargingDuration::START_INTERVAL);

			if ($earliestStart <= $latestStart)
			{
				$dispatch = $availableAfterMorning;
			}

			if ($now < $dispatch)
			{
				return;
			}

			$sample = $this->latestSample($now, $settings['fresh_temperature_minutes']);
			$temperature = $sample['temperature'] ?? null;
			$bucket = $temperature === null ? null : (int)floor($temperature);
			$watts = $temperature === null ? null : $this->duration->power($temperature, $settings['power_watts']);
			$warning = null;
			$start = null;
			$estimate = null;
			$profile = null;
			$learned = null;

			if ($earliestStart > $latestStart)
			{
				$warning = 'The morning window ends too late for all five automatic write attempts before 13:00. Set the afternoon window manually.';
			}
			elseif ($now >= $dispatch->addSeconds($retrySeconds))
			{
				$warning = 'The automatic afternoon update missed its retry window. Set the afternoon window manually.';
			}
			elseif ($temperature === null)
			{
				$start = $latestStart;
				$warning = 'The battery temperature was missing, invalid or stale. The automation requested the fallback 13:00–16:00. Check whether an earlier start is needed.';
			}
			elseif (!$watts)
			{
				$warning = 'Battery temperature '.$temperature.'°C is outside the configured charging data. Set the afternoon window manually.';
			}
			else
			{
				$estimate = $this->duration->estimatedMinutes($watts, $settings);
				$profile = $this->duration->profile($watts, $settings);
				$learned = DB::table('solax_charge_recommendations')->where('temperature', $bucket)->where('profile', $profile)->where('last_observed_at', '>=', $now->subDays($settings['learning_recent_days'])->timestamp)->value('minutes');
				$start = $this->duration->startTime($cutoff, $learned ?? $estimate);

				if ($start < $earliestStart)
				{
					$start = $earliestStart;
					$warning = 'The estimate requires '.round($learned ?? $estimate, 1).' minutes. The earliest automatic start is '.$start->format('H:i').'. Check whether an earlier manual start is needed.';
				}
			}

			DB::transaction(function() use ($now, $dispatch, $cutoff, $sample, $temperature, $bucket, $watts, $estimate, $profile, $settings, $start, $warning, $learned)
			{
				$run = $start === null ? null : SolaXScheduleRun::firstOrCreate(['scheduled_at' => $dispatch->timestamp],
				[
					'start_time' => $start->format('H:i'),
					'end_time'   => SolaXChargingDuration::END_TIME,
				]);

				$session = SolaXChargeSession::create(
				[
					'charge_date'          => $now->toDateString(),
					'run_id'               => $run?->id,
					'decision_at'          => $now->timestamp,
					'decision_temperature' => $temperature,
					'decision_soc'         => $sample['soc'] ?? null,
					'temperature_bucket'   => $watts ? $bucket : null,
					'estimated_power'      => $watts,
					'duration_minutes'     => $start === null ? null : (int)$start->diffInMinutes($cutoff),
					'target_soc'           => $settings['target_soc'],
					'profile'              => $profile,
					'scheduled_start_at'   => $start?->timestamp,
					'schedule_applied'     => $run === null ? false : null,
					'review_reason'        => $warning,
				]);

				$context = $temperature === null ? 'Temperature unavailable.' : 'Battery '.$temperature.'°C'.($watts ? ' ('.$bucket.'°C bucket, '.$watts.' W estimate).' : '.');
				$calculation = $estimate === null ? '' : ' Calculated '.round($estimate, 1).' minutes including allowance.';
				$soc = $sample['soc'] ?? null;
				$assumption = $soc === null ? '' : ' Measured SOC '.$soc.'%. Planning assumes '.$settings['starting_soc'].'% at the start of charging.';
				$recommendation = $learned === null ? '' : ' Using a learned recommendation of '.$learned.' minutes.';
				$schedule = $start === null ? ' Manual intervention required.' : ' Requested '.$start->format('H:i').'–'.SolaXChargingDuration::END_TIME.' ('.$session->duration_minutes.' minutes).';
				$this->log($session, 'prepare', $warning ? 'warning' : 'info', $context.$assumption.$calculation.$recommendation.$schedule.($warning ? ' '.$warning : ''));
			});
		}

		public function observe(CarbonImmutable $now) : void
		{
			$settings = config('solax-afternoon');
			$gapMinutes = $settings['telemetry_gap_minutes'];

			foreach (SolaXChargeSession::whereNull('finished_at')->orderBy('id')->get() as $session)
			{
				$cutoff = CarbonImmutable::parse($session->charge_date, $now->timezone)->setTimeFromTimeString(SolaXChargingDuration::END_TIME)->timestamp;
				$captureFrom = ($session->scheduled_start_at ?? $session->decision_at) - $gapMinutes * 60;

				if ($now->timestamp < $captureFrom)
				{
					continue;
				}

				$finish = $now->timestamp >= $cutoff + $gapMinutes * 60;
				$sample = $now->timestamp <= $cutoff + $gapMinutes * 60 ? $this->latestSample($now, $gapMinutes) : null;

				if ($sample !== null && $sample['at'] >= $captureFrom && $sample['at'] <= $cutoff && !in_array(null, $sample, true))
				{
					$samples = $session->samples ?? [];
					$last = end($samples);

					if ($last === false || $sample['at'] > $last['at'])
					{
						$samples[] = $sample;
						$session->samples = $samples;
						$session->save();
					}
				}

				if ($finish)
				{
					$this->finish($session->id, $now, $cutoff, $settings);
				}
			}
		}

		public function markManualOverride(CarbonImmutable $now) : void
		{
			// After 16:00, a manual edit cannot affect the session that just finished.
			if ($now < $now->setTimeFromTimeString(SolaXChargingDuration::END_TIME))
			{
				SolaXChargeSession::where('charge_date', $now->toDateString())->whereNull('finished_at')->update(['manual_override' => true]);
			}
		}

		public function sendReviews(CarbonImmutable $now) : void
		{
			$ids = SolaXChargeSession::whereNotNull('review_reason')->whereNull('review_sent_at')->pluck('id');

			foreach ($ids as $id)
			{
				try
				{
					DB::transaction(function() use ($id, $now)
					{
						$session = SolaXChargeSession::lockForUpdate()->findOrFail($id);

						if ($session->review_sent_at === null)
						{
							Mail::to(config('app.admin_email'))->send(new SolaXAfternoonReview($session->charge_date, $session->review_reason));
							$session->review_sent_at = $now->timestamp;
							$session->save();
						}
					});
				}
				catch (Throwable $e)
				{
					report($e);
				}
			}
		}

		private function finish(int $id, CarbonImmutable $now, int $cutoff, array $settings) : void
		{
			DB::transaction(function() use ($id, $now, $cutoff, $settings)
			{
				$session = SolaXChargeSession::lockForUpdate()->findOrFail($id);

				if ($session->finished_at !== null)
				{
					return;
				}

				$session->schedule_applied = $session->run_id !== null && SolaXScheduleRun::whereKey($session->run_id)->value('status') === 'succeeded';
				$session->fill($this->observation->summarise($session->samples ?? [], $session->getAttributes(), $cutoff, $settings));

				if ($session->learning_valid)
				{
					$watts = $this->duration->power($session->decision_temperature, $settings['power_watts']);

					if (!$watts || $session->profile !== $this->duration->profile($watts, $settings))
					{
						$session->learning_valid = false;
						$session->learning_exclusion = 'The charging assumptions changed during the session.';
					}
				}

				$session->finished_at = $now->timestamp;
				$session->samples = null;
				$session->save();

				if ($session->learning_valid)
				{
					$this->learn($session, $now, $cutoff, $settings);
				}
				else
				{
					$this->log($session, 'finish', 'info', 'Excluded from learning. '.$session->learning_exclusion);
				}
			});
		}

		private function learn(SolaXChargeSession $session, CarbonImmutable $now, int $cutoff, array $settings) : void
		{
			$temperature = $session->temperature_bucket;
			$recentSince = $now->subDays($settings['learning_recent_days']);
			$temperatureGap = $settings['learning_temperature_gap'];
			$minimumSoc = $settings['learning_min_soc'] <= $settings['starting_soc'] ? 0 : $settings['learning_min_soc'];
			$recent = SolaXChargeSession::where('temperature_bucket', $temperature)->where('profile', $session->profile)->where('learning_valid', true)->where('charge_date', '<', $session->charge_date)->where('charge_date', '>=', $recentSince->toDateString())->whereBetween('actual_start_temperature', [$session->actual_start_temperature - $temperatureGap, $session->actual_start_temperature + $temperatureGap])->whereBetween('actual_start_soc', [$minimumSoc, $settings['learning_max_soc']])->get();
			$prior = DB::table('solax_charge_recommendations')->where('temperature', $temperature)->lockForUpdate()->first();
			$sameProfile = $prior !== null && $prior->profile === $session->profile;
			$recommendation = $this->duration->recommendation($session->getAttributes() + ['end_at' => $cutoff], $recent->map->getAttributes()->all(), $settings);
			$minutes = $recommendation['minutes'];
			$previous = $sameProfile && $prior->last_observed_at >= $recentSince->timestamp ? (int)$prior->minutes : $session->duration_minutes;

			if ($minutes >= $session->duration_minutes)
			{
				$minutes = max($previous, $minutes);
			}

			$minutes = min(16 * 60, $minutes);

			DB::table('solax_charge_recommendations')->updateOrInsert(['temperature' => $temperature],
			[
				'profile'                   => $session->profile,
				'minutes'                   => $minutes,
				'valid_observations'        => ($sameProfile ? $prior->valid_observations : 0) + 1,
				'last_observed_at'          => $cutoff,
				'recommendation_updated_at' => $sameProfile && (int)$prior->minutes === $minutes ? $prior->recommendation_updated_at : $now->timestamp,
			]);

			$observed = $session->target_reached_at === null ? 'Target missed.' : 'Target first observed at '.CarbonImmutable::createFromTimestamp($session->target_reached_at, $now->timezone)->format('H:i T').'.';
			$this->log($session, 'learn', 'info', $observed.' SOC rose from '.$session->actual_start_soc.'% to '.$session->end_soc.'%. '.$recommendation['reason'].' Recommendation at '.$temperature.'°C was '.$previous.' minutes and is now '.$minutes.' minutes.');
		}

		private function latestSample(CarbonImmutable $now, int $maxAgeMinutes) : ?array
		{
			if (!$this->api->configured())
			{
				return null;
			}

			$latest = null;

			foreach ($this->api->latestBattery()['rows'] ?? [] as $row)
			{
				$at = SolaXAPI::reportedAt($row['dataTime'] ?? null)?->timestamp;

				if ($at === null || $at > $now->timestamp || $at < $now->timestamp - $maxAgeMinutes * 60 || $at <= ($latest['at'] ?? 0))
				{
					continue;
				}

				$temperature = $row['batteryTemperature'] ?? null;
				$soc = $row['batterySOC'] ?? null;
				$watts = $row['chargeDischargePower'] ?? null;

				$latest =
				[
					'at'          => $at,
					'temperature' => is_numeric($temperature) && $temperature >= -50 && $temperature <= 100 ? (float)$temperature : null,
					'soc'         => is_numeric($soc) && $soc >= 0 && $soc <= 100 ? (float)$soc : null,
					'watts'       => is_numeric($watts) && is_finite((float)$watts) ? (float)$watts : null,
				];
			}

			return $latest;
		}

		private function log(SolaXChargeSession $session, string $method, string $level, string $message) : void
		{
			ActivityLog::create(
			[
				'controller' => self::class,
				'method'     => $method,
				'level'      => $level,
				'message'    => 'SolaX afternoon session for '.$session->charge_date.'. '.$message,
			]);
		}
	}
