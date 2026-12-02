<?php
	namespace App\Http\Controllers;

	use App\Models\Setting;
	use App\Services\HiveFeedback;
	use App\Services\ControlSettings;
	use Carbon\CarbonImmutable;
	use Illuminate\Http\JsonResponse;
	use Illuminate\Http\Request;
	use Illuminate\View\View;
	use JsonException;
	use Throwable;
	use UnexpectedValueException;

	class HiveDataController extends Controller
	{
		public const SETTING_KEY = HiveFeedback::SETTING_KEY;
		public const MAX_PAYLOAD_BYTES = 16384;

		public function receive(Request $request) : JsonResponse
		{
			$token = config('homeAssistant.hiveDataToken');

			if (!is_string($token) || $token === '')
			{
				return response()->json(['message' => 'Hive data receiver is not configured.'], 503);
			}

			$providedToken = $request->bearerToken();

			if (!is_string($providedToken) || !hash_equals($token, $providedToken))
			{
				return response()->json(['message' => 'Unauthorised.'], 401);
			}

			if (!$request->isJson())
			{
				return response()->json(['message' => 'Send the payload as application/json.'], 415);
			}

			if (strlen($request->getContent()) > self::MAX_PAYLOAD_BYTES)
			{
				return response()->json(['message' => 'The JSON payload must not exceed 16 KiB.'], 413);
			}

			try
			{
				// Decode the original body so middleware cannot trim or replace values in the inspection snapshot.
				$payload = json_decode($request->getContent(), false, 64, JSON_THROW_ON_ERROR);
			}
			catch (JsonException)
			{
				return response()->json(['message' => 'The request must contain valid JSON.'], 422);
			}

			if (!is_object($payload) && !is_array($payload))
			{
				return response()->json(['message' => 'The JSON payload must be an object or list.'], 422);
			}

			$receivedAt = CarbonImmutable::now('UTC')->toIso8601String();

			Setting::updateOrCreate(['key' => self::SETTING_KEY], ['value' => json_encode(
			[
				'receivedAt' => $receivedAt,
				'payload'    => $payload,
			], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION)]);

			return response()->json(
			[
				'message'    => 'Hive data received.',
				'receivedAt' => $receivedAt,
			])->header('Cache-Control', 'no-store');
		}

		public function show() : View
		{
			$value = Setting::where('key', self::SETTING_KEY)->value('value');
			$receivedAt = null;
			$payload = null;
			$invalid = false;

			if ($value !== null)
			{
				try
				{
					$snapshot = json_decode($value, false, 512, JSON_THROW_ON_ERROR);

					if (!is_object($snapshot) || !is_string($snapshot->receivedAt ?? null) || (!is_object($snapshot->payload ?? null) && !is_array($snapshot->payload ?? null)))
					{
						throw new UnexpectedValueException('Invalid Hive snapshot.');
					}

					$receivedAt = CarbonImmutable::parse($snapshot->receivedAt)->setTimezone('Europe/London');
					$payload = json_encode($snapshot->payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
				}
				catch (Throwable)
				{
					$invalid = true;
				}
			}

			return view('hive-data',
			[
				'configured' => is_string(config('homeAssistant.hiveDataToken')) && config('homeAssistant.hiveDataToken') !== '',
				'receivedAt' => $receivedAt,
				'payload'    => $payload,
				'invalid'    => $invalid,
				'feedback'   => HiveFeedback::latest(),
				'maxAge'     => ControlSettings::get('nibe.roomTemperatureLookbackMinutes'),
			]);
		}
	}
