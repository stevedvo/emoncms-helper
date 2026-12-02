<?php
	namespace App\Services;

	use App\Mail\SolaXScheduleFailed;
	use App\Models\Setting;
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
			'afternoonStart'  => '13:00',
			'afternoonEnd'    => '16:00',
			'earlyStart'      => '04:00',
			'earlyEnd'        => '07:00',
		];

		public function settings() : array
		{
			$saved = json_decode(Setting::where('key', self::KEY)->value('value') ?? '{}', true);

			return array_replace(self::DEFAULTS, (array)$saved);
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
				}

				$run->attempt = $attempt;
				$run->awaiting_result = true;
				$run->save();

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
				}
				else
				{
					$run->last_error = $result['error'] ?? 'SolaX did not confirm both requested times.';

					if ($attempt === self::ATTEMPTS)
					{
						$run->status = 'failed';
					}
				}

				$run->save();
			});
		}

		public function tick() : void
		{
			$now = CarbonImmutable::now(self::TIMEZONE);
			// Register the run independently of Chrome so missed opportunities can trigger the alert.
			$this->dueRun($now);

			SolaXScheduleRun::where('status', 'pending')->where('scheduled_at', '<=', $now->timestamp - self::RUN_SECONDS)->update(['status' => 'failed']);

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
							$scheduledAt = CarbonImmutable::createFromTimestamp($run->scheduled_at, self::TIMEZONE)->format('j M Y H:i T');
							Mail::to(config('app.admin_email'))->send(new SolaXScheduleFailed($scheduledAt, $run->start_time, $run->end_time, $reason));
							$run->notified_at = $now->utc();
							$run->save();
						}
					});
				}
				catch (Throwable $e)
				{
					report($e);
				}
			}
		}

		private function dueRun(CarbonImmutable $now) : ?SolaXScheduleRun
		{
			$hour = $now->hour;

			if (!in_array($hour, [10, 17], true) || $now->minute * 60 >= self::RUN_SECONDS)
			{
				return null;
			}

			$settings = $this->settings();

			if (!$settings['enabled'])
			{
				return null;
			}

			$period = $hour === 10 ? 'afternoon' : 'early';

			return SolaXScheduleRun::firstOrCreate(['scheduled_at' => $now->startOfHour()->timestamp],
			[
				'start_time' => $settings[$period.'Start'],
				'end_time'   => $settings[$period.'End'],
			]);
		}

		private function serial() : string
		{
			return strtoupper(trim((string)config('solax.inverterSerial')));
		}
	}
