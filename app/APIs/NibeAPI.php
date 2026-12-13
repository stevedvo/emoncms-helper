<?php
	namespace App\APIs;

	use Exception;
	use Throwable;
	use JsonException;
	use UnexpectedValueException;
	use App\Models\ActivityLog;
	use App\Models\NibeParameter;
	use App\Models\Setting;
	use App\Services\ControlSettings;
	use Carbon\CarbonImmutable;
	use Illuminate\Database\Eloquent\Collection;
	use Illuminate\Support\Facades\Log;

	class NibeAPI
	{
		private const CONNECT_TIMEOUT_SECONDS = 10;
		private const REQUEST_TIMEOUT_SECONDS = 60;

		private ?string  $nibeClientId;
		private ?string  $nibeClientSecret;
		private ?string  $nibeSystemId;
		private ?string  $nibeDeviceId;
		private ?Setting $nibeTokenCurrent;
		private ?Setting $nibeTokenExpiry;
		private ?Setting $nibeTokenRefresh;
		private ?string  $nibeTokenUrl;
		private ?string  $nibeFunctionUrl;
		private bool     $readOnly;

		public function __construct()
		{
			$settings = Setting::all();

			$this->nibeClientId     = config("nibe.clientId");
			$this->nibeClientSecret = config("nibe.clientSecret");
			$this->nibeSystemId     = config("nibe.systemId");
			$this->nibeDeviceId     = config("nibe.deviceId");
			$this->nibeTokenCurrent = $settings->where("key", "nibe_token_current")->first();
			$this->nibeTokenExpiry  = $settings->where("key", "nibe_token_expiry")->first();
			// $this->nibeTokenRefresh = $settings->where("key", "nibe_token_refresh")->first();
			$this->nibeTokenUrl     = config("nibe.tokenUrl");
			$this->nibeFunctionUrl  = config("nibe.functionUrl");
			$this->readOnly         = ControlSettings::get('nibe.collectDataOnly');

			if (is_null($this->nibeTokenCurrent) || is_null($this->nibeTokenExpiry)/* || is_null($this->nibeTokenRefresh)*/)
			{
				throw new Exception("Invalid NIBE token parameters");
			}

			$this->verifyAccessToken();
		}

		private function verifyAccessToken() : void
		{
			try
			{
				$now = CarbonImmutable::now();
				$tokenExpiry = CarbonImmutable::createFromTimestamp($this->nibeTokenExpiry->value);

				if ($tokenExpiry->isBefore($now))
				{
					if (is_null($this->nibeClientId) || is_null($this->nibeClientSecret))
					{
						throw new Exception("Cannot renew NIBE access token: invalid Client ID/Secret");
					}

					$response = API::post($this->nibeTokenUrl)->withTimeouts(self::CONNECT_TIMEOUT_SECONDS, self::REQUEST_TIMEOUT_SECONDS)->formData(
					[
						'grant_type'    => "client_credentials",
						'client_id'     => $this->nibeClientId,
						'client_secret' => $this->nibeClientSecret,
						// 'refresh_token' => $this->nibeTokenRefresh->value,
						'scope'         => "READSYSTEM WRITESYSTEM",
					])->send();

					$body = json_decode((string)$response->getBody(), true);
					// Log::info($body);

					$this->nibeTokenCurrent->value = $body['access_token'];
					$this->nibeTokenExpiry->value  = $now->addSeconds($body['expires_in'])->format("U");
					// $this->nibeTokenRefresh->value = $body['refresh_token'];

					$this->nibeTokenCurrent->save();
					$this->nibeTokenExpiry->save();
					// $this->nibeTokenRefresh->save();
				}
			}
			catch (Throwable $e)
			{
				throw $e;
			}
		}

		public function getParameterData() : array
		{
			$url = $this->nibeFunctionUrl."/devices/".$this->nibeDeviceId."/points";
			$response = API::get($url)->withTimeouts(self::CONNECT_TIMEOUT_SECONDS, self::REQUEST_TIMEOUT_SECONDS)->headers(['Authorization' => "Bearer ".$this->nibeTokenCurrent->value])->send();
			$body = (string)$response->getBody();
			$context = 'HTTP '.$response->getStatusCode().'; '.strlen($body).' bytes';

			if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300)
			{
				throw new UnexpectedValueException('NIBE points response had an unexpected status ('.$context.').');
			}

			if (trim($body) === '')
			{
				throw new UnexpectedValueException('NIBE points response was empty ('.$context.').');
			}

			try
			{
				$points = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
			}
			catch (JsonException $e)
			{
				throw new UnexpectedValueException('NIBE points response contained invalid JSON ('.$context.'): '.$e->getMessage().'.', 0, $e);
			}

			// Decoding with associative arrays makes an empty JSON object look like [], so check the root too.
			if (!is_array($points) || !array_is_list($points) || !str_starts_with(ltrim($body), '['))
			{
				throw new UnexpectedValueException('NIBE points response was not a JSON list of points ('.$context.').');
			}

			foreach ($points as $index => $point)
			{
				if (!is_array($point) || !array_key_exists('parameterId', $point) || !array_key_exists('timestamp', $point) || !array_key_exists('value', $point))
				{
					throw new UnexpectedValueException('NIBE points response contained an invalid point at index '.$index.'; expected parameterId, timestamp and value ('.$context.').');
				}
			}

			return $points;
		}

		public function isReadOnly() : bool
		{
			return $this->readOnly;
		}

		// False means the write was skipped. Unacknowledged writes still throw.
		public function setParameterData(array $parameterData) : bool
		{
			if ($this->readOnly)
			{
				ActivityLog::create(
				[
					'controller' => __CLASS__,
					'method'     => __FUNCTION__,
					'level'      => 'info',
					'message'    => 'Collect Data Only active. Skipped NIBE parameter changes: '.json_encode($parameterData),
				]);

				return false;
			}

			try
			{
				$url = $this->nibeFunctionUrl."/devices/".$this->nibeDeviceId."/points";
				$response = API::patch($url)->withTimeouts(self::CONNECT_TIMEOUT_SECONDS, self::REQUEST_TIMEOUT_SECONDS)->headers(['Authorization' => "Bearer ".$this->nibeTokenCurrent->value])->json($parameterData)->send();

				$responseBody = json_decode((string)$response->getBody(), true);

				$errors = [];

				foreach ($parameterData as $parameterId => $value)
				{
					if (!isset($responseBody[$parameterId]))
					{
						$errors[] = "No response for parameter #".$parameterId;
					}
					elseif ($responseBody[$parameterId] != "modified")
					{
						$errors[] = "Parameter #".$parameterId." not modified";
					}
				}

				if (count($errors) > 0)
				{
					throw new Exception("Error(s) with request: ".implode("; ", $errors));
				}

				return true;
			}
			catch (Throwable $e)
			{
				throw $e;
			}
		}
	}
