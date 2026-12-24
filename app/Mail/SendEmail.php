<?php

declare(strict_types=1);

namespace App\Mail;

use App\Dto\EmailDTO;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Queue\SerializesModels;

class SendEmail extends Mailable
{
    use Queueable;
    use SerializesModels;

    public $emailDTO;

    /**
     * Create a new message instance.
     *
     * @return void
     */
    public function __construct(EmailDTO $emailDTO)
    {
        $this->emailDTO = $emailDTO;
    }

    /**
     * Build the message.
     *
     * @return $this
     */
    public function build()
    {
        return $this->subject(trans('Contact Form'))
            ->view('emails.contact_form')
            ->with([
                'email' => $this->emailDTO->email,
                'phone' => $this->emailDTO->phone,
            ]);
    }
}
