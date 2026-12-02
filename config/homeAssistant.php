<?php
	return [
		'baseUrl'                 => "http://homeassistant.local:8123/api/webhook/",
		'adjustHiveThermostatUrl' => "hive_thermostat_adjust",
		'hiveDataToken'           => env('HA_HIVE_DATA_TOKEN'),
		'hiveEntityId'            => env('HA_HIVE_ENTITY_ID', 'climate.petit_pois'),
	];
