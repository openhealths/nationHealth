<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Dto\EmailDTO;
use App\Http\Requests\SendEmailRequest;
use App\Services\EmailService;
use Illuminate\Http\JsonResponse;

class EmailController extends Controller
{
    protected $emailService;

    public function __construct(EmailService $emailService)
    {
        $this->emailService = $emailService;
    }

    /**
     * Send an email.
     *
     * @param  SendEmailRequest  $request
     * @return JsonResponse
     */
    public function sendEmail(SendEmailRequest $request): JsonResponse
    {
        // Create an instance of the DTO
        $data = $request->validated();

        $emailDTO = new EmailDTO(
            $data['email'],
            $data['phone'],
        );

        // Send email using the service
        $result = $this->emailService->sendEmail($emailDTO);

        return response()->json([
            'success' => $result['success'],
            'message' => $result['message'],
        ], $result['success'] ? 200 : 500);
    }
}
