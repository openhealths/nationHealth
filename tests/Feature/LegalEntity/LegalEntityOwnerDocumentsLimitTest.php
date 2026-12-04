<?php

declare(strict_types=1);

namespace Tests\Feature\LegalEntity;

use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class LegalEntityOwnerDocumentsLimitTest extends TestCase
{
    #[DataProvider('documentTypes')]
    public function test_passport_and_national_id_reduce_the_documents_limit_only_when_both_are_allowed(array $types, int $expectedLimit): void
    {
        config(['ehealth.employee_identity_document_types' => $types]);

        $html = view('livewire.legal-entity.step._step_owner', [
            'errors' => new ViewErrorBag(),
            'isEdit' => false,
            'isDetails' => false,
            'dictionaries' => ['GENDER' => [], 'POSITION' => []],
        ])->render();

        $this->assertStringContainsString('x-show="owner.documents.length < ' . $expectedLimit . '"', $html);
    }

    public static function documentTypes(): array
    {
        return [
            'both present' => [['PASSPORT', 'NATIONAL_ID', 'REFUGEE_CERTIFICATE'], 2],
            'only passport' => [['PASSPORT', 'REFUGEE_CERTIFICATE'], 2],
            'only national id' => [['NATIONAL_ID', 'REFUGEE_CERTIFICATE'], 2],
            'neither' => [['REFUGEE_CERTIFICATE', 'TEMPORARY_PASSPORT'], 2],
            'none' => [[], 0],
        ];
    }
}
