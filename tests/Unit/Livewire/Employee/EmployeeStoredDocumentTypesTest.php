<?php

declare(strict_types=1);

namespace Tests\Unit\Livewire\Employee;

use App\Livewire\Employee\EmployeeShow;
use Tests\Concerns\FakesEmployeeDictionaries;
use Tests\TestCase;

/**
 * The document types accepted for new employee requests restrict the choices only, so a stored employee keeps the
 * name of a type accepted when it was created.
 */
class EmployeeStoredDocumentTypesTest extends TestCase
{
    use FakesEmployeeDictionaries;

    /**
     * The page of a stored employee names a document type no longer accepted for requests.
     *
     * @return void
     */
    public function test_a_stored_employee_names_a_document_type_no_longer_accepted(): void
    {
        config(['ehealth.employee_identity_document_types' => ['PASSPORT']]);
        $this->fakeEmployeeDictionaries();

        $page = new EmployeeShow();
        $page->loadDictionaries('2024-05-14T10:12:47Z');

        $this->assertSame(['PASSPORT' => 'Паспорт', 'NATIONAL_ID' => 'ID-картка'], $page->dictionaries['DOCUMENT_TYPE']);
    }
}
