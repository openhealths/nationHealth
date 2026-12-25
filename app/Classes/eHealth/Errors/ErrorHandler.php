<?php

declare(strict_types=1);

namespace App\Classes\eHealth\Errors;

class ErrorHandler
{
    /**
     * Translate known eHealth errors and format their messages.
     *
     * @param  array  $error
     * @return array{errors: list<string>}
     */
    public function handleError(array $error)
    {
        $errorMessages = [];

        if (isset($error['error']['invalid']) && is_array($error['error']['invalid'])) {
            foreach ($error['error']['invalid'] as $invalidEntry) {
                $entry = $invalidEntry['entry'] ?? 'Unknown';
                $entryType = $invalidEntry['entry_type'] ?? 'Unknown';
                $rules = $invalidEntry['rules'] ?? [];
                foreach ($rules as $rule) {
                    if (!isset($rule['description']) && isset($error['error']['message'])) {
                        continue;
                    }

                    $description = $rule['description'] ?? 'No description';

                    // TODO:: change it to more comprehensive translation handling (will be done in future PR)
                    if ($entry === '$.drfo' && in_array($description, ['Does not match the signer drfo', 'has invalid format'], true)) {
                        $translationKey = $description === 'Does not match the signer drfo'
                            ? 'errors.ehealth.messages.signer_drfo_mismatch'
                            : 'errors.ehealth.messages.invalid_format';

                        $errorMessages[] = __(':field: :message', [
                            'field' => __('forms.tax_id'),
                            'message' => __($translationKey),
                        ]);

                        continue;
                    }

                    if (
                        $description === 'required property issued_by was not present'
                        && preg_match('/^\$\.owner\.documents\[\d+\]\.issued_by$/D', $entry) === 1
                    ) {
                        $errorMessages[] = __('errors.ehealth.messages.owner_document_issuer_required');
                    } elseif (
                        $description === 'required property issued_at was not present'
                        && preg_match('/^\$\.owner\.documents\[\d+\]\.issued_at$/D', $entry) === 1
                    ) {
                        $errorMessages[] = __('errors.ehealth.messages.owner_document_issued_at_required');
                    } else {
                        $errorMessages[] = __("Помилка в полі ':entry' (Тип: :type): :description", [
                            'entry' => $entry,
                            'type' => $entryType,
                            'description' => $description,
                        ]);
                    }
                }
            }
        }

        if ($errorMessages === []) {
            $message = $error['error']['message'] ?? 'No valid error information provided.';

            $errorMessages[] = $this->translateMessage($message);
        }

        return (['errors' => $errorMessages]);
    }

    /**
     * Translate known eHealth messages and leave unknown messages unchanged.
     *
     * @param  string  $message
     * @return string
     */
    private function translateMessage(string $message): string
    {
        $translations = [
            'Does not match the signer last name' => 'errors.ehealth.messages.signer_last_name_mismatch',
            'Failed to send email due to status attempts limit' => 'errors.ehealth.messages.email_send_attempts_limit',
        ];

        return isset($translations[$message]) ? __($translations[$message]) : $message;
    }
}
