<?php

declare(strict_types=1);

namespace Tests\Unit\Enums;

use App\Enums\Composition\CompositionCategory;
use App\Enums\Composition\CompositionJobStatus;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Services\Dictionary\Dictionaries\BasicDictionary;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Pins the conclusion enums to the live eHealth dictionaries.
 *
 * The original implementation invented codes (STILL_BIRTH, INDUSTRIAL_ACCIDENT,
 * PROSTHETIC_APPLIANCE and others) and lower-cased the statuses, so these assertions
 * exist to stop values drifting away from COMPOSITION_STATUS and COMPOSITION_CATEGORIES
 * again.
 */
class CompositionEnumsTest extends TestCase
{
    #[Test]
    public function print_template_ids_do_not_use_dictionary_descriptions(): void
    {
        Cache::forever(BasicDictionary::KEY, [[
            'name' => CompositionType::TEMPLATE_DICTIONARY,
            'values' => [
                ['code' => 'NEWBORN', 'description' => 'Медичний висновок про народження', 'is_active' => true],
                ['code' => 'TEMP_DISABILITY', 'description' => 'Медичний висновок про непрацездатність', 'is_active' => true],
            ],
        ]]);
        Cache::forever(BasicDictionary::KEY . ':fresh', true);

        $this->assertSame('1000', CompositionType::NEWBORN->printTemplateId());
        $this->assertSame('1001', CompositionType::TEMP_DISABILITY->printTemplateId());
    }

    #[Test]
    public function print_template_ids_accept_explicit_numeric_mappings(): void
    {
        Cache::forever(BasicDictionary::KEY, [[
            'name' => CompositionType::TEMPLATE_DICTIONARY,
            'values' => [
                ['code' => 'NEWBORN', 'description' => '1002', 'is_active' => true],
                ['code' => 'TEMP_DISABILITY', 'description' => '1003', 'is_active' => true],
            ],
        ]]);
        Cache::forever(BasicDictionary::KEY . ':fresh', true);

        $this->assertSame('1002', CompositionType::NEWBORN->printTemplateId());
        $this->assertSame('1003', CompositionType::TEMP_DISABILITY->printTemplateId());
    }

    #[Test]
    public function job_statuses_have_ukrainian_labels(): void
    {
        app()->setLocale('uk');
        $this->assertSame('Очікує обробки', CompositionJobStatus::PENDING->label());
        $this->assertSame('Обробку завершено', CompositionJobStatus::DONE->label());
        $this->assertSame('Запит відхилено', CompositionJobStatus::FAILED->label());
    }

    #[Test]
    public function statuses_match_the_dictionary_codes(): void
    {
        $this->assertSame(
            ['PRELIMINARY', 'FINAL', 'AMENDED', 'ENTERED_IN_ERROR'],
            CompositionStatus::remoteValues(),
        );
    }

    #[Test]
    public function status_resolution_accepts_the_hyphenated_spelling_used_by_the_search_filter(): void
    {
        $this->assertSame(CompositionStatus::ENTERED_IN_ERROR, CompositionStatus::fromEHealth('ENTERED-IN-ERROR'));
        $this->assertSame(CompositionStatus::ENTERED_IN_ERROR, CompositionStatus::fromEHealth('ENTERED_IN_ERROR'));
        $this->assertSame(CompositionStatus::FINAL, CompositionStatus::fromEHealth('final'));
    }

    #[Test]
    public function status_resolution_returns_null_for_unknown_and_empty_input(): void
    {
        $this->assertNull(CompositionStatus::fromEHealth(null));
        $this->assertNull(CompositionStatus::fromEHealth('DRAFT'));
        $this->assertNull(CompositionStatus::fromEHealth(''));
        $this->assertNull(CompositionStatus::fromEHealth('SOMETHING_ELSE'));
    }

    #[Test]
    public function only_a_preliminary_conclusion_can_be_signed_and_only_a_final_one_can_be_cancelled(): void
    {
        $this->assertFalse(CompositionStatus::DRAFT->isSignable());
        $this->assertTrue(CompositionStatus::PRELIMINARY->isSignable());
        $this->assertFalse(CompositionStatus::FINAL->isSignable());

        $this->assertTrue(CompositionStatus::FINAL->isCancellable());
        $this->assertFalse(CompositionStatus::PRELIMINARY->isCancellable());
        $this->assertFalse(CompositionStatus::ENTERED_IN_ERROR->isCancellable());
        $this->assertFalse(CompositionStatus::AMENDED->isCancellable());
    }

    #[Test]
    public function a_birth_conclusion_has_exactly_one_category(): void
    {
        $this->assertSame(
            [CompositionCategory::LIVE_BIRTH],
            CompositionCategory::forType(CompositionType::NEWBORN),
        );
    }

    #[Test]
    public function disability_categories_match_the_dictionary_codes(): void
    {
        $codes = array_map(
            static fn(CompositionCategory $category) => $category->value,
            CompositionCategory::forType(CompositionType::TEMP_DISABILITY),
        );

        $this->assertSame(
            [
                'SICKNESS',
                'CHILD_CARE',
                'FAMILY_CARE',
                'PARENTAL_CARE',
                'PREGNANCY',
                'QUARANTINE',
                'COVID19',
                'TEMP_TRANSFER',
                'PROSTHETIC',
                'RESTORATION',
            ],
            $codes,
        );
    }

    #[Test]
    public function categories_invented_by_the_earlier_implementation_no_longer_exist(): void
    {
        foreach (['STILL_BIRTH', 'INDUSTRIAL_ACCIDENT', 'PROSTHETIC_APPLIANCE', 'CARE_OF_SICK_FAMILY_MEMBER'] as $code) {
            $this->assertNull(
                CompositionCategory::tryFrom($code),
                "$code is not a COMPOSITION_CATEGORIES value and must not be reintroduced.",
            );
        }
    }

    #[Test]
    public function every_category_reports_the_type_it_belongs_to(): void
    {
        $this->assertSame(CompositionType::NEWBORN, CompositionCategory::LIVE_BIRTH->type());
        $this->assertSame(CompositionType::TEMP_DISABILITY, CompositionCategory::PREGNANCY->type());
    }

    #[Test]
    public function only_pregnancy_restricts_the_selectable_validity_periods(): void
    {
        $this->assertTrue(CompositionCategory::PREGNANCY->hasRestrictedValidityPeriods());
        $this->assertFalse(CompositionCategory::SICKNESS->hasRestrictedValidityPeriods());
    }

    #[Test]
    public function an_unidentified_patient_is_limited_to_sickness_and_child_care(): void
    {
        $this->assertTrue(CompositionCategory::SICKNESS->isAllowedForPreperson());
        $this->assertTrue(CompositionCategory::CHILD_CARE->isAllowedForPreperson());
        $this->assertFalse(CompositionCategory::PREGNANCY->isAllowedForPreperson());
        $this->assertFalse(CompositionCategory::COVID19->isAllowedForPreperson());
    }

    #[Test]
    public function authorised_positions_depend_on_the_clinical_category(): void
    {
        $this->assertEqualsCanonicalizing(
            ['P5', 'P6', 'P8', 'P34', 'P103'],
            CompositionCategory::LIVE_BIRTH->allowedAuthorPositions(),
        );

        $this->assertContains('P56', CompositionCategory::SICKNESS->allowedAuthorPositions());
        $this->assertNotContains('P56', CompositionCategory::PREGNANCY->allowedAuthorPositions());
    }

    #[Test]
    public function type_options_pair_ehealth_codes_with_ukrainian_labels(): void
    {
        app()->setLocale('uk');
        $this->assertSame([
            'NEWBORN' => 'Висновок про народження',
            'TEMP_DISABILITY' => 'Висновок про тимчасову непрацездатність',
        ], CompositionType::options());
    }

    #[Test]
    public function each_type_has_its_own_cancellation_reason_dictionary(): void
    {
        $this->assertSame(
            'COMPOSITION_CANCELLATION_REASONS_NEWBORN',
            CompositionType::NEWBORN->cancellationReasonDictionary(),
        );
        $this->assertSame(
            'COMPOSITION_CANCELLATION_REASONS_TEMP_DISABILITY',
            CompositionType::TEMP_DISABILITY->cancellationReasonDictionary(),
        );
    }
}
