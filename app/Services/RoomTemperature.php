<?php
	namespace App\Services;

	use App\Http\Controllers\EmonController;
	use App\Models\ActivityLog;
	use App\Models\Setting;
	use Carbon\CarbonImmutable;

	class RoomTemperature
	{
		public const RADIATOR_SOURCE_KEY = 'radiatorTemperatureSource';

		public static function read(string $feedName) : ?array
		{
			$value = EmonController::getLatestEmonData($feedName, 'local', ControlSettings::get('nibe.roomTemperatureLookbackMinutes'));

			if (is_numeric($value) && is_finite((float)$value))
			{
				return ['temperature' => (float)$value, 'source' => 'emonTH'];
			}

			if ($feedName === 'Rad_temperature')
			{
				$feedback = HiveFeedback::latest();

				if ($feedback !== null && $feedback['temperature'] !== null)
				{
					return ['temperature' => round($feedback['temperature'], 1), 'source' => 'Hive'];
				}
			}

			return null;
		}

		public static function recordRadiatorSource(?array $reading) : void
		{
			$previous = json_decode(Setting::where('key', self::RADIATOR_SOURCE_KEY)->value('value') ?? 'null', true);
			$source = $reading['source'] ?? 'unavailable';

			Setting::updateOrCreate(['key' => self::RADIATOR_SOURCE_KEY], ['value' => json_encode(
			[
				'source'      => $source,
				'temperature' => $reading['temperature'] ?? null,
				'checkedAt'   => CarbonImmutable::now('UTC')->toIso8601String(),
			], JSON_THROW_ON_ERROR)]);

			if (($previous['source'] ?? null) !== $source)
			{
				ActivityLog::create(
				[
					'controller' => self::class,
					'method'     => __FUNCTION__,
					'level'      => 'info',
					'message'    => 'Radiator temperature source: '.$source.'; temperature '.json_encode($reading['temperature'] ?? null).'.',
				]);
			}
		}
	}
