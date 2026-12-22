<?php
	namespace App\APIs;

	use Carbon\CarbonImmutable;
	use Carbon\Exceptions\InvalidFormatException;
	use GuzzleHttp\Exception\RequestException as GuzzleRequestException;
	use Illuminate\Contracts\Cache\LockTimeoutException;
	use Illuminate\Http\Client\ConnectionException;
	use Illuminate\Http\Client\PendingRequest;
	use Illuminate\Http\Client\Response;
	use Illuminate\Support\Facades\Cache;
	use Illuminate\Support\Facades\Http;
	use UnexpectedValueException;

	class SolaXAPI
	{
		private const HOST = 'https://openapi-eu.solaxcloud.com';
		private const SNAPSHOT_SECONDS = 60;

		public function configured() : bool
		{
			return $this->setting('clientId') !== '' && $this->setting('clientSecret') !== '' && $this->setting('inverterSerial') !== '';
		}

		public function latest() : array
		{
			$inverterSerial = $this->setting('inverterSerial');
			$batterySerial = $this->setting('batterySerial');
			$key = $this->tokenKey().':readings:'.hash('sha256', $inverterSerial.':'.$batterySerial);

			return Cache::remember($key, self::SNAPSHOT_SECONDS, function() use ($inverterSerial)
			{
				try
				{
					$this->accessToken();
				}
				catch (UnexpectedValueException|ConnectionException|GuzzleRequestException $e)
				{
					return ['error' => $this->message($e)];
				}

				return [
					'battery'  => $this->latestBattery(),
					'inverter' => $this->readDevice(1, $inverterSerial),
				];
			});
		}

		public function latestBattery() : array
		{
			$serial = $this->setting('batterySerial') ?: $this->setting('inverterSerial');
			$key = $this->tokenKey().':battery:'.hash('sha256', $serial);
			return Cache::remember($key, self::SNAPSHOT_SECONDS, fn () => $this->readDevice(2, $serial));
		}

		public static function reportedAt(mixed $value) : ?CarbonImmutable
		{
			if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value))
			{
				return null;
			}

			try
			{
				$date = CarbonImmutable::parse($value);
				return $date->format('Y-m-d\TH:i:s') === substr($value, 0, 19) ? $date->setTimezone('Europe/London') : null;
			}
			catch (InvalidFormatException)
			{
				return null;
			}
		}

		private function readDevice(int $deviceType, string $serial) : array
		{
			$query =
			[
				'snList'        => $serial,
				'deviceType'    => $deviceType,
				'businessType'  => 1,
				'requestSnType' => 1,
			];

			try
			{
				$token = $this->accessToken();
				$response = $this->request()->withToken($token, 'bearer')->get('/openapi/v2/device/realtime_data', $query);

				if ($response->status() === 401 || in_array((int)$response->json('code'), [10400, 10401, 10402], true))
				{
					$token = $this->accessToken($token);
					$response = $this->request()->withToken($token, 'bearer')->get('/openapi/v2/device/realtime_data', $query);
				}

				$rows = $response->json('result');

				if (!$response->successful() || !in_array($response->json('code'), [10000, '10000'], true) || !is_array($rows) || !array_is_list($rows))
				{
					throw new UnexpectedValueException('SolaX could not return readings. Check Data Monitoring Service access and the device serial number.'.$this->status($response));
				}

				return ['rows' => array_filter($rows, fn ($row) => is_array($row) && $row !== []), 'error' => null];
			}
			catch (UnexpectedValueException|ConnectionException|GuzzleRequestException $e)
			{
				return ['rows' => [], 'error' => $this->message($e)];
			}
		}

		private function accessToken(?string $rejected = null) : string
		{
			$key = $this->tokenKey();
			$token = Cache::get($key);

			if ($token !== null && $token !== $rejected)
			{
				return $token;
			}

			try
			{
				// Issuing a token can invalidate the previous one for this application.
				return Cache::lock($key.':refresh', 15)->block(7, function() use ($key, $rejected)
				{
					$token = Cache::get($key);

					if ($token !== null && $token !== $rejected)
					{
						return $token;
					}

					$response = $this->request()->asForm()->post('/openapi/auth/oauth/token',
					[
						'client_id'     => $this->setting('clientId'),
						'client_secret' => $this->setting('clientSecret'),
						'grant_type'    => 'client_credentials',
					]);

					$token = $response->json('result.access_token');

					if (!$response->successful() || !in_array($response->json('code'), [0, '0'], true) || !is_string($token) || trim($token) === '')
					{
						throw new UnexpectedValueException('SolaX authentication failed. Check the Developer Portal Client ID, Client Secret and account region.'.$this->status($response));
					}

					$lifetime = (int)$response->json('result.expires_in', 3600);
					Cache::put($key, $token, max(1, $lifetime - 60));

					return $token;
				});
			}
			catch (LockTimeoutException)
			{
				throw new UnexpectedValueException('SolaX authentication is already in progress. Refresh in a minute.');
			}
		}

		private function request() : PendingRequest
		{
			$request = Http::baseUrl(self::HOST)->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(6);

			if (PHP_OS_FAMILY === 'Windows' && defined('CURLSSLOPT_NATIVE_CA'))
			{
				$request->withOptions(['curl' => [CURLOPT_SSL_OPTIONS => CURLSSLOPT_NATIVE_CA]]);
			}

			return $request;
		}

		private function setting(string $key) : string
		{
			return trim((string)config('solax.'.$key));
		}

		private function tokenKey() : string
		{
			return 'solax:token:'.hash('sha256', self::HOST.':'.$this->setting('clientId').':'.$this->setting('clientSecret'));
		}

		private function status(Response $response) : string
		{
			$code = $response->json('code');

			return $response->successful() && is_numeric($code) ? ' SolaX code '.(int)$code.'.' : ' HTTP '.$response->status().'.';
		}

		private function message(UnexpectedValueException|ConnectionException|GuzzleRequestException $e) : string
		{
			if ($e instanceof GuzzleRequestException && in_array($e->getHandlerContext()['errno'] ?? null, [60, 77], true))
			{
				return 'Could not verify the SolaX Cloud certificate. Check the trusted certificates available to PHP.';
			}

			return $e instanceof UnexpectedValueException ? $e->getMessage() : 'Could not reach SolaX Cloud. Refresh in a minute.';
		}
	}
