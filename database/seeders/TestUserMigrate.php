<?php

declare(strict_types=1);

namespace Database\Seeders;

use Exception;
use RuntimeException;
use App\Models\User;
use App\Models\Person\Person;
use App\Enums\JobStatus;
use App\Enums\User\Role;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use App\Models\Employee\EmployeeRequest;

class TestUserMigrate extends Seeder
{
    public function run(): void
    {
        if (blank(config('ehealth.test.client_id')) || blank(config('ehealth.test.client_secret'))) {
            throw new Exception('Test eHealth client ID and secret must be configured before seeding the OWNER.');
        }

        try {
            DB::transaction(function () {
                $guards = activeGuards();

                $ownerRoles = DB::table('roles')
                    ->where('name', Role::OWNER->value)
                    ->whereIn('guard_name', $guards)
                    ->pluck('id', 'guard_name');

                $missingGuards = array_diff($guards, $ownerRoles->keys()->all());

                if ($guards === [] || $missingGuards !== []) {
                    throw new RuntimeException(__('OWNER role is missing for the required guards: :guards', [
                        'guards' => implode(', ', $missingGuards) ?: __('none configured'),
                    ]));
                }

                $legalEntityType = DB::table('legal_entity_types')->where('name', 'PRIMARY_CARE')->first();

                if (!$legalEntityType) {
                    throw new RuntimeException(__('The PRIMARY_CARE legal entity type is missing.'));
                }

                $legalEntityId = DB::table('legal_entities')->insertGetId([
                    'uuid' => config('ehealth.test.client_id'),
                    'client_id' => config('ehealth.test.client_id'),
                    'client_secret' => config('ehealth.test.client_secret'),
                    'accreditation' => json_encode([
                        'category' => 'SECOND',
                        'expiry_date' => new Carbon('2027-02-28'),
                        'issued_date' => new Carbon('2017-02-28'),
                        'order_date' => new Carbon('2017-02-28'),
                        'order_no' => 'fd123443',
                    ]),
                    'archive' => json_encode([
                        [
                            'date' => new Carbon('2017-02-28'),
                            'place' => 'вул. Грушевського 15'
                        ]
                    ]),
                    'beneficiary' => 'Безшейко Віталій Григорович',
                    'edr' => json_encode([
                        'edrpou' => '3139821559',
                        'id' => '8ac2c0b8-e236-4d3c-9603-cc6c5f645d31',
                        'kveds' => [
                            [
                                'code' => '86.90',
                                'is_primary' => false,
                                'name' => 'Інша діяльність у сфері охорони здоров\'я',
                            ],
                            [
                                'code' => '85.60',
                                'is_primary' => false,
                                'name' => 'Допоміжна діяльність у сфері освіти',
                            ],
                            [
                                'code' => '85.59',
                                'is_primary' => false,
                                'name' => 'Інші види освіти, н.в.і.у.',
                            ],
                            [
                                'code' => '74.90',
                                'is_primary' => false,
                                'name' => 'Інша професійна, наукова та технічна діяльність, н.в.і.у.',
                            ],
                            [
                                'code' => '74.30',
                                'is_primary' => false,
                                'name' => 'Надання послуг перекладу',
                            ],
                            [
                                'code' => '58.29',
                                'is_primary' => false,
                                'name' => 'Видання іншого програмного забезпечення',
                            ],
                            [
                                'code' => '58.11',
                                'is_primary' => false,
                                'name' => 'Видання книг',
                            ],
                            [
                                'code' => '58.14',
                                'is_primary' => false,
                                'name' => 'Видання журналів і періодичних видань',
                            ],
                            [
                                'code' => '62.09',
                                'is_primary' => false,
                                'name' => 'Інша діяльність у сфері інформаційних технологій і комп\'ютерних систем',
                            ],
                            [
                                'code' => '62.03',
                                'is_primary' => false,
                                'name' => 'Діяльність із керування комп\'ютерним устаткованням',
                            ],
                            [
                                'code' => '62.02',
                                'is_primary' => false,
                                'name' => 'Консультування з питань інформатизації',
                            ],
                            [
                                'code' => '62.01',
                                'is_primary' => true,
                                'name' => 'Комп\'ютерне програмування',
                            ]
                        ],
                        'legal_form' => null,
                        'name' => 'БЕЗШЕЙКО ВІТАЛІЙ ГРИГОРОВИЧ',
                        'public_name' => 'БЕЗШЕЙКО ВІТАЛІЙ ГРИГОРОВИЧ',
                        'registration_address' => [
                            'address' => 'Україна, 02093, місто Київ, ВУЛИЦЯ АННИ АХМАТОВОЇ, будинок 22, квартира 22',
                            'country' => 'Україна',
                            'parts' => [
                                'atu' => 'місто Київ',
                                'atu_code' => '8036300000',
                                'building' => null,
                                'building_type' => null,
                                'house' => '22',
                                'house_type' => 'будинок',
                                'num' => '22',
                                'num_type' => 'квартира',
                                'street' => 'ВУЛИЦЯ АННИ АХМАТОВОЇ',
                            ],
                            'zip' => '02000',
                        ],
                        'short_name' => null,
                        'state' => 1,
                    ]),
                    'edr_verified' => null,
                    'edrpou' => '3139821559',
                    'email' => 'vitaliybezsh+fop@gmail.com',
                    'inserted_by' => '4261eacf-8008-4e62-899f-de1e2f7065f0',
                    'is_active' => true,
                    'nhs_comment' => '',
                    'nhs_reviewed' => true,
                    'nhs_verified' => true,
                    'receiver_funds_code' => '777',
                    'status' => 'ACTIVE',
                    'sync_status' => 'COMPLETED',
                    'legal_entity_type_id' => $legalEntityType->id,
                    'updated_by' => '4261eacf-8008-4e62-899f-de1e2f7065f0',
                    'website' => 'www.openhealths.com',
                    'inserted_at' => new Carbon('2024-06-06T12:41:30.000000Z'),
                    'created_at' => new Carbon('2024-10-17T13:29:18.000000Z'),
                    'updated_at' => new Carbon('2024-10-17T13:29:24.000000Z'),
                ]);

                $this->command->info("\n\tINFO: A new LegalEntity entry has been successfully inserted into the database");

                DB::table('addresses')->insertGetId([
                    'type' => 'RESIDENCE',
                    'country' => 'UA',
                    'area' => 'М.КИЇВ',
                    'region' => null,
                    'settlement' => 'Київ',
                    'settlement_type' => 'CITY',
                    'settlement_id' => 'adaa4abf-f530-461c-bcbf-a0ac210d955b',
                    'street_type' => 'STREET',
                    'street' => 'Анни Ахматової',
                    'building' => '22',
                    'apartment' => '22',
                    'zip' => '02000',
                    'addressable_type' => 'App\Models\LegalEntity',
                    'addressable_id' => $legalEntityId,
                    'created_at' => new Carbon('2025-03-06T15:41:30Z'),
                    'updated_at' => new Carbon('2025-03-10T13:40:10Z'),
                ]);

                $this->command->info("\tINFO: A new Address entry has been successfully inserted into the database");

                DB::table('licenses')->insertGetId([
                    'uuid' => '869b92a2-5511-45c3-beca-b5c9e3ad099b',
                    'type' => 'MSP',
                    'is_active' => true,
                    'legal_entity_id' => $legalEntityId,
                    'issued_by' => 'Кваліфікаційна комісія',
                    'issued_date' => new Carbon('2017-02-28'),
                    'active_from_date' => new Carbon('2017-02-28'),
                    'order_no' => 'ВА43234',
                    'license_number' => 'fd123443',
                    'expiry_date' => new Carbon('2027-02-28'),
                    'what_licensed' => 'реалізація наркотичних засобів',
                    'is_primary' => true,
                    'created_at' => new Carbon('2024-06-06T15:41:30Z'),
                    'updated_at' => new Carbon('2024-09-10T13:40:10Z'),
                ]);

                $this->command->info("\tINFO: A new License entry has been successfully inserted into the database");

                $partyId = DB::table('parties')->insertGetId(
                    [
                        'uuid' => 'ef7ba1a8-ddf1-474e-96a5-61ed9ef42574',
                        'last_name' => 'Безшейко',
                        'first_name' => 'Віталій',
                        'second_name' => 'Григорович',
                        'birth_date' => new Carbon('1987-10-02'),
                        'gender' => 'MALE',
                        'tax_id' => '3139821559',
                        'no_tax_id' => false,
                        'about_myself' => null,
                        'working_experience' => null,
                    ]
                );

                $this->command->info("\tINFO: A new Party entry has been successfully inserted into the database");

                DB::table('documents')->insertGetId([
                    'type' => 'PASSPORT',
                    'number' => 'РО892742',
                    'issued_by' => 'Рокитнянський РОВД',
                    'issued_at' => new Carbon('2025-03-27'),
                    'expiration_date' => null,
                    'documentable_type' => 'App\Models\Relations\Party',
                    'documentable_id' => $partyId
                ]);

                $this->command->info("\tINFO: A new Document entry has been successfully inserted into the database");

                DB::table('phones')->insertGetId(
                    [
                        'type' => 'MOBILE',
                        'number' => '+380506491244',
                        'phoneable_type' => 'App\Models\LegalEntity',
                        'phoneable_id' => $legalEntityId,
                    ]
                );

                DB::table('phones')->insertGetId(
                    [
                        'type' => 'MOBILE',
                        'number' => '+380506491244',
                        'phoneable_type' => 'App\Models\Relations\Party',
                        'phoneable_id' => $partyId,
                    ]
                );

                $this->command->info("\tINFO: A new Phone entries has been successfully inserted into the database");

                $password = Str::random(10);

                $this->command->info("\tINFO: A new User password is generated: '" . $password. "' Please, save it!");

                $ownerUserId = User::insertGetId(
                    [
                        'uuid' => '012db340-445d-4afa-852c-2f9d636c3b21',
                        'email' => 'vitaliybezsh+fop@gmail.com',
                        'password' => Hash::make($password),
                        'email_verified_at' => new Carbon('2026-08-26T11:03:57Z'),
                        'party_id' => $partyId,
                        'current_team_id' => null,
                        'profile_photo_path' => null,
                        'settings' => null,
                        'priv_settings' => null,
                        'is_blocked' => null,
                        'block_reason' => null,
                        'person_id' => null,
                        'inserted_at' => new Carbon('2026-08-26T11:03:57Z'),
                        'created_at' => new Carbon('2026-08-26T11:03:57Z'),
                        'updated_at' => new Carbon('2026-08-26T11:03:57Z'),
                    ]
                );

                $this->command->info("\tINFO: A new User entry has been successfully inserted into the database");

                foreach ($ownerRoles as $ownerRoleId) {
                    DB::table('model_has_roles')->insert([
                        'role_id' => $ownerRoleId,
                        'model_type' => 'App\Models\User',
                        'model_id' => $ownerUserId,
                        'legal_entity_id' => $legalEntityId,
                    ]);
                }

                $employeeId = DB::table('employees')->insertGetId([
                    'uuid' => '65223c10-c88c-40ff-8199-90788d4727f2',
                    'division_uuid' => null,
                    'legal_entity_uuid' => config('ehealth.test.client_id'),
                    'position' => 'P2',
                    'start_date' => '2024-09-05',
                    'end_date' => null,
                    'employee_type' => Role::OWNER->value,
                    'inserted_at' => null,
                    'status' => 'APPROVED',
                    'is_active' => true,
                    'legal_entity_id' => $legalEntityId,
                    'division_id' => null,
                    'user_id' => $ownerUserId,
                    'party_id' => $partyId,
                    'created_at' => new Carbon('2024-11-14T10:37:35.000000Z'),
                    'updated_at' => new Carbon('2024-11-14T10:37:35.000000Z'),
                ]);

                DB::table('employee_users')->insert([
                    'employee_id' => $employeeId,
                    'user_id' => $ownerUserId,
                ]);

                $this->command->info("\tINFO: A new Employee entry has been successfully inserted into the database");

                EmployeeRequest::create([
                    'uuid' => '906dac00-f9a2-4b7a-ad96-f399988c33b2',
                    'division_uuid' => null,
                    'legal_entity_uuid' => config('ehealth.test.client_id'),
                    'position' => 'P2',
                    'start_date' => '2026-08-26',
                    'end_date' => null,
                    'employee_type' => Role::OWNER->value,
                    'inserted_at' => new Carbon('2024-09-05T18:56:03.427768Z'),
                    'status' => 'APPROVED',
                    'employee_id' => $employeeId,
                    'legal_entity_id' => $legalEntityId,
                    'email' => 'vitaliybezsh+fop@gmail.com',
                    'division_id' => null,
                    'user_id' => $ownerUserId,
                    'party_id' => $partyId,
                    'sync_status' => JobStatus::PARTIAL->value,
                    'applied_at' => new Carbon('2024-09-05T19:03:20.918982Z'),
                    'created_at' => new Carbon('2024-09-05T18:56:03.427768Z'),
                    'updated_at' => new Carbon('2024-09-05T18:56:03.427768Z'),
                ]);

                $this->command->info("\tINFO: A new EmployeeRequest entry has been successfully inserted into the database\n");

                $personId = DB::table('persons')->insertGetId([
                    'uuid' => '60c00b7e-b12a-429c-a9cd-4138fd0132cc',
                    'verification_status' => 'VERIFIED',
                    'birth_date' => new Carbon('1985-01-07'),
                    'birth_country' => 'Україна',
                    'birth_settlement' => null, // Here set to null to properly synchronization
                    'gender' => 'MALE',
                    'email' => 'test99@gmail.com',
                    'no_tax_id' => false,
                    'tax_id' => '8888888888',
                    'secret' => 'словоо',
                    'emergency_contact' => json_encode([
                        'phones' => [
                            ['type' => 'MOBILE', 'number' => '+380981547813']
                        ],
                        'last_name' => 'Бабенко',
                        'first_name' => 'Степан'
                    ]),
                    'patient_signed' => true,
                    'process_disclosure_data_consent' => true,
                    'created_at' => new Carbon(),
                    'updated_at' => new Carbon()
                ]);

                DB::table('person_names')->insert([
                    'person_id' => $personId,
                    'language' => 'uk',
                    'first_name' => 'Михайло',
                    'last_name' => 'Грушевський',
                    'second_name' => 'Сергійович',
                    'no_last_name' => false,
                    'created_at' => new Carbon(),
                    'updated_at' => new Carbon()
                ]);

                $this->command->info("\tINFO: A new PersonName entry has been successfully inserted into the database");

                DB::table('phones')->insert([
                    'type' => 'MOBILE',
                    'number' => '+380466879132',
                    'phoneable_type' => 'App\Models\Person\Person',
                    'phoneable_id' => $personId
                ]);

                DB::table('addresses')->insert([
                    'apartment' => '88',
                    'area' => 'М.КИЇВ',
                    'building' => null,
                    'country' => 'UA',
                    'region' => null,
                    'settlement' => 'Київ',
                    'settlement_id' => 'adaa4abf-f530-461c-bcbf-a0ac210d955b',
                    'settlement_type' => 'CITY',
                    'street' => 'Набережна',
                    'street_type' => 'STREET',
                    'type' => 'RESIDENCE',
                    'zip' => '13546',
                    'addressable_type' => 'App\Models\Person\Person',
                    'addressable_id' => $personId
                ]);

                $this->seedTestMother();
            });
        } catch (Exception $err) {
            $this->command->error('ERROR: ' . $err->getMessage());

            throw $err;
        }
    }

    private function seedTestMother(): void
    {
        $mother = Person::firstOrCreate(['uuid' => '3d96fdd6-c439-4983-8b69-f8b9101e7eb0'], [
            'verification_status' => 'IN_REVIEW',
            'birth_date' => '1997-08-17',
            'birth_country' => 'Україна',
            'gender' => 'FEMALE',
            'no_tax_id' => true,
            'emergency_contact' => [
                'phones' => [['type' => 'MOBILE', 'number' => '+380000000000']],
                'last_name' => 'Тестовий',
                'first_name' => 'Андрій',
            ],
            'patient_signed' => false,
            'process_disclosure_data_consent' => true,
        ]);

        if (!$mother->wasRecentlyCreated) {
            return;
        }

        $mother->names()->create([
            'language' => 'uk',
            'first_name' => 'Олена',
            'last_name' => 'Тестова',
            'second_name' => 'Іванівна',
            'no_last_name' => false,
        ]);

        $mother->addresses()->create([
            'area' => 'М.КИЇВ',
            'country' => 'UA',
            'settlement' => 'КИЇВ',
            'settlement_id' => 'adaa4abf-f530-461c-bcbf-a0ac210d955b',
            'settlement_type' => 'CITY',
            'type' => 'RESIDENCE',
        ]);
    }
}
