<?php

declare(strict_types=1);

namespace App\Services\MedicalEvents\Mappers;

use App\Contracts\FhirMapperContract;
use App\Core\Arr;
use App\Enums\DeviceDispense\Status;
use App\Services\MedicalEvents\FhirResource;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

class DeviceDispenseMapper implements FhirMapperContract
{
    public function toFhir(array $data, mixed ...$context): array
    {
        [$uuids] = $context;

        $details = collect($data['details'])
            ->map(static function (array $detail): array {
                $result = [
                    'quantity' => [
                        'value' => (int) $detail['quantity'],
                        'system' => 'device_unit',
                        'code' => $detail['quantityCode'] ?? 'piece',
                    ],
                ];

                if ($detail['deviceSelectionType'] === 'model') {
                    $result['device'] = FhirResource::make()
                        ->coding('eHealth/resources', 'device_definition')
                        ->toIdentifier($detail['deviceDefinitionId']);
                } else {
                    $result['deviceCode'] = FhirResource::make()
                        ->coding(
                            ($detail['deviceCodeSystem'] ?? '') ?: 'eHealth/assistive_devices',
                            $detail['deviceCode'],
                        )
                        ->toCodeableConcept();
                }

                return $result;
            })
            ->values()
            ->toArray();

        $result = [
            'id' => $data['uuid'] ?? Str::uuid()->toString(),
            'status' => $data['status'] ?? Status::COMPLETED->value,
            'primarySource' => (bool) ($data['primarySource'] ?? true),
            'performer' => FhirResource::make()
                ->coding('eHealth/resources', 'employee')
                ->toIdentifier($data['performerId']),
            'location' => FhirResource::make()
                ->coding('eHealth/resources', 'division')
                ->toIdentifier($data['locationId']),
            'whenHandedOver' => convertToEHealthISO8601($data['whenHandedOverDate'] . ' ' . $data['whenHandedOverTime']),
            'details' => $details,
            'encounter' => FhirResource::make()
                ->coding('eHealth/resources', 'encounter')
                ->toIdentifier($uuids['encounter']),
        ];

        if (!$result['primarySource']) {
            $result['reportOrigin'] = FhirResource::make()
                ->coding('eHealth/report_origins', $data['reportOriginCode'])
                ->toCodeableConcept();
        }

        if (!empty($data['externalProviderName']) && !empty($data['externalProviderEdrpou'])) {
            $result['externalProvider'] = [
                'providerLegalEntityName' => $data['externalProviderName'],
                'providerLegalEntityEdrpou' => $data['externalProviderEdrpou'],
            ];
        }

        if (!empty($data['basedOnId'])) {
            $result['basedOn'] = FhirResource::make()
                ->coding('eHealth/resources', 'device_request')
                ->toIdentifier($data['basedOnId']);
        }

        if (!empty($data['partOfId'])) {
            $result['partOf'] = FhirResource::make()
                ->coding('eHealth/resources', 'procedure')
                ->toIdentifier($data['partOfId']);
        }

        if (!empty($data['supportingInfo'])) {
            $result['supportingInfo'] = collect($data['supportingInfo'])
                ->map(
                    fn(array $info) => FhirResource::make()
                        ->coding(
                            'eHealth/resources',
                            $info['type'] === 'episode' ? 'episode_of_care' : $info['type'],
                        )
                        ->toIdentifier($info['uuid']),
                )
                ->values()
                ->toArray();
        }

        if (!empty($data['note'])) {
            $result['note'] = $data['note'];
        }

        return $result;
    }

    public function fromFhir(array $data, mixed ...$context): array
    {
        $detailsMap = $context[0] ?? [];
        $whenHandedOver = data_get($data, 'whenHandedOver');
        $externalProvider = Arr::toCamelCase($data['externalProvider'] ?? []);

        $supportingInfo = collect(data_get($data, 'supportingInfo', []))
            ->map(function (array $item) use ($detailsMap): array {
                $uuid = data_get($item, 'identifier.value');
                $type = data_get($item, 'identifier.type.coding.0.code');
                $details = $detailsMap[$uuid] ?? [];

                return [
                    'uuid' => $uuid,
                    'type' => $type,
                    'ehealthInsertedAt' => convertToAppDateFormat($details['ehealthInsertedAt'] ?? null),
                    'code' => $details['codeCode'] ?? null,
                ];
            })
            ->values()
            ->toArray();

        return [
            'uuid' => data_get($data, 'uuid'),
            'primarySource' => data_get($data, 'primarySource') ?? true,
            'reportOriginCode' => data_get($data, 'reportOrigin.coding.0.code', ''),
            'externalProviderName' => $externalProvider['providerLegalEntityName'] ?? '',
            'externalProviderEdrpou' => $externalProvider['providerLegalEntityEdrpou'] ?? '',
            'basedOnId' => data_get($data, 'basedOn.identifier.value', ''),
            'partOfId' => data_get($data, 'partOf.identifier.value', ''),
            'performerId' => data_get($data, 'performer.identifier.value', ''),
            'locationId' => data_get($data, 'location.identifier.value', ''),
            'whenHandedOverDate' => convertToAppDateFormat($whenHandedOver),
            'whenHandedOverTime' => $whenHandedOver ? CarbonImmutable::parse($whenHandedOver)->format('H:i') : '',
            'details' => collect(data_get($data, 'details', []))
                ->map(static fn(array $detail): array => [
                    'quantity' => (int) data_get($detail, 'quantity.value', 1),
                    'quantityCode' => data_get($detail, 'quantity.code', 'piece'),
                    'deviceSelectionType' => data_get($detail, 'device.identifier.value') ? 'model' : 'type',
                    'deviceCode' => data_get($detail, 'deviceCode.coding.0.code', ''),
                    'deviceCodeSystem' => data_get($detail, 'deviceCode.coding.0.system', ''),
                    'deviceDefinitionId' => data_get($detail, 'device.identifier.value', ''),
                ])
                ->values()
                ->toArray(),
            'note' => data_get($data, 'note', ''),
            'supportingInfo' => $supportingInfo,
            'status' => data_get($data, 'status', Status::COMPLETED->value),
            'originEpisodeId' => data_get($data, 'originEpisodeId', ''),
            'contextEpisodeId' => data_get($data, 'contextEpisodeId', ''),
            'legalEntityName' => data_get($data, 'performerLegalEntity.displayValue', ''),
            'performerName' => data_get($data, 'performer.displayValue', ''),
            'createdDate' => convertToAppDateFormat(data_get($data, 'ehealthInsertedAt')),
        ];
    }
}
