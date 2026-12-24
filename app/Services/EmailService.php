<?php

declare(strict_types=1);

namespace App\Services;

use App\Dto\EmailDTO;
use App\Mail\SendEmail;
use Illuminate\Support\Facades\Mail;

class EmailService
{
    public function sendEmail(EmailDTO $emailDTO): array
    {
        $result = [];
        $result['success'] = false;

        try {
            $email = config('app.email');
            Mail::to($email)->send(new SendEmail($emailDTO));

            //* Email sent successfully
            $result['success'] = true;
            $result['message'] = __('forms.message_sent_successfully');
        } catch (\Exception $e) {
            report($e);

            $result['message'] = __('forms.contact_form_send_failed');
        }

        return $result;
    }
}
