<?php
	namespace App\Models;

	use Illuminate\Database\Eloquent\Model;

	class SolaXScheduleRun extends Model
	{
		protected $table = 'solax_schedule_runs';
		protected $fillable = ['scheduled_at', 'start_time', 'end_time'];
		public $timestamps = false;
		protected $casts =
		[
			'scheduled_at'    => 'integer',
			'attempt'         => 'integer',
			'awaiting_result' => 'boolean',
			'notified_at'     => 'datetime',
		];
	}
