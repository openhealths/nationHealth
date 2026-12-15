<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Dto\Division\Ehealth;
use App\Livewire\Division\Forms\DivisionForm;
use App\Livewire\LegalEntity\CreateLegalEntity;
use App\Livewire\LegalEntity\EditLegalEntity;
use App\Livewire\LegalEntity\LegalEntity;
use App\Livewire\Person\Forms\PersonForm;
use App\Models\LegalEntity as LegalEntityModel;
use App\Models\LegalEntityType;
use App\Rules\InDictionary;
use App\Traits\Addresses\AddressSearch;
use App\Traits\Addresses\ReceptionAddressSearch;
use App\View\Components\Forms\AddressesReception;
use App\View\Components\Forms\AddressesSearch;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Livewire\Component;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use ReflectionProperty;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\TestCase;

class AddressRegionValidationTest extends TestCase
{
    use MocksBasicDictionaries;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cache.default' => 'array']);
        Http::preventStrayRequests();
        new ReflectionProperty(InDictionary::class, 'dictionaryCache')->setValue(null, []);
        $this->mockBasicDictionaries([
            'ADDRESS_TYPE' => ['RESIDENCE' => 'Проживання', 'RECEPTION' => 'Приймання'],
            'STREET_TYPE' => ['STREET' => 'Вулиця'],
            'DIVISION_TYPE' => ['LICENSED_UNIT' => 'Місце надання послуг'],
        ]);

        $entity = new LegalEntityModel(['status' => 'ACTIVE']);
        $entity->setRelation('type', new LegalEntityType(['name' => LegalEntityModel::TYPE_OUTPATIENT]));
        $this->app->instance('legalEntity', $entity);
    }

    protected function tearDown(): void
    {
        new ReflectionProperty(InDictionary::class, 'dictionaryCache')->setValue(null, []);
        parent::tearDown();
    }

    protected function address(array $fields): array
    {
        return $fields + [
            'type' => 'RESIDENCE', 'country' => 'UA', 'area' => 'М.КИЇВ',
            'settlement' => 'КИЇВ', 'settlementType' => 'CITY',
            'settlementId' => 'adaa4abf-f530-461c-bcbf-a0ac210d955b',
        ];
    }

    public static function districts(): array
    {
        return [
            'absent' => [[], false],
            'null' => [['region' => null], false],
            'empty' => [['region' => ''], false],
            'spaces' => [['region' => '   '], false],
            'unicode whitespace' => [['region' => "\u{00a0}\t"], false],
            'placeholder' => [['region' => '-'], false],
            'padded placeholder' => [['region' => ' - '], false],
            'registry name' => [['region' => 'БУЧАНСЬКИЙ'], true],
            'manual name' => [['region' => 'Шевченківський (вручну)'], true],
            'hyphenated name' => [['region' => "КАМ'ЯНЕЦЬ-ПОДІЛЬСЬКИЙ"], true],
            'entered spacing and case' => [['region' => ' Шевченківський район '], true],
        ];
    }

    #[DataProvider('districts')]
    public function test_legal_entity_create_and_edit_use_the_validated_district(array $fields, bool $keep): void
    {
        foreach ([CreateLegalEntity::class, EditLegalEntity::class] as $class) {
            $component = new $class();
            $component->address = $this->address($fields);
            $this->assertSame([], $component->addressValidation());
            $payload = new ReflectionMethod(LegalEntity::class, 'prepareDataForRequest')->invoke($component, [
                'owner' => ['noTaxId' => false], 'accreditationShow' => false, 'archivationShow' => false,
            ]);

            $this->assertSame($keep ? $fields : [], array_intersect_key($payload['residence_address'], ['region' => true]));
        }
    }

    #[DataProvider('districts')]
    public function test_division_prepares_both_addresses_after_validation(array $fields, bool $keep): void
    {
        $component = new class extends Component
        {
            use AddressSearch;
            use ReceptionAddressSearch;

            public DivisionForm $divisionForm;
        };
        $component->address = $this->address($fields);
        $component->receptionAddress = array_replace($component->address, ['type' => 'RECEPTION']);
        $form = new DivisionForm($component, 'divisionForm');
        $component->divisionForm = $form;
        $form->showReceptionAddress = true;
        $form->setDivision([
            'name' => 'Main division', 'type' => 'LICENSED_UNIT', 'email' => 'division@example.com',
            'location' => ['latitude' => 50.45, 'longitude' => 30.52],
            'phones' => [['type' => 'MOBILE', 'number' => '+380501234567']],
            'workingHours' => ['mon' => [['08:00', '17:00']]],
        ]);

        $this->assertSame('', $form->doValidation());
        $payload = objectMapper()->map($form, Ehealth::class)->toArray();

        $this->assertCount(2, $payload['addresses']);
        $this->assertEqualsCanonicalizing(['RESIDENCE', 'RECEPTION'], array_column($payload['addresses'], 'type'));

        foreach ($payload['addresses'] as $address) {
            $this->assertSame($keep ? $fields : [], array_intersect_key($address, ['region' => true]));
        }
    }

    #[DataProvider('districts')]
    public function test_patient_validation_excludes_only_empty_districts_in_each_address(array $fields, bool $keep): void
    {
        $form = new PersonForm(new class extends Component {}, 'form');
        $form->person['addresses'] = [$this->address($fields), $this->address($fields)];
        $rules = [];
        foreach ([0, 1] as $index) {
            $addressRules = new ReflectionMethod(PersonForm::class, 'addressRules')->invoke($form, $index, true);
            $key = "person.addresses.$index.region";
            $rules[$key] = $addressRules[$key];
        }

        $validated = Validator::make(['person' => $form->person], $rules)->validate();

        foreach ([0, 1] as $index) {
            $this->assertSame($keep ? $fields : [], $validated['person']['addresses'][$index] ?? []);
        }
    }

    public function test_non_text_districts_still_fail_validation(): void
    {
        $form = new PersonForm(new class extends Component {}, 'form');

        foreach ([123, false, ['name' => 'Район']] as $value) {
            $address = $this->address(['region' => $value]);
            $form->person['addresses'] = [$address];
            $personRules = new ReflectionMethod(PersonForm::class, 'addressRules')->invoke($form, 0, true);

            foreach ([
                ['address.region', ['address' => $address], AddressesSearch::getAddressRules($address)],
                ['receptionAddress.region', ['receptionAddress' => $address], AddressesReception::getAddressRules($address)],
                ['person.addresses.0.region', ['person' => $form->person], $personRules],
            ] as [$key, $data, $rules]) {
                $this->assertTrue(Validator::make($data, [$key => $rules[$key]])->fails());
            }
        }
    }
}
