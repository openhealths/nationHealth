<?php

declare(strict_types=1);

namespace App\Dto\Episode;

use App\Dto\Reference\Model as ReferenceModel;
use App\Livewire\Episode\Forms\EpisodeForm;
use Symfony\Component\ObjectMapper\Attribute\Map;

/**
 * Episode form mapped to the database attributes eHealth allows to change on an existing episode.
 * Properties without #[Map] are taken from the form property with the same name.
 */
#[Map(source: EpisodeForm::class)]
class ModelUpdate
{
    public string $name;

    #[Map(source: 'careManagerId', transform: [ReferenceModel::class, 'employee'])]
    public ReferenceModel $careManager;
}
