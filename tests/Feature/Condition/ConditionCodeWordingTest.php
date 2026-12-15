<?php

declare(strict_types=1);

namespace Tests\Feature\Condition;

use App\Livewire\Condition\ConditionIndex;
use App\Models\MedicalEvents\Sql\CodeableConcept;
use App\Models\MedicalEvents\Sql\Coding;
use App\Models\MedicalEvents\Sql\Condition;
use App\Services\Dictionary\Collections\BasicDictionaryCollection;
use App\Services\Dictionary\DictionaryManager;
use App\View\PatientSummaryCards;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A condition's code is named in the wording in force when the condition was created, the same way on the condition
 * page, in the list of conditions and in the patient summary.
 */
class ConditionCodeWordingTest extends TestCase
{
    private const string SYSTEM = 'eHealth/ICPC2/condition_codes';

    protected function setUp(): void
    {
        parent::setUp();

        $this->mock(DictionaryManager::class)->shouldReceive('basics')->andReturn(new BasicDictionaryCollection([[
            'name' => self::SYSTEM,
            'is_active' => true,
            'values' => [
                ['code' => 'A03', 'description' => 'Гарячка', 'is_active' => false, 'inserted_at' => '2017-01-01T00:00:00Z'],
                ['code' => 'A03', 'description' => 'Лихоманка', 'is_active' => true, 'inserted_at' => '2025-06-01T00:00:00Z'],
                ['code' => 'A29', 'description' => 'Інші загальні симптоми', 'is_active' => false, 'inserted_at' => '2017-01-01T00:00:00Z'],
            ],
        ]]));
    }

    /**
     * Codes whose dictionary value changed after the condition was created, with the name the condition keeps.
     *
     * @return array
     */
    public static function changedCodes(): array
    {
        return [
            'renamed since' => ['A03', 'Гарячка'],
            'withdrawn since' => ['A29', 'Інші загальні симптоми'],
        ];
    }

    /**
     * The condition page, the list and the summary card show one name for one stored condition.
     *
     * @param  string  $code
     * @param  string  $expected
     * @return void
     */
    #[DataProvider('changedCodes')]
    public function test_the_condition_page_the_list_and_the_summary_name_the_code_alike(string $code, string $expected): void
    {
        $condition = $this->storedCondition($code);
        $row = [
            'ehealthInsertedAt' => $condition->ehealthInsertedAt,
            'clinicalStatus' => 'active',
            'code' => ['coding' => [['system' => self::SYSTEM, 'code' => $code]]],
        ];

        $this->assertSame($expected, $condition->codeDisplay);
        $this->assertSame($expected, new ConditionIndex()->dictionaryLabel($row, 'code'));
        $this->assertSame("$code | $expected", new PatientSummaryCards([])->collection('conditions', [$row])[0]['title']);
    }

    /**
     * A current diagnosis has no creation moment of its own, so the summary names it as of its condition's creation.
     *
     * @return void
     */
    public function test_a_diagnosis_in_the_summary_is_named_as_of_its_condition_creation(): void
    {
        $diagnosis = [
            'conditionInsertedAt' => $this->storedCondition('A03')->ehealthInsertedAt,
            'clinicalStatus' => 'active',
            'code' => ['coding' => [['system' => self::SYSTEM, 'code' => 'A03']]],
        ];

        $this->assertSame('A03 | Гарячка', new PatientSummaryCards([])->collection('diagnoses', [$diagnosis])[0]['title']);
    }

    /**
     * A diagnosis whose condition is not stored locally has no date to go by and shows the current name.
     *
     * @return void
     */
    public function test_a_diagnosis_without_a_stored_condition_shows_the_current_name(): void
    {
        $diagnosis = [
            'clinicalStatus' => 'active',
            'code' => ['coding' => [['system' => self::SYSTEM, 'code' => 'A03']]],
        ];

        $this->assertSame('A03 | Лихоманка', new PatientSummaryCards([])->collection('diagnoses', [$diagnosis])[0]['title']);
    }

    /**
     * A condition stored with the given code, created in eHealth on 10.03.2025.
     *
     * @param  string  $code
     * @return Condition
     */
    private function storedCondition(string $code): Condition
    {
        $concept = new CodeableConcept()->setRelation(
            'coding',
            new Collection([new Coding()->forceFill(['system' => self::SYSTEM, 'code' => $code])]),
        );

        return new Condition()
            ->setRawAttributes(['ehealth_inserted_at' => '2025-03-10 08:00:00'])
            ->setRelation('code', $concept);
    }
}
