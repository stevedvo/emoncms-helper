<?php
	namespace App\Http\Controllers;

	use App\APIs\SolaXAPI;
	use App\Services\SolaXChargeSchedule;
	use Carbon\CarbonImmutable;
	use Carbon\Exceptions\InvalidFormatException;
	use Illuminate\Http\RedirectResponse;
	use Illuminate\Http\Request;
	use Illuminate\Http\Response;
	use RuntimeException;

	class BatteryController extends Controller
	{
		private const BATTERY_METRICS =
		[
			'batterySOC'           => ['State of charge', '%'],
			'chargeDischargePower' => ['Battery power', 'W'],
			'batteryTemperature'   => ['Battery temperature', '°C'],
			'batteryVoltage'       => ['Battery voltage', 'V'],
		];

		private const INVERTER_METRICS =
		[
			'totalActivePower'    => ['Inverter active power', 'W'],
			'gridPower'           => ['Grid power', 'W'],
			'inverterTemperature' => ['Inverter temperature', '°C'],
			'deviceStatus'        => ['Inverter status code', ''],
		];

		public function show(SolaXAPI $api, SolaXChargeSchedule $schedule) : Response
		{
			$configured = $api->configured();
			$snapshot = $configured ? $api->latest() : [];
			$sections =
			[
				'battery'  => $this->section('Battery', $snapshot['battery'] ?? [], self::BATTERY_METRICS),
				'inverter' => $this->section('Inverter', $snapshot['inverter'] ?? [], self::INVERTER_METRICS),
			];

			$scheduleConfigured = $schedule->configured();
			$windows = [];
			$scheduleError = null;
			if ($scheduleConfigured)
			{
				try
				{
					$windows = $schedule->read();
				}
				catch (RuntimeException $e)
				{
					$scheduleError = $e->getMessage();
				}
			}

			return response()->view('battery',
			[
				'configured'         => $configured,
				'cloudInverterSerial' => trim((string)config('solax.inverterSerial')),
				'error'              => $snapshot['error'] ?? null,
				'sections'           => $sections,
				'scheduleConfigured' => $scheduleConfigured,
				'windows'            => $windows,
				'scheduleError'      => $scheduleError,
			])->header('Cache-Control', 'no-store');
		}

		public function updateWindow(Request $request, SolaXChargeSchedule $schedule, int $window) : RedirectResponse
		{
			$bag = 'chargingWindow'.$window;
			$values = $request->validateWithBag($bag,
			[
				'startTime'   => ['required', 'date_format:H:i'],
				'endTime'     => ['required', 'date_format:H:i'],
				'maxCapacity' => ['required', 'integer', 'between:'.SolaXChargeSchedule::MIN_CAPACITY.','.SolaXChargeSchedule::MAX_CAPACITY],
				'revision'    => ['required', 'string', 'size:64'],
			], [],
			[
				'startTime'   => 'start charge time',
				'endTime'     => 'end charge time',
				'maxCapacity' => 'charge max capacity',
			]);

			$redirect = redirect()->to(route('battery').'#charging-windows');
			try
			{
				$changed = $schedule->updateWindow($window,
				[
					'startTime'   => $values['startTime'],
					'endTime'     => $values['endTime'],
					'maxCapacity' => (int)$values['maxCapacity'],
				], $values['revision']);
			}
			catch (RuntimeException $e)
			{
				return $redirect->withErrors(['save' => $e->getMessage()], $bag);
			}

			return $redirect->with('status', $changed ? 'Charging window '.$window.' saved and verified on the inverter.' : 'Charging window '.$window.' already has these settings.');
		}

		private function section(string $title, array $snapshot, array $metrics) : array
		{
			$devices = [];

			foreach ($snapshot['rows'] ?? [] as $row)
			{
				$readings = [];

				foreach ($metrics as $field => [$label, $unit])
				{
					$value = $row[$field] ?? null;
					$value = is_numeric($value) && is_finite((float)$value) ? (float)$value : null;

					$direction = $value === null ? null : match ($field)
					{
						'chargeDischargePower' => $value > 0 ? 'Charging' : ($value < 0 ? 'Discharging' : 'Idle'),
						'gridPower'            => $value > 0 ? 'Exporting' : ($value < 0 ? 'Importing' : 'Idle'),
						default                => null,
					};

					$readings[] = ['label' => $label, 'unit' => $unit, 'value' => $value, 'direction' => $direction];
				}

				$devices[] =
				[
					'serial'     => is_string($row['deviceSn'] ?? null) ? $row['deviceSn'] : null,
					'reportedAt' => $this->reportedAt($row['dataTime'] ?? null),
					'readings'   => $readings,
				];
			}

			return ['title' => $title, 'devices' => $devices, 'error' => $snapshot['error'] ?? null];
		}

		private function reportedAt(mixed $value) : ?CarbonImmutable
		{
			if (!is_string($value) || !preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})$/D', $value))
			{
				return null;
			}

			try
			{
				return CarbonImmutable::parse($value)->setTimezone('Europe/London');
			}
			catch (InvalidFormatException)
			{
				return null;
			}
		}
	}
