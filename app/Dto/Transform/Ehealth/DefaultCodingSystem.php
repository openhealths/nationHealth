<?php

declare(strict_types=1);

namespace App\Dto\Transform\Ehealth;

use App\Classes\eHealth\Api\Responses\Collections\EhealthCodeableConcept;
use App\Classes\eHealth\Api\Responses\Collections\EhealthCoding;
use Symfony\Component\ObjectMapper\TransformCallableInterface;

/** Fill missing systems on a copy so the original eHealth document stays intact. */
class DefaultCodingSystem implements TransformCallableInterface
{
    public function __construct(protected readonly string $system) {}

    /** @param EhealthCodeableConcept|null $value */
    public function __invoke(mixed $value, object $source, ?object $target): ?EhealthCodeableConcept
    {
        if (!$value?->hasAny(['coding', 'text'])) {
            return null;
        }

        $result = clone $value;
        $result->put('coding', array_map(function (EhealthCoding $coding): EhealthCoding {
            if ($coding->get('system') !== null) {
                return $coding;
            }

            return (clone $coding)->put('system', $this->system);
        }, $value->get('coding', [])));

        return $result;
    }
}
