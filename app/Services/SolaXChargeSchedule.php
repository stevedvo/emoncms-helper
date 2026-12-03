<?php
	namespace App\Services;

	use App\APIs\SolaXModbus;
	use Illuminate\Support\Facades\Cache;
	use RuntimeException;

	class SolaXChargeSchedule
	{
		public const MIN_CAPACITY = 5;
		public const MAX_CAPACITY = 100;

		// SolaX Hybrid X1/X3 G3 Modbus V3.21 uses separate read and write addresses.
		private const WRITE_REGISTERS =
		[
			1 => ['startTime' => 0x26, 'endTime' => 0x27, 'maxCapacity' => 0xA4],
			2 => ['startTime' => 0x2A, 'endTime' => 0x2B, 'maxCapacity' => 0xA5],
		];

		public function __construct(private SolaXModbus $modbus)
		{
		}

		public function configured() : bool
		{
			return trim((string)config('solax.modbusHost')) !== '' && $this->serial() !== '';
		}

		public function read() : array
		{
			return $this->withInverter(fn () => $this->readWindows());
		}

		public function updateWindow(int $window, array $values, string $revision) : int
		{
			return $this->withInverter(function() use ($window, $values, $revision)
			{
				$current = $this->readWindows()[$window];
				if (!hash_equals($current['revision'], $revision))
				{
					throw new RuntimeException('This charging window changed since you opened the page. Review the current values before saving again.');
				}

				$changes = array_diff_assoc($values, $current['values']);
				if ($changes === [])
				{
					return 0;
				}

				try
				{
					foreach ($changes as $field => $value)
					{
						$this->modbus->writeRegister(self::WRITE_REGISTERS[$window][$field], $field === 'maxCapacity' ? $value : $this->encodeTime($value));
					}

					$confirmed = $this->readWindows()[$window]['values'];
				}
				catch (RuntimeException $e)
				{
					throw new RuntimeException('Could not confirm the complete update. Review the current inverter settings before trying again. '.$e->getMessage());
				}

				if ($confirmed !== $values)
				{
					throw new RuntimeException('The inverter reports different values after the update. Review the current settings before trying again.');
				}

				return count($changes);
			});
		}

		private function withInverter(callable $operation) : array|int
		{
			if (!$this->configured())
			{
				throw new RuntimeException('Set SOLAX_MODBUS_HOST and SOLAX_INVERTER_SERIAL to connect to the inverter.');
			}

			$serial = $this->serial();
			if (!in_array(substr($serial, 0, 3), ['H1E', 'H1I', 'HCC', 'HUE', 'XRE'], true))
			{
				throw new RuntimeException('The charging-window editor supports the SolaX X1-Hybrid G3.');
			}

			$result = Cache::lock('solax:charging-windows:'.hash('sha256', $serial), 30)->get(function() use ($serial, $operation)
			{
				$this->modbus->connect();

				try
				{
					$reportedSerial = rtrim(pack('n*', ...$this->modbus->readHolding(0x00, 7)), "\0 ");
					if (strcasecmp($reportedSerial, $serial) !== 0)
					{
						throw new RuntimeException('The local inverter serial number does not match SOLAX_INVERTER_SERIAL. Check the Modbus address.');
					}

					return $operation();
				}
				finally
				{
					$this->modbus->close();
				}
			});

			if ($result === false)
			{
				throw new RuntimeException('Another charging-window request is in progress. Try again shortly.');
			}

			return $result;
		}

		private function readWindows() : array
		{
			$times = $this->modbus->readHolding(0x92, 12);
			$capacities = $this->modbus->readHolding(0x10F, 2);
			$windows = [];

			foreach ([1 => 0, 2 => 8] as $window => $offset)
			{
				$capacity = $capacities[$window - 1];
				if ($capacity < self::MIN_CAPACITY || $capacity > self::MAX_CAPACITY)
				{
					throw new RuntimeException('The inverter returned a charge capacity outside the supported range.');
				}

				$values =
				[
					'startTime'   => $this->formatTime($times[$offset], $times[$offset + 1]),
					'endTime'     => $this->formatTime($times[$offset + 2], $times[$offset + 3]),
					'maxCapacity' => $capacity,
				];

				$windows[$window] = ['values' => $values, 'revision' => hash('sha256', implode('|', [$this->serial(), $window, ...array_values($values)]))];
			}

			return $windows;
		}

		private function formatTime(int $hour, int $minute) : string
		{
			if ($hour > 23 || $minute > 59)
			{
				throw new RuntimeException('The inverter returned a charging time outside the supported range.');
			}

			return sprintf('%02d:%02d', $hour, $minute);
		}

		private function encodeTime(string $time) : int
		{
			[$hour, $minute] = explode(':', $time);

			return ((int)$minute << 8) | (int)$hour;
		}

		private function serial() : string
		{
			return strtoupper(trim((string)config('solax.inverterSerial')));
		}
	}
