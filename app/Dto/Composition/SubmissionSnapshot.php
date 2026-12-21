<?php

declare(strict_types=1);

namespace App\Dto\Composition;

final readonly class SubmissionSnapshot
{
    public function __construct(
        public array $form,
        public array $encounter,
        public ?array $authMethod = null,
    ) {}

    /** Keep the wizard format used by existing jobs and their review links. */
    public function toArray(): array
    {
        $snapshot = ['form' => $this->form, 'encounter' => $this->encounter];
        if ($this->authMethod !== null) {
            $snapshot['authMethod'] = $this->authMethod;
        }

        return $snapshot;
    }
}
