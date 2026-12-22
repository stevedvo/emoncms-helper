<?php
	namespace App\Models;

	use Illuminate\Database\Eloquent\Model;

	class SolaXChargeSession extends Model
	{
		protected $table = 'solax_charge_sessions';
		protected $guarded = ['id'];
		public $timestamps = false;

		protected $casts =
		[
			'decision_temperature'     => 'float',
			'decision_soc'             => 'float',
			'actual_start_temperature' => 'float',
			'actual_start_soc'         => 'float',
			'end_temperature'          => 'float',
			'end_soc'                  => 'float',
			'schedule_applied'         => 'boolean',
			'interrupted'              => 'boolean',
			'manual_override'          => 'boolean',
			'learning_valid'           => 'boolean',
			'samples'                  => 'array',
		];
	}
