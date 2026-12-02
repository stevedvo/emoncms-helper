<?php
	namespace App\Console\Commands;

	use App\Services\SolaXScheduleAutomation;
	use Illuminate\Console\Command;

	class SolaXScheduleTick extends Command
	{
		protected $signature = 'solax:schedule-tick';
		protected $description = 'Track scheduled SolaX charging updates and email unresolved failures';

		public function handle(SolaXScheduleAutomation $automation) : void
		{
			$automation->tick();
		}
	}
