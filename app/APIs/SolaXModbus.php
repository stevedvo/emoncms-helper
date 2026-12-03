<?php
	namespace App\APIs;

	use RuntimeException;

	class SolaXModbus
	{
		/** @var resource|null */
		private $socket = null;
		private int $unit = 1;
		private int $transaction = 0;
		private int $lastSentAt = 0;

		public function connect() : void
		{
			$host = trim((string)config('solax.modbusHost'));
			$port = filter_var(config('solax.modbusPort'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
			$unit = filter_var(config('solax.modbusUnit'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 247]]);
			$ipv6 = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6);

			if (!$port || !$unit || (!$ipv6 && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)))
			{
				throw new RuntimeException('Check the local SolaX Modbus hostname, port and unit in the app configuration.');
			}

			$address = $ipv6 ? '['.$host.']' : $host;
			$socket = @stream_socket_client('tcp://'.$address.':'.$port, $error, $message, 2);

			if ($socket === false)
			{
				throw new RuntimeException('Could not connect to the inverter over Modbus TCP. Check its local address and port.');
			}

			stream_set_timeout($socket, 2);
			$this->socket = $socket;
			$this->unit = $unit;
		}

		public function close() : void
		{
			if ($this->socket !== null)
			{
				fclose($this->socket);
				$this->socket = null;
			}
		}

		public function readHolding(int $address, int $count) : array
		{
			$response = $this->exchange(pack('Cnn', 3, $address, $count));
			if (strlen($response) !== 2 + 2 * $count || ord($response[1]) !== 2 * $count)
			{
				throw new RuntimeException('The inverter returned an incomplete set of Modbus registers.');
			}

			return array_values(unpack('n*', substr($response, 2)));
		}

		public function writeRegister(int $address, int $value) : void
		{
			$request = pack('Cnn', 6, $address, $value);
			if ($this->exchange($request) !== $request)
			{
				throw new RuntimeException('The inverter returned an unexpected Modbus write acknowledgement.');
			}
		}

		private function exchange(string $request) : string
		{
			// SolaX specifies one second between Modbus instructions on the G3.
			$remaining = 1000000000 - (hrtime(true) - $this->lastSentAt);
			if ($remaining > 0)
			{
				usleep((int)ceil($remaining / 1000));
			}

			$transaction = ++$this->transaction & 0xffff;
			$frame = pack('nnnC', $transaction, 0, strlen($request) + 1, $this->unit).$request;
			$this->lastSentAt = hrtime(true);
			if (@fwrite($this->socket, $frame) !== strlen($frame))
			{
				throw new RuntimeException('The Modbus request could not be sent to the inverter.');
			}

			$header = unpack('ntransaction/nprotocol/nlength/Cunit', $this->read(7));
			if ($header['transaction'] !== $transaction || $header['protocol'] !== 0 || $header['unit'] !== $this->unit || $header['length'] < 3 || $header['length'] > 254)
			{
				throw new RuntimeException('The inverter returned an invalid Modbus header.');
			}

			$response = $this->read($header['length'] - 1);
			if (ord($response[0]) === (ord($request[0]) | 0x80))
			{
				throw new RuntimeException('The inverter rejected the Modbus operation (exception '.ord($response[1]).').');
			}

			if ($response[0] !== $request[0])
			{
				throw new RuntimeException('The inverter returned an unexpected Modbus response.');
			}

			return $response;
		}

		private function read(int $length) : string
		{
			$data = @stream_get_contents($this->socket, $length);

			if ($data === false || strlen($data) !== $length)
			{
				throw new RuntimeException('The inverter did not return a complete Modbus response.');
			}

			return $data;
		}
	}
