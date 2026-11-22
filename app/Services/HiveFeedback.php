<?php
	namespace App\Services;

	use App\Models\Setting;
	use Carbon\CarbonImmutable;
	use Throwable;

	class HiveFeedback
	{
		public const SETTING_KEY = 'hive_data';
		public const REQUEST_KEY = 'hiveTargetRequest';
		private const CLOCK_SKEW_SECONDS = 60;

		public static function latest() : ?array
		{
			$value = Setting::where('key', self::SETTING_KEY)->value('value');

			try
			{
				$snapshot = json_decode($value ?? 'null', true, 64, JSON_THROW_ON_ERROR);
				$payload = $snapshot['payload'] ?? null;

				if (!is_array($payload) || ($payload['entity_id'] ?? null) !== config('homeAssistant.hiveEntityId') || ($payload['available'] ?? null) !== true)
				{
					return null;
				}

				if (!in_array($payload['state'] ?? null, ['heat', 'auto', 'off'], true) || !in_array($payload['temperature_unit'] ?? null, ['°C', 'C'], true))
				{
					return null;
				}

				$receivedAt = self::timestamp($snapshot['receivedAt'] ?? null);
				// last_updated is a conservative fallback for HA versions without last_reported.
				$reportedAt = self::timestamp($payload['last_reported'] ?? $payload['last_updated'] ?? null);
				$now = CarbonImmutable::now('UTC');
				$oldest = $now->subMinutes(ControlSettings::get('nibe.roomTemperatureLookbackMinutes'));
				$newest = $now->addSeconds(self::CLOCK_SKEW_SECONDS);

				if ($receivedAt === null || $reportedAt === null || $receivedAt->isBefore($oldest) || $reportedAt->isBefore($oldest) || $receivedAt->isAfter($newest) || $reportedAt->isAfter($newest))
				{
					return null;
				}

				return
				[
					'temperature'       => self::number($payload['current_temperature'] ?? null),
					'targetTemperature' => self::number($payload['target_temperature'] ?? null),
					'receivedAt'        => $receivedAt,
					'reportedAt'        => $reportedAt,
					'state'             => $payload['state'],
				];
			}
			catch (Throwable)
			{
				return null;
			}
		}

		public static function targetConfirmed(int $target, ?array $feedback) : bool
		{
			if ($feedback === null || $feedback['targetTemperature'] !== (float)$target)
			{
				return false;
			}

			if ($target === ControlSettings::get('hive.targetOnTemp') && $feedback['state'] === 'off')
			{
				// A matching number does not confirm heat demand while the thermostat is switched off.
				return false;
			}

			$value = Setting::where('key', self::REQUEST_KEY)->value('value');

			if ($value === null)
			{
				return true;
			}

			try
			{
				$request = json_decode($value, true, 64, JSON_THROW_ON_ERROR);
				$requestedAt = self::timestamp($request['requestedAt'] ?? null);
				$previousReportedAt = self::timestamp($request['previousReportedAt'] ?? null);

				if (($request['targetTemperature'] ?? null) !== $target || $requestedAt === null || $feedback['receivedAt']->isBefore($requestedAt) || $feedback['reportedAt']->isBefore($requestedAt->subSeconds(self::CLOCK_SKEW_SECONDS)))
				{
					return false;
				}

				// A repeated heartbeat must not acknowledge an intervening command using the same old HA report.
				return $previousReportedAt === null ? $feedback['reportedAt']->greaterThanOrEqualTo($requestedAt) : $feedback['reportedAt']->isAfter($previousReportedAt);
			}
			catch (Throwable)
			{
				return false;
			}
		}

		public static function recordTargetRequest(int $target, ?array $feedback) : void
		{
			// Save the attempt before calling HA: a failed HTTP response can still mean the command reached it.
			Setting::updateOrCreate(['key' => self::REQUEST_KEY], ['value' => json_encode(
			[
				'targetTemperature'  => $target,
				'requestedAt'        => CarbonImmutable::now('UTC')->toISOString(),
				'previousReportedAt' => ($feedback['reportedAt'] ?? null)?->toISOString(),
			], JSON_THROW_ON_ERROR)]);
		}

		private static function timestamp(mixed $value) : ?CarbonImmutable
		{
			if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D', $value))
			{
				return null;
			}

			return CarbonImmutable::parse($value);
		}

		private static function number(mixed $value) : ?float
		{
			return is_numeric($value) && is_finite((float)$value) ? (float)$value : null;
		}
	}
