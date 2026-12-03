<?php

declare(strict_types=1);

namespace Tests\Unit\Rules;

use App\Services\Dictionary\Collections\BasicDictionaryCollection;
use App\Services\Dictionary\DictionaryManager;
use App\Traits\FormTrait;
use Tests\TestCase;

class ObservationAnswerDictionaryTest extends TestCase
{
    public function test_missing_dictionary_is_skipped_when_loading_form_dictionaries(): void
    {
        $missing = 'eHealth/LOINC/LL1937-3';
        $values = [['code' => 'yes', 'description' => 'Yes', 'is_active' => true]];
        $catalog = new BasicDictionaryCollection([
            ['name' => 'required', 'values' => $values],
            ['name' => 'available', 'values' => $values]
        ]);
        $this->mock(DictionaryManager::class)->shouldReceive('basics')->andReturn($catalog);

        $form = new class {
            use FormTrait { getDictionary as public; }

            public array $dictionaryNames = ['required'];
        };
        $form->dictionaryNames = ['required', $missing, 'available'];
        $form->getDictionary();
        self::assertSame(['required' => ['yes' => 'Yes'], 'available' => ['yes' => 'Yes']], $form->dictionaries);

        $form->dictionaryNames = ['missing-core', 'available'];
        $form->getDictionary();
        self::assertArrayNotHasKey('missing-core', $form->dictionaries);
        self::assertSame(['yes' => 'Yes'], $form->dictionaries['available']);
    }
}
