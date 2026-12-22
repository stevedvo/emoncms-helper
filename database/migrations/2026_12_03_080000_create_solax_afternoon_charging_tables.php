<?php
	use Illuminate\Database\Migrations\Migration;
	use Illuminate\Database\Schema\Blueprint;
	use Illuminate\Support\Facades\Schema;

	return new class extends Migration
	{
		public function up() : void
		{
			Schema::create('solax_charge_sessions', function(Blueprint $table)
			{
				$table->id();
				$table->date('charge_date')->unique();
				$table->foreignId('run_id')->nullable()->unique()->constrained('solax_schedule_runs');
				$table->unsignedBigInteger('decision_at');
				$table->decimal('decision_temperature', 6, 2)->nullable();
				$table->decimal('decision_soc', 5, 2)->nullable();
				$table->unsignedTinyInteger('temperature_bucket')->nullable()->index();
				$table->unsignedSmallInteger('estimated_power')->nullable();
				$table->unsignedSmallInteger('duration_minutes')->nullable();
				$table->unsignedTinyInteger('target_soc');
				$table->char('profile', 64)->nullable();
				$table->unsignedBigInteger('scheduled_start_at')->nullable();
				$table->unsignedBigInteger('actual_start_at')->nullable();
				$table->decimal('actual_start_temperature', 6, 2)->nullable();
				$table->decimal('actual_start_soc', 5, 2)->nullable();
				$table->unsignedBigInteger('target_reached_at')->nullable();
				$table->unsignedBigInteger('end_reading_at')->nullable();
				$table->decimal('end_temperature', 6, 2)->nullable();
				$table->decimal('end_soc', 5, 2)->nullable();
				$table->boolean('schedule_applied')->nullable();
				$table->boolean('interrupted')->nullable();
				$table->boolean('manual_override')->nullable();
				$table->boolean('learning_valid')->nullable();
				$table->string('learning_exclusion')->nullable();
				$table->json('samples')->nullable();
				$table->string('review_reason', 500)->nullable();
				$table->unsignedBigInteger('review_sent_at')->nullable();
				$table->unsignedBigInteger('finished_at')->nullable()->index();
			});

			Schema::create('solax_charge_recommendations', function(Blueprint $table)
			{
				$table->unsignedTinyInteger('temperature')->primary();
				$table->char('profile', 64);
				$table->unsignedSmallInteger('minutes');
				$table->unsignedInteger('valid_observations');
				$table->unsignedBigInteger('last_observed_at');
				$table->unsignedBigInteger('recommendation_updated_at');
			});
		}

		public function down() : void
		{
			Schema::dropIfExists('solax_charge_recommendations');
			Schema::dropIfExists('solax_charge_sessions');
		}
	};
