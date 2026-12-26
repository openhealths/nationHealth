<?php

declare(strict_types=1);

namespace Tests\Feature\Person;

use App\Classes\eHealth\Api\Person as PersonApi;
use App\Classes\eHealth\Api\Verification;
use App\Enums\Person\AuthStep;
use App\Livewire\Person\Forms\PersonForm;
use App\Livewire\Person\Records\PersonalData;
use App\Models\Person\Person;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\ResponseSequence;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Session;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\MocksBasicDictionaries;
use Tests\TestCase;

class OtpAuthenticationMethodTest extends TestCase
{
    use MocksBasicDictionaries;

    private const string PHONE = '+380508887700';
    private const string PERSON = '50320ee5-2bca-472c-a1a0-28e2e003ec2a';
    private const string REQUEST = 'b075f148-7f93-4fc2-b2ec-2d81b19a9b7b';
    private const string METHOD = 'b84893f5-b66b-4431-b023-d5b5c037caef';
    private const string URL = 'https://ehealth.test/api/persons/' . self::PERSON;
    private const array CREATED = ['id' => self::REQUEST, 'channel' => 'MIS', 'status' => 'NEW'];
    private const array APPROVED = ['id' => self::REQUEST, 'channel' => 'MIS', 'status' => 'COMPLETED'];

    private PersonalData $component;
    private ResponseSequence $responses;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'otp_test',
            'database.connections.otp_test' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'ehealth.api.domain' => 'https://ehealth.test',
        ]);
        Schema::create('persons', static function (Blueprint $table): void {
            $table->id();
            $table->uuid();
            $table->date('birth_date');
            $table->timestamps();
        });
        Schema::create('confidant_persons', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('subject_person_id');
        });
        (require database_path('migrations/install/2025_12_10_000046_create_authentication_methods_table.php'))->up();
        Person::create(['uuid' => self::PERSON, 'birth_date' => '1990-01-01']);

        $user = Mockery::mock(User::class);
        $user->shouldReceive('cannot', 'can')->andReturnFalse();
        Auth::shouldReceive('user')->andReturn($user);

        Http::preventStrayRequests();
        Http::record();
        $this->responses = Http::sequence();
        foreach ([PersonApi::class, Verification::class] as $api) {
            $this->app->bind($api, fn() => new $api(Http::getFacadeRoot())->stub([$this->responses])->preventStrayRequests());
        }

        $this->component = new PersonalData();
        $this->component->form = new PersonForm($this->component, 'form');
        $this->component->uuid = self::PERSON;
        $this->component->newPhoneNumber = self::PHONE;
        $this->component->showAuthMethodModal = true;
        $this->component->authStep = AuthStep::ADD_NEW_BY_SMS;
    }

    public function test_verified_phone_is_approved_with_an_empty_object_and_synced(): void
    {
        $this->responses->push(['data' => ['phone_number' => self::PHONE]]);
        $this->queueFirstMethod();
        $this->component->alias = 'Основний';
        $this->component->createOtpAuthMethod();

        Http::assertSentInOrder([
            static fn(Request $r): bool => $r->method() === 'GET' && $r->url() === 'https://ehealth.test/api/verifications/' . self::PHONE,
            static fn(Request $r): bool => $r->method() === 'POST' && $r->url() === self::URL . '/authentication_method_requests'
                && $r->data() === ['action' => 'INSERT', 'authentication_method' => [
                    'type' => 'OTP', 'phone_number' => self::PHONE, 'alias' => 'Основний',
                ]],
            static fn(Request $r): bool => $r->method() === 'PATCH' && $r->body() === '{}'
                && $r->url() === self::URL . '/authentication_method_requests/' . self::REQUEST . '/actions/approve',
            static fn(Request $r): bool => $r->method() === 'GET' && $r->url() === self::URL . '/authentication_methods',
        ]);
        $this->assertFalse($this->component->showAuthMethodModal);
        $this->assertSame(__('patients.messages.new_auth_method_added'), Session::get('success'));
        $this->assertSame('+38050*****00', $this->component->phoneNumber);
        $method = Person::sole()->authenticationMethods()->sole();
        $this->assertSame(self::METHOD, $method->uuid);
        $this->assertSame(self::PHONE, $method->phoneNumber);
    }

    public function test_new_number_needs_ownership_verification_but_no_second_sms(): void
    {
        $this->responses->push(['error' => ['message' => 'Not found']], 404)
            ->push(['data' => ['status' => 'new']], 201)
            ->push(['data' => ['status' => 'VERIFIED']]);
        $this->queueFirstMethod();

        $this->component->createOtpAuthMethod();
        $this->assertSame(AuthStep::VERIFY_PHONE, $this->component->authStep);
        $this->component->code = '3782';
        $this->component->completeVerifyingOwnership();
        $this->assertSame(AuthStep::COMPLETE_VERIFICATION, $this->component->authStep);
        Http::assertSentCount(3);
        $this->component->updatePhoneNumber();

        Http::assertSentCount(6);
        $requests = Http::recorded()->pluck(0);
        $this->assertSame(['code' => 3782], $requests[2]->data());
        $this->assertSame(['type' => 'OTP', 'phone_number' => self::PHONE], $requests[3]['authentication_method']);
        $this->assertSame('{}', $requests[4]->body());
        $this->assertFalse($this->component->showAuthMethodModal);
    }

    public function test_expired_otp_does_not_confirm_ownership_even_when_ehealth_returns_http_200(): void
    {
        $this->responses->push(['data' => ['status' => 'expired', 'active' => false]], 200);
        $this->component->authStep = AuthStep::VERIFY_PHONE;
        $this->component->form->phoneNumber = self::PHONE;
        $this->component->code = '3782';

        $this->component->completeVerifyingOwnership();

        $this->assertNull($this->component->verifiedPhoneNumber);
        $this->assertSame(AuthStep::VERIFY_PHONE, $this->component->authStep);
        $this->assertSame(__('patients.api_errors.phone_number_not_verified'), Session::get('error'));
        Http::assertSentCount(1);
    }

    public function test_changing_the_number_after_verification_requires_a_new_lookup(): void
    {
        $this->responses->push(['data' => ['status' => 'VERIFIED']])
            ->push(['error' => ['message' => 'Not found']], 404)
            ->push(['data' => ['status' => 'new']], 201);
        $this->component->form->phoneNumber = self::PHONE;
        $this->component->code = '3782';
        $this->component->completeVerifyingOwnership();
        $this->component->form->phoneNumber = '+380508887701';
        $this->component->updatePhoneNumber();

        $this->assertSame(AuthStep::VERIFY_PHONE, $this->component->authStep);
        Http::assertNotSent(static fn(Request $r): bool => str_contains($r->url(), 'authentication_method_requests'));
    }

    public function test_null_current_method_does_not_trigger_auto_approval_when_a_local_method_exists(): void
    {
        $this->component->authenticationMethods = [['uuid' => self::METHOD, 'type' => 'THIRD_PERSON']];
        $this->responses->push(['data' => ['phone_number' => self::PHONE]])
            ->push(['data' => self::CREATED, 'urgent' => ['authentication_method_current' => null]], 201);

        $this->component->createOtpAuthMethod();

        Http::assertSentCount(2);
        $this->assertSame(AuthStep::CHANGE_PHONE, $this->component->authStep);
        $this->assertTrue($this->component->showAuthMethodModal);
    }

    public static function otherApprovalMethods(): array
    {
        $documents = [['type' => 'PASSPORT', 'url' => 'https://storage.test/upload']];

        return [
            'missing field' => [[], '', AuthStep::CHANGE_PHONE],
            'existing OTP' => [['authentication_method_current' => ['type' => 'OTP']], 'OTP', AuthStep::CHANGE_PHONE],
            'replacement with null' => [['authentication_method_current' => null], 'OTP', AuthStep::CHANGE_PHONE],
            'documents' => [[
                'authentication_method_current' => ['type' => 'OFFLINE'], 'documents' => $documents,
            ], 'OFFLINE', AuthStep::CHANGE_FROM_OFFLINE],
        ];
    }

    #[DataProvider('otherApprovalMethods')]
    public function test_other_requests_are_not_automatically_approved(array $urgent, string $selected, AuthStep $step): void
    {
        $this->mockBasicDictionaries();
        $this->responses->push(['data' => ['phone_number' => self::PHONE]])
            ->push(['data' => self::CREATED, 'urgent' => $urgent], 201);
        $this->component->selectedAuthMethodType = $selected;
        $this->component->form->phoneNumber = self::PHONE;
        $this->component->verifyOwnership();

        Http::assertSentCount(2);
        $this->assertSame($step, $this->component->authStep);
        $this->assertSame($urgent['documents'] ?? [], $this->component->uploadedDocuments);
    }

    public static function incompleteApprovals(): array
    {
        return [
            'rejected' => [null],
            'malformed' => [[]],
            'still pending' => [self::CREATED],
            'different request' => [[...self::APPROVED, 'id' => self::METHOD]],
            'missing method' => [self::APPROVED, []],
            'ended method' => [self::APPROVED, [['id' => self::METHOD, 'type' => 'OTP', 'ended_at' => '2020-01-01']]],
        ];
    }

    #[DataProvider('incompleteApprovals')]
    public function test_incomplete_approval_does_not_report_success_or_save_the_number(?array $approval, ?array $methods = null): void
    {
        $this->responses->push(['data' => ['phone_number' => self::PHONE]])
            ->push(['data' => self::CREATED, 'urgent' => ['authentication_method_current' => null]], 201);
        if ($approval === null) {
            $this->responses->push(['error' => ['message' => 'Approval rejected']], 409);
        } else {
            $this->responses->push(['data' => $approval], 201);
        }
        if ($methods !== null) {
            $this->responses->push(['data' => $methods]);
        }

        $this->component->createOtpAuthMethod();

        Http::assertSentCount($methods === null ? 3 : 4);
        $this->assertTrue(Session::has('error'));
        $this->assertFalse(Session::has('success'));
        $this->assertTrue($this->component->showAuthMethodModal);
        $this->assertSame(AuthStep::INITIAL, $this->component->authStep);
        $this->assertDatabaseCount('authentication_methods', 0);
    }

    public function test_sync_reports_an_error_when_the_approved_otp_method_has_no_id(): void
    {
        $this->responses->push(['data' => ['phone_number' => self::PHONE]])
            ->push(['data' => self::CREATED, 'urgent' => ['authentication_method_current' => null]], 201)
            ->push(['data' => self::APPROVED], 201)
            ->push(['data' => [['type' => 'OTP', 'phone_number' => '+38050*****00']]]);

        $this->component->createOtpAuthMethod();

        Http::assertSentCount(4);
        $this->assertSame(__('patients.errors.person_auth_methods_sync_error'), Session::get('error'));
        $this->assertFalse(Session::has('success'));
        $this->assertDatabaseCount('authentication_methods', 0);
    }

    private function queueFirstMethod(): void
    {
        $this->responses->push(['data' => self::CREATED, 'urgent' => ['authentication_method_current' => null]], 201)
            ->push(['data' => self::APPROVED], 201)
            ->push(['data' => [['id' => self::METHOD, 'type' => 'OTP', 'phone_number' => '+38050*****00']]]);
    }
}
