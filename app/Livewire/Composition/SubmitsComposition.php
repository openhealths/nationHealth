<?php

declare(strict_types=1);

namespace App\Livewire\Composition;

use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Exceptions\MedicalEvents\CompositionGuardException;
use App\Exceptions\MedicalEvents\CompositionSubmissionException;
use App\Jobs\ProcessComposition;
use App\Models\MedicalEvents\Sql\CompositionLink;
use App\Models\User;
use App\Repositories\MedicalEvents\Repository;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

trait SubmitsComposition
{
    /**
     * Avoid reserving an attempt when the session cannot send it.
     *
     * @throws CompositionGuardException
     */
    private function submissionUser(): User
    {
        $user = Auth::user();
        if (!$user || !legalEntity() || !session(config('ehealth.api.oauth.bearer_token'))) {
            throw new CompositionGuardException(__('compositions.errors.submission_unavailable'));
        }

        return $user;
    }

    /** A lost receipt leaves the reservation in place until a read confirms the outcome. */
    private function sendComposition(CompositionLink $operation, callable $send): void
    {
        try {
            $receipt = $send()->validate();
        } catch (EHealthValidationException|EHealthResponseException|EHealthConnectionException|ValidationException $exception) {
            if ($exception instanceof EHealthValidationException
                || ($exception instanceof EHealthResponseException && $exception->response->clientError() && $exception->getCode() !== 408)) {
                Repository::composition()->failSubmission($operation, [__('compositions.errors.async_job_failed')]);

                throw $exception;
            }

            Log::warning('Composition submission outcome is unknown', [
                'operationId' => $operation->id, 'exception' => $exception::class, 'code' => $exception->getCode(),
            ]);

            throw new CompositionSubmissionException(__('compositions.errors.submission_unconfirmed'), previous: $exception);
        }

        ProcessComposition::track($operation, $receipt);
    }
}
