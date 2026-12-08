<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

/** The one-time sign-in code for a staff account - see App\Support\StaffLoginOtp. */
class StaffLoginCode extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $code)
    {
    }

    public function build(): static
    {
        return $this->subject(trans('all.message.login_code_mail_subject', ['code' => $this->code]))
            ->markdown('emails.login-code');
    }
}
