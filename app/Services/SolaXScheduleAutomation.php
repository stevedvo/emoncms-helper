<?php
	namespace App\Services;

	use App\Mail\SolaXScheduleFailed;
	use App\Models\ActivityLog;
	use App\Models\Setting;
	use App\Models\SolaXChargeSession;
	use App\Models\SolaXScheduleRun;
	use Carbon\CarbonImmutable;
	use Illuminate\Support\Facades\DB;
	use Illuminate\Support\Facades\Mail;
	use Throwable;

	class SolaXScheduleAutomation
	{
		private const KEY = 'solax.schedule_automation';
		private const TIMEZONE = 'Europe/London';
		private const ATTEMPTS = 5;
		private const RETRY_SECONDS = 300;
		private const RUN_SECONDS = self::ATTEMPTS * self::RETRY_SECONDS;
		private const DEFAULTS =
		[
			'enabled'         => false,
			'earlyStart'      => '04:00',
			'earlyEnd'        => '07:00',
		];

		public function __construct(private SolaXAfternoonCharging $afternoon) { }

		public function settings() : array
		{
			$saved = json_decode(Setting::where('key', self::KEY)->value('value') ?? '{}', true);

			return array_replace(self::DEFAULTS, array_intersect_key((array)$saved, self::DEFAULTS));
		}

		public function saveSettings(array $settings) : void
		{
			DB::transaction(function() use ($settings)
			{
				Setting::updateOrCreate(['key' => self::KEY], ['value' => json_encode($settings, JSON_THROW_ON_ERROR)]);

				if (!$settings['enabled'])
				{
					SolaXScheduleRun::where('status', 'pending')->update(['status' => 'cancelled', 'awaiting_result' => false]);
				}
			});
		}

		public function pairingToken() : ?string
		{
			$serial = $this->serial();
			$key = (string)config('app.key');

			if (!preg_match('/^[A-Z0-9]{6,24}$/D', $serial) || $key === '')
			{
				return null;
			}

			return hash_hmac('sha256', 'solax-schedule-automation:'.$serial, $key);
		}

		public function claim() : ?array
		{
			$now = CarbonImmutable::now(self::TIMEZONE);
			$due = $this->dueRun($now);

			if ($due === null)
			{
				return null;
			}

			$attempt = intdiv($now->timestamp - $due->scheduled_at, self::RETRY_SECONDS) + 1;
			$deadline = $due->scheduled_at + $attempt * self::RETRY_SECONDS;

			if ($deadline - $now->timestamp < 20)
			{
				return null;
			}

			return DB::transaction(function() use ($due, $attempt, $deadline)
			{
				$run = SolaXScheduleRun::lockForUpdate()->find($due->id);

				if ($run->status !== 'pending' || $run->attempt >= $attempt)
				{
					return null;
				}

				if ($run->awaiting_result)
				{
					$run->last_error = 'Chrome stopped reporting before it could verify the settings.';
					$this->logRun($run, 'claim', 'warning', 'Attempt '.$run->attempt.' of '.self::ATTEMPTS.' returned no result from Chrome.');
				}

				$run->attempt = $attempt;
				$run->awaiting_result = true;
				$run->save();
				$this->logRun($run, 'claim', 'info', 'Attempt '.$attempt.' of '.self::ATTEMPTS.' started.');

				return
				[
					'id'        => $run->id,
					'attempt'   => $attempt,
					'deadline'  => $deadline,
					'serial'    => $this->serial(),
					'startTime' => $run->start_time,
					'endTime'   => $run->end_time,
				];
			});
		}

		public function recordResult(int $id, int $attempt, array $result) : void
		{
			DB::transaction(function() use ($id, $attempt, $result)
			{
				$run = SolaXScheduleRun::lockForUpdate()->find($id);

				if (!$run || $run->status !== 'pending' || $run->attempt !== $attempt || !$run->awaiting_result)
				{
					return;
				}

				$run->awaiting_result = false;

				if (($result['startTime'] ?? null) === $run->start_time && ($result['endTime'] ?? null) === $run->end_time && empty($result['error']))
				{
					$run->status = 'succeeded';
					$run->last_error = null;
					SolaXChargeSession::where('run_id', $run->id)->update(['schedule_applied' => true]);
					$this->logRun($run, 'recordResult', 'info', 'Attempt '.$attempt.' of '.self::ATTEMPTS.' verified both charge times in SolaX Cloud.');
				}
				else
				{
					$run->last_error = $result['error'] ?? 'SolaX did not confirm both requested times.';

					if ($attempt === self::ATTEMPTS)
					{
						$run->status = 'failed';
						$this->logRun($run, 'recordResult', 'error', 'Final attempt '.$attempt.' of '.self::ATTEMPTS.' failed. '.$run->last_error);
					}
					else
					{
						$retryAt = CarbonImmutable::createFromTimestamp($run->scheduled_at + $attempt * self::RETRY_SECONDS, self::TIMEZONE)->format('H:i T');
						$this->logRun($run, 'recordResult', 'warning', 'Attempt '.$attempt.' of '.self::ATTEMPTS.' failed. '.$run->last_error.' Next attempt due at '.$retryAt.'.');
					}
				}

				$run->save();
			});
		}

		public function tick() : void
		{
			$now = CarbonImmutable::now(self::TIMEZONE);
			$settings = $this->settings();

			if ($settings['enabled'])
			{
				rescue(fn () => $this->afternoon->prepare($now, $settings['earlyEnd'], self::RUN_SECONDS));
			}

			// Register the run independently of Chrome so missed opportunities can trigger the alert.
			$this->dueRun($now);

			$this->expireRuns($now);

			$failures = SolaXScheduleRun::where('status', 'failed')->whereNull('notified_at')->pluck('id');

			foreach ($failures as $id)
			{
				try
				{
					DB::transaction(function() use ($id, $now)
					{
						$run = SolaXScheduleRun::lockForUpdate()->find($id);

						if ($run->notified_at === null)
						{
							$reason = $run->last_error ?? 'Chrome did not return a usable result. Check that Chrome and the signed-in SolaX Work Mode window are open.';

							try
							{
								Mail::to(config('app.admin_email'))->send(new SolaXScheduleFailed($this->scheduledLabel($run), $run->start_time, $run->end_time, $reason));
							}
							catch (Throwable $e)
							{
								report($e);
								$this->logRun($run, 'tick', 'warning', 'Could not send the failure email. The scheduler will retry.');

								return;
							}

							$run->notified_at = $now->utc();
							$run->save();
							$this->logRun($run, 'tick', 'info', 'Failure email sent to the administrator.');
						}
					});
				}
				catch (Throwable $e)
				{
					report($e);
				}
			}

			$this->afternoon->sendReviews($now);
			$this->afternoon->observe($now);
		}

		private function expireRuns(CarbonImmutable $now) : void
		{
			$expired = SolaXScheduleRun::where('status', 'pending')->where('scheduled_at', '<=', $now->timestamp - self::RUN_SECONDS)->pluck('id');

			foreach ($expired as $id)
			{
				DB::transaction(function() use ($id)
				{
					$run = SolaXScheduleRun::lockForUpdate()->find($id);

					if ($run->status !== 'pending')
					{
						return;
					}

					$run->status = 'failed';
					$run->save();

					$reason = match (true)
					{
						$run->attempt === 0   => 'Chrome did not claim any attempts.',
						$run->awaiting_result => 'Chrome did not return a result for attempt '.$run->attempt.' of '.self::ATTEMPTS.'.',
						default               => $run->last_error,
					};

					$this->logRun($run, 'expireRuns', 'error', 'Retry window ended without verifying both charge times. '.$reason);
				});
			}
		}

		private function dueRun(CarbonImmutable $now) : ?SolaXScheduleRun
		{
			if ($now >= $now->setTimeFromTimeString(config('solax-afternoon.plan_at')) && $now < $now->setTimeFromTimeString(SolaXChargingDuration::LATEST_START))
			{
				$runId = SolaXChargeSession::where('charge_date', $now->toDateString())->value('run_id');

				return $runId === null ? null : SolaXScheduleRun::whereKey($runId)->whereBetween('scheduled_at', [$now->timestamp - self::RUN_SECONDS + 1, $now->timestamp])->first();
			}

			if ($now->hour !== 17 || $now->minute * 60 >= self::RUN_SECONDS)
			{
				return null;
			}

			$settings = $this->settings();

			if (!$settings['enabled'])
			{
				return null;
			}

			return SolaXScheduleRun::firstOrCreate(['scheduled_at' => $now->startOfHour()->timestamp],
			[
				'start_time' => $settings['earlyStart'],
				'end_time'   => $settings['earlyEnd'],
			]);
		}

		private function serial() : string
		{
			return strtoupper(trim((string)config('solax.inverterSerial')));
		}

		private function logRun(SolaXScheduleRun $run, string $method, string $level, string $message) : void
		{
			ActivityLog::create(
			[
				'controller' => self::class,
				'method'     => $method,
				'level'      => $level,
				'message'    => 'SolaX Window 1 switch scheduled for '.$this->scheduledLabel($run).' ('.$run->start_time.'–'.$run->end_time.'). '.$message,
			]);
		}

		private function scheduledLabel(SolaXScheduleRun $run) : string
		{
			return CarbonImmutable::createFromTimestamp($run->scheduled_at, self::TIMEZONE)->format('j M Y H:i T');
		}
	}
