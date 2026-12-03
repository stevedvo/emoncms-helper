<?php
	use Illuminate\Database\Migrations\Migration;
	use Illuminate\Database\Schema\Blueprint;
	use Illuminate\Support\Facades\Schema;

	return new class extends Migration
	{
		public function up() : void
		{
			Schema::create('solax_schedule_runs', function(Blueprint $table)
			{
				$table->id();
				$table->unsignedBigInteger('scheduled_at')->unique();
				$table->char('start_time', 5);
				$table->char('end_time', 5);
				$table->unsignedTinyInteger('attempt')->default(0);
				$table->boolean('awaiting_result')->default(false);
				$table->string('status', 12)->default('pending')->index();
				$table->string('last_error', 500)->nullable();
				$table->timestamp('notified_at')->nullable();
			});
		}

		public function down() : void
		{
			Schema::dropIfExists('solax_schedule_runs');
		}
	};
