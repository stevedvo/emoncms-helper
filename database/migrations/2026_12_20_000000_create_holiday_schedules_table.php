<?php
	use Illuminate\Database\Migrations\Migration;
	use Illuminate\Database\Schema\Blueprint;
	use Illuminate\Support\Facades\Schema;

	return new class extends Migration
	{
		public function up() : void
		{
			Schema::create('holiday_schedules', function(Blueprint $table)
			{
				$table->id();
				$table->dateTime('starts_at');
				$table->dateTime('ends_at')->index();
				$table->unsignedTinyInteger('rad_reduction')->nullable();
				$table->unsignedTinyInteger('ufh_reduction')->nullable();
				$table->timestamps();
			});
		}

		public function down() : void
		{
			Schema::dropIfExists('holiday_schedules');
		}
	};
