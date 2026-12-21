<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Classes\eHealth\Api\Responses\Collections\CompositionEventDetails;
use App\Classes\eHealth\Api\Responses\Collections\CompositionIntegrationDetails;
use App\Classes\eHealth\Api\Responses\Collections\CompositionIntegrationGetMany;
use App\Classes\eHealth\Api\Responses\Collections\EhealthIdentifier;
use App\Classes\eHealth\EHealth;
use App\Dto\Composition\Integration\Model as IntegrationData;
use App\Dto\Composition\Model as CompositionData;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class CompositionResponseValidationTest extends TestCase
{
    use CompositionTestFixtures;

    private const string UUID = '89678f60-4cdc-4fe3-ae83-e8b3ebd35c59';

    public function test_details_preserve_the_exact_document_for_signing(): void
    {
        $payload = $this->document();
        $payload['event'][0]['code'] = ['coding' => [['code' => 'COMPOSITION_VALIDITY_PERIOD']]];
        $payload['section']['focus']['type'] = ['coding' => [['code' => 'person']], 'text' => 'Patient'];
        $this->fakeEHealth(['*' => Http::response(['data' => $payload])]);

        $details = EHealth::composition()->getById(self::UUID, self::UUID, self::UUID, self::UUID)->validate();
        $this->assertInstanceOf(CompositionEventDetails::class, $details['event'][0]);
        $this->assertInstanceOf(EhealthIdentifier::class, $details['subject']);
        $this->assertInstanceOf(EhealthIdentifier::class, $details['section']['focus']);
        $this->assertInstanceOf(EhealthIdentifier::class, $details['relatesTo']->sole()['targetIdentifier']);
        $data = objectMapper()->map($details, CompositionData::class);
        $this->assertSame('eHealth/resources', $data->sectionFocus->type->coding[0]->system);
        $this->assertSame('Patient', $data->sectionFocus->type->text);
        $this->assertSame(['code' => 'person'], $details['section']['focus']['type']['coding'][0]->all());
        $this->assertSame('COMPOSITION_EVENTS', $data->event[0]->code->coding[0]->system);
        $this->assertSame($payload['event'][0]['code']['coding'][0], $details['event'][0]['code']['coding'][0]->all());
        $this->assertSame($payload, $details->document);
    }

    public function test_search_preserves_details_and_date_when_provided(): void
    {
        $payload = $this->document();
        $this->fakeEHealth(['*' => Http::response(['data' => [$payload]])]);
        $validated = EHealth::composition()->getBySearchParams()->validate()[0]->document;

        foreach (['date', 'author', 'custodian', 'section', 'extension', 'relatesTo'] as $field) {
            $this->assertSame($payload[$field], $validated[$field]);
        }
    }

    public function test_all_relationship_targets_are_checked_without_changing_the_signing_document(): void
    {
        $payload = $this->document();
        $payload['relatesTo'] = [$payload['relatesTo'], ['code' => 'transforms', 'targetIdentifier' => ['value' => self::UUID]]];
        $invalid = $payload;
        unset($invalid['relatesTo'][1]['targetIdentifier']);
        $this->fakeEHealth(['*' => Http::sequence()->push($payload)->push([$invalid])]);

        $details = EHealth::composition()->getById(self::UUID, self::UUID, self::UUID, self::UUID)->validate();
        $this->assertSame($payload, $details->document);
        $mapped = objectMapper()->map($details, CompositionData::class);
        $this->assertSame(['replaces', 'transforms'], array_column($mapped->relatesTo, 'code'));
        $this->assertSame(self::UUID, $mapped->relatesTo[1]->targetIdentifier->value);
        $this->assertSame('composition', $mapped->relatesTo[1]->targetIdentifier->type->coding[0]->code);
        $this->assertSame($payload, $details->document);
        $this->expectException(ValidationException::class);
        EHealth::composition()->getBySearchParams()->validate();
    }

    public function test_details_accept_the_unwrapped_document_returned_by_ehealth(): void
    {
        $payload = $this->document();
        $this->fakeEHealth(['*' => Http::response($payload)]);

        $this->assertSame($payload, EHealth::composition()->getById(self::UUID, self::UUID, self::UUID, self::UUID)->validate()->document);
    }

    public function test_an_unwrapped_document_without_its_identifier_is_rejected(): void
    {
        $document = $this->document();
        unset($document['identifier']);
        $this->fakeEHealth(['*' => Http::response($document)]);
        $this->expectException(ValidationException::class);

        EHealth::composition()->getById(self::UUID, self::UUID, self::UUID, self::UUID)->validate();
    }

    public function test_an_invalid_data_wrapper_does_not_fall_back_to_the_outer_document(): void
    {
        $this->fakeEHealth(['*' => Http::response(array_merge($this->document(), ['data' => null]))]);
        $this->expectException(ValidationException::class);

        EHealth::composition()->getById(self::UUID, self::UUID, self::UUID, self::UUID)->validate();
    }

    public function test_integration_lists_keep_the_source_values_and_map_record_numbers_as_text(): void
    {
        $erln = ['component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD'];
        $items = [
            $erln + ['details' => ['SL_NUM' => '00123']],
            $erln + ['details' => ['SL_NUM' => 0]],
            ['component' => 'DRACS', 'type' => 'CHECK_DRACS'],
        ];
        $this->fakeEHealth(['*' => Http::sequence()->push(['data' => $items])->push([])]);
        $api = EHealth::composition();
        $results = $api->getIntegrationData(self::UUID, self::UUID, self::UUID, self::UUID)->validate();

        $this->assertInstanceOf(CompositionIntegrationGetMany::class, $results);
        $this->assertContainsOnlyInstancesOf(CompositionIntegrationDetails::class, $results);
        $this->assertSame(['00123', '0', null], array_column(IntegrationData::mapMany($results), 'recordNumber'));
        $this->assertSame($items, $results->toBase()->toArray());
        $empty = $api->getIntegrationData(self::UUID, self::UUID, self::UUID, self::UUID)->validate();
        $this->assertSame([], IntegrationData::mapMany($empty));
    }

    public function test_malformed_integration_details_are_rejected_before_mapping(): void
    {
        $this->fakeEHealth(['*' => Http::response(['data' => [[
            'component' => 'ERLN', 'type' => 'CREATE_ERLN_RECORD', 'details' => ['SL_NUM' => ['invalid']],
        ]]])]);
        $this->expectException(ValidationException::class);

        EHealth::composition()->getIntegrationData(self::UUID, self::UUID, self::UUID, self::UUID)->validate();
    }

    public function test_a_write_response_without_a_job_identifier_is_rejected(): void
    {
        $this->fakeEHealth(['*' => Http::response(['data' => ['status' => 'PENDING']])]);
        $this->expectException(ValidationException::class);

        EHealth::composition()->create([])->validate();
    }

    public function test_invalid_nested_reference_is_rejected_before_signing(): void
    {
        $payload = $this->document();
        $payload['section']['focus']['value'] = 'not-a-uuid';
        $this->fakeEHealth(['*' => Http::response(['data' => $payload])]);
        $this->expectException(ValidationException::class);

        EHealth::composition()->getById(self::UUID, self::UUID, self::UUID, self::UUID)->validate();
    }

    public function test_local_draft_status_is_not_a_valid_remote_document_status(): void
    {
        $payload = array_replace($this->document(), ['status' => 'DRAFT']);
        $this->fakeEHealth(['*' => Http::response(['data' => $payload])]);
        $this->expectException(ValidationException::class);

        EHealth::composition()->getById(self::UUID, self::UUID, self::UUID, self::UUID)->validate();
    }

    public function test_job_errors_in_links_and_response_data_are_normalized(): void
    {
        $this->fakeEHealth(['*' => Http::response(['data' => [
            'status' => 'FAILED',
            'response_data' => ['error' => ['code' => 1172, 'message' => 'Invalid date']],
            'links' => [['error' => ['message' => 'Another failure']]],
        ]])]);

        $job = EHealth::composition()->getAsyncJobStatus('job')->validate();

        $this->assertSame([__('errors.ehealth.rules.1172'), 'Another failure'], $job['errors']);
    }

    private function document(): array
    {
        $uuid = self::UUID;

        return [
            'identifier' => ['value' => $uuid],
            'subject' => ['value' => $uuid], 'encounter' => ['value' => $uuid],
            'status' => 'PRELIMINARY',
            'date' => '2026-09-01T10:00:00Z',
            'type' => ['coding' => [['system' => 'COMPOSITION_TYPES', 'code' => 'TEMP_DISABILITY']]],
            'category' => ['coding' => [['system' => 'COMPOSITION_CATEGORIES', 'code' => 'SICKNESS']]],
            'author' => ['value' => $uuid],
            'custodian' => ['value' => $uuid],
            'section' => ['focus' => ['value' => $uuid]],
            'extension' => [['valueCode' => 'IS_ACCIDENT', 'valueBoolean' => true]],
            'relatesTo' => ['code' => 'replaces', 'targetIdentifier' => ['value' => $uuid]],
            'event' => [['period' => ['start' => '2026-09-01T00:00:01Z', 'end' => '2026-09-05T20:59:59Z']]],
        ];
    }
}
