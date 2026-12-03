<?php
	return [
		'clientId'       => env('SOLAX_CLIENT_ID'),
		'clientSecret'   => env('SOLAX_CLIENT_SECRET'),
		'inverterSerial' => env('SOLAX_INVERTER_SERIAL'),
		'batterySerial'  => env('SOLAX_BATTERY_SERIAL'),
		'modbusHost'     => env('SOLAX_MODBUS_HOST'),
		'modbusPort'     => env('SOLAX_MODBUS_PORT', 502),
		'modbusUnit'     => env('SOLAX_MODBUS_UNIT', 1),
	];
