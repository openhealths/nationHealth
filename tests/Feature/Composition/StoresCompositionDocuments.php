<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use App\Classes\eHealth\Api\Responses\Collections\CompositionDetails;
use App\Classes\eHealth\Api\Responses\Collections\CompositionIntegrationGetMany;
use App\Dto\Composition\Integration\Model as IntegrationData;
use App\Dto\Composition\Model as CompositionData;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Repositories\MedicalEvents\Repository;

trait StoresCompositionDocuments
{
    private function storeDocument(array $document, Person|Preperson $patient, ?string $episode = null): Composition
    {
        $data = objectMapper()->map(new CompositionDetails($document), new CompositionData($patient, $episode));

        return Repository::composition()->syncOne($patient, $data);
    }

    private function storeIntegrations(Composition $record, array $items): void
    {
        Repository::composition()->syncIntegrations($record, IntegrationData::mapMany(new CompositionIntegrationGetMany($items)));
    }
}
