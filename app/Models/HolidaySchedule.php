<?php
	namespace App\Models;

	use Carbon\CarbonImmutable;
	use Illuminate\Database\Eloquent\Builder;
	use Illuminate\Database\Eloquent\Collection;
	use Illuminate\Database\Eloquent\Model;

	class HolidaySchedule extends Model
	{
		public const MAX_REDUCTION = 10;

		protected $fillable = ['starts_at', 'ends_at', 'rad_reduction', 'ufh_reduction'];

		protected $casts =
		[
			'starts_at'     => 'immutable_datetime',
			'ends_at'       => 'immutable_datetime',
			'rad_reduction' => 'integer',
			'ufh_reduction' => 'integer',
		];

		public function scopeActiveBetween(Builder $query, CarbonImmutable $from, CarbonImmutable $through) : Builder
		{
			return $query->where('starts_at', '<=', $through->utc())->where('ends_at', '>', $from->utc());
		}

		// A null reduction means the zone is operating normally. Zero still counts as on holiday.
		public static function reductionsAt(CarbonImmutable $time, ?Collection $schedules = null) : array
		{
			$active = $schedules === null ? self::activeBetween($time, $time)->get() : $schedules->filter(fn(self $schedule) => $schedule->starts_at <= $time && $time < $schedule->ends_at);

			return
			[
				'rad' => $active->max('rad_reduction'),
				'ufh' => $active->max('ufh_reduction'),
			];
		}

		public static function suspendsHotWaterAt(CarbonImmutable $time) : bool
		{
			$reductions = self::reductionsAt($time);

			return $reductions['rad'] !== null && $reductions['ufh'] !== null;
		}
	}
