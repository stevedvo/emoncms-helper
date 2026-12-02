<?php
	namespace App\Http\Controllers;

	use App\APIs\SolaXAPI;
	use Carbon\CarbonImmutable;
	use Carbon\Exceptions\InvalidFormatException;
	use Illuminate\Http\Response;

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

		public function show(SolaXAPI $api) : Response
		{
			$configured = $api->configured();
			$snapshot = $configured ? $api->latest() : [];
			$sections =
			[
				'battery'  => $this->section('Battery', $snapshot['battery'] ?? [], self::BATTERY_METRICS),
				'inverter' => $this->section('Inverter', $snapshot['inverter'] ?? [], self::INVERTER_METRICS),
			];

			return response()->view('battery', ['configured' => $configured, 'error' => $snapshot['error'] ?? null, 'sections' => $sections])->header('Cache-Control', 'no-store');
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
