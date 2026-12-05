<?php

declare(strict_types=1);

namespace App\View\Components\Forms;

use App\Traits\FormTrait;
use Illuminate\View\Component;
use App\Classes\eHealth\Api\Responses\Collections\RegionDetails;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Classes\eHealth\EHealth;
use App\Dto\Address\Form\Area as AreaForm;
use App\Exceptions\EHealth\EHealthException;
use App\Exceptions\EHealth\EHealthConnectionException;
use Illuminate\Support\Collection;

abstract class Addresses extends Component
{
    use FormTrait;

    /**
     * The regions of the address registry are the same for every address on the page, so they are fetched
     * once per request instead of once per rendered address.
     *
     * @var array|null
     */
    private static ?array $fetchedRegions = null;

    public bool $readonly;

    public array $address = [];

    public ?array $regions = [];

    public array $districts = [];

    public ?array $settlements = [];

    public ?array $streets = [];

    public string $class = '';

    /**
     * Name of the host component property the address is bound to. A dotted path addresses one address of a list, for example 'addresses.1'.
     *
     * @var string
     */
    public string $property = 'address';

    /**
     * Suffix that keeps the element ids unique when a page renders more than one address.
     *
     * @var string
     */
    public string $uid = '';

    /**
     * Suffix for the search results of this address in a form with multiple addresses.
     *
     * @var string
     */
    public string $searchResultsSuffix = '';

    public bool $enableType = false;

    public bool $enableCountry = false;

    /**
     * Create a new component instance.
     */
    public function __construct(
        array $address,
        array $districts,
        array $settlements,
        array $streets,
        string $class,
        bool $readonly = false,
        string $property = 'address',
        bool $enableType = false,
        bool $enableCountry = false
    ) {
        $this->readonly = $readonly;

        $this->address = $address;

        $this->property = $property;

        // The default property keeps the ids and the search result lists the way they were before an address
        // could be bound elsewhere
        $this->uid = $property === 'address' ? '' : '-' . str_replace('.', '-', $property);

        $this->searchResultsSuffix = str_contains($property, '.') ? strstr($property, '.') : '';

        $this->regions = self::regions();

        $this->districts = $districts;

        $this->settlements = $settlements;

        $this->streets = $streets;

        $this->class = $class;

        $this->enableType = $enableType;

        $this->enableCountry = $enableCountry;

        $this->dictionaries = dictionary()->basics()->getMultipleFormatted(['SETTLEMENT_TYPE', 'STREET_TYPE'])->toArray();
    }

    /**
     * Load and map region options, returning an empty list on an eHealth error.
     *
     * @return array
     */
    protected static function regions(): array
    {
        if (self::$fetchedRegions !== null) {
            return self::$fetchedRegions;
        }

        try {
            $regions = EHealth::address()->getRegions()->validate();
        } catch (EHealthException|EHealthConnectionException|EHealthValidationException $exception) {
            $exception->handle(logMessage: 'Error when loading regions');

            return [];
        }

        $mapper = objectMapper();

        return self::$fetchedRegions = $regions->toBase()->map(
            static fn(RegionDetails $region): array => $mapper->map(
                $mapper->map($region, AreaForm::class),
                Collection::class,
            )->all(),
        )->all();
    }

    abstract public static function getAddressRules(array $address): array;

    abstract public static function getAddressMessages(): array;
}
