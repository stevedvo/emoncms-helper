<?php
	namespace App\Mail;

	use Illuminate\Mail\Mailable;

	class SolaXAfternoonReview extends Mailable
	{
		public function __construct(public string $chargeDate, public string $reason) { }

		public function build() : self
		{
			return $this->subject('SolaX afternoon charging needs manual review')->text('emails.solax_afternoon_review');
		}
	}
