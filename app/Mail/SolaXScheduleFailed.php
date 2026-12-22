<?php
	namespace App\Mail;

	use Illuminate\Mail\Mailable;

	class SolaXScheduleFailed extends Mailable
	{
		public function __construct(public string $scheduledAt, public string $startTime, public string $endTime, public string $reason) { }

		public function build() : self
		{
			return $this->subject('SolaX Window 1 schedule update failed (start '.$this->startTime.')')->view('emails.solax_schedule_failed');
		}
	}
