<?php

declare(strict_types=1);

namespace Tests\Unit\Rules;

use App\Repositories\ObservationConfigRepository;
use App\Rules\MedicalEvents\ObservationValue;
use App\Services\Dictionary\Collections\BasicDictionaryCollection;
use App\Services\Dictionary\DictionaryManager;
use App\Traits\FormTrait;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class ObservationAnswerDictionaryTest extends TestCase
{
    public function test_missing_answer_list_only_blocks_observations_that_need_it(): void
    {
        $missing = 'eHealth/LOINC/LL1937-3';
        $values = [['code' => 'yes', 'description' => 'Yes', 'is_active' => true]];
        $catalog = new BasicDictionaryCollection([
            ['name' => 'required', 'values' => $values],
            ['name' => 'available', 'values' => $values]
        ]);
        $this->mock(DictionaryManager::class)->shouldReceive('basics')->andReturn($catalog);
        $configs = $this->mock(ObservationConfigRepository::class);
        $configs->shouldReceive('valueMap')->andReturn([
            '95127-7' => [$missing, 'valueCodeableConcept', ''],
            'other' => ['available', 'valueCodeableConcept', '']
        ]);
        $configs->shouldReceive('componentMap')->andReturn([
            'panel' => ['components' => [['required' => true, 'valueType' => 'valueCodeableConcept', 'binding' => $missing]]]
        ]);

        $form = new class {
            use FormTrait { getDictionary as public; }

            public array $dictionaryNames = ['required'];
        };
        $form->dictionaryNames = ['required', $missing, 'available'];
        $form->getDictionary();
        self::assertSame(['required' => ['yes' => 'Yes'], 'available' => ['yes' => 'Yes'], $missing => []], $form->dictionaries);

        $validator = Validator::make(['observations' => [
            ['codeCode' => '95127-7', 'dictionaryName' => 'available', 'valueCodeableConcept' => 'yes'],
            ['codeCode' => 'other', 'valueCodeableConcept' => 'yes'],
            ['codeCode' => 'panel', 'valueQuantityValue' => 1]
        ]], ['observations.*' => [new ObservationValue()]]);
        self::assertSame(['observations.0', 'observations.2'], $validator->errors()->keys());
        self::assertSame(__('observations.validation.answer_list_unavailable'), $validator->errors()->first('observations.0'));

        $form->dictionaryNames = ['missing-core', 'available'];
        $form->getDictionary();
        self::assertSame([], $form->dictionaries['missing-core']);
        self::assertSame(['yes' => 'Yes'], $form->dictionaries['available']);
    }
}
