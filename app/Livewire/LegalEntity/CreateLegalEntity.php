<?php

declare(strict_types=1);

namespace App\Livewire\LegalEntity;

use App\Models\License;
use Illuminate\Support\Arr;
use App\Models\Relations\Phone;
use App\Models\LegalEntityType;
use App\Models\Relations\Address;
use Illuminate\Support\Facades\Cache;
use App\Repositories\PhoneRepository;
use App\Repositories\AddressRepository;
use App\Enums\License\Type as LicenseType;
use Illuminate\Validation\ValidationException;
use App\Models\LegalEntity as LegalEntityModel;
use Exception;

class CreateLegalEntity extends LegalEntity
{
    protected const int MAX_STEP = 7;

    protected const int DRAFT_CACHE_DAYS = 90;

    protected bool $isNew = false;

    /**
     * @var array The current step of the process
     */
    protected array $steps = [
        'index' => 1,
        'accreditationShow' => false,
        'archivationShow' => false
    ];

    public string $validationErrorStep = '';

    /**
     * @return void set cache keys
     */
    public function boot(
        AddressRepository $addressRepository,
        PhoneRepository $phoneRepository
    ): void {
        parent::boot($addressRepository, $phoneRepository);

        $this->legalEntity = $this->getLegalEntity() ?? new LegalEntityModel();

        $this->getCurrentStepFromCache();
    }

    /**
     * For newly created LegalEntity some fields of the owner array must be setted
     * even if it wil be used in further steps.
     *
     * @param array $initials // Array should contains key(s) and its initial value(s)
     *
     * @return array
     */
    protected function setInitialOwnerValues(array $initials): array
    {
        foreach ($initials as $key => $value) {
            $this->legalEntityForm->owner[$key] ??= $value;
        }

        return $this->legalEntityForm->owner;
    }

    public function mount(?string $legalEntityId = null): void
    {
        // Use the default legal entity type when there is no saved registration draft.
        $this->isNew = ! parent::setLegalEntity();

        parent::mount();

        $this->getOwnerFields();

        $this->setOwnerFromCache();

        $this->restoreStepOptions();

        if (! $this->isNew) {
            $this->setLicenseTypeFromLegalEntity();
        }
    }

    /**
     * Try to get the LegalEntity assigned for the user
     *
     * @return LegalEntityModel|null
     */
    protected function getLegalEntity(): ?LegalEntityModel
    {
        return $this->getLegalEntityFromCache();
    }

    /**
     * Set the owner information from the cache if available.
     *
     * @return void
     */
    protected function setOwnerFromCache(): void
    {
        // Check if the owner information is available in the cache and the user is not a legal entity
        $this->legalEntityForm->owner = Cache::get($this->ownerCacheKey) ?? $this->setInitialOwnerValues([
            'taxId' => '',
            'phones' => [],
            'documents' => [],
            'noTaxId' => false
        ]); // Set the base owner data if no data in cache
    }

    /**
     * Set the currentStep information from the cache if available.
     *
     * @return void
     */
    protected function getCurrentStepFromCache(): void
    {
        // Check if the information about step state is available in the cache
        if (Cache::has($this->stepCacheKey)) {
            $this->steps = Cache::get($this->stepCacheKey); // Get the current steps information from cache
        }
    }

    /**
     * Restore accreditation and archive toggles from the saved step state and
     * set the other toggles from the saved beneficiary and receiver funds code.
     *
     * @return void
     */
    protected function restoreStepOptions(): void
    {
        $this->legalEntityForm->accreditationShow = $this->steps['accreditationShow'];
        $this->legalEntityForm->archivationShow = $this->steps['archivationShow'];

        $this->legalEntityForm->onBeneficiaryUpdated($this->legalEntityForm->beneficiary ?? '');
        $this->legalEntityForm->onReceiverFundsCodeUpdated($this->legalEntityForm->receiverFundsCode ?? '');
    }

    /**
     * Save the current step information to the cache.
     */
    protected function putCurrentStepToCache(): void
    {
        // Check if the information about step state is available in the cache or step data has been changed
        Cache::put($this->stepCacheKey, $this->steps, now()->addDays(self::DRAFT_CACHE_DAYS));
    }

    /**
     * Only the "Next" button will save the entered data, so everything changed in the fields
     * after the last "Next" click is dropped and the form is restored from the cache.
     *
     * @return bool Whether the saved draft was restored
     */
    protected function discardUnsavedChanges(): bool
    {
        $draft = $this->getLegalEntityFromCache();

        if ($draft === null) {
            return false;
        }

        $this->legalEntityForm->reset([
            'type',
            'edrpou',
            'owner',
            'phones',
            'website',
            'email',
            'accreditation',
            'license',
            'archive',
            'beneficiary',
            'receiverFundsCode',
            'residenceAddress'
        ]);

        $this->legalEntity = $draft;
        $this->fillLegalEntityForm();

        $this->address = [
            'country' => Address::DEFAULT_COUNTRY,
            'type' => Address::DEFAULT_TYPE
        ];

        $this->mergeAddress($this->convertArrayKeysToCamelCase($this->legalEntity->toArray())['address'] ?? []);

        $this->setOwnerFromCache();

        $this->getCurrentStepFromCache();

        $this->restoreStepOptions();

        if (! empty($this->legalEntityForm->license)) {
            $this->setLicenseTypeFromLegalEntity();
        }

        return true;
    }

    /**
     * Increases the current step of the process.
     * Resets the error bag, validates the data, increments the current step, puts the legal entity in cache,
     * and ensures the current step does not exceed the total steps.
     * This will automatically switches to the step's form on the web page.
     *
     * @param  int  $activeStep  The current active step of the process
     * @return bool Whether the step was successfully advanced
     * @throws ValidationException
     */
    public function nextStep(int $activeStep): bool
    {
        if ($activeStep < 1 || $activeStep > self::MAX_STEP) {
            return false;
        }

        $this->resetErrorBag();

        $this->validateData($activeStep);

        $this->saveStep($activeStep);

        // Shift to the next step only when the user completes the next unfinished step.
        if ($activeStep === $this->steps['index']) {
            $this->steps['index']++;
        }

        $this->putCurrentStepToCache();

        return true;
    }

    /**
     * Validate the specified step, or the next unfinished step if none is specified.
     *
     * @param  int|null  $activeStep  The step to validate, or null to validate the next unfinished step.
     * @return void
     * @throws ValidationException If the step data is invalid.
     */
    protected function validateData(?int $activeStep = null): void
    {
        $stepNumber = $activeStep ?? $this->steps['index'];

        match ($stepNumber) {
            1 => $this->stepEdrpou(),
            2 => $this->stepOwner(),
            3 => $this->stepContact(),
            4 => $this->stepAddress(),
            5 => $this->stepAccreditation(),
            6 => $this->stepLicense(),
            7 => $this->stepAdditionalInformation(),
            8 => $this->stepSignificancy(),
            default => null,
        };
    }

    // TODO: implement in the future release when EDRPOU will validate from outside
    protected function saveLegalEntityFromExistingData($data): void
    {
        $normalizedData = [];

        if (! empty($data)) {
            foreach ($data as $key => $value) {
                switch ($key) {
                    case 'id':
                        $normalizedData['uuid'] = $value;
                        break;
                    case 'residence_address':
                        $normalizedData['residence_address'] = $value;
                        break;
                    case 'edr':
                        foreach ($data['edr'] as $edrKey => $edrValue) {
                            $normalizedData[$edrKey] = $edrValue;
                        }
                        break;
                    default:
                        $normalizedData[$key] = $value;
                        break;
                }
            }

            $this->legalEntity->fill($normalizedData);

            $this->legalEntityForm->fill($normalizedData);

            if (! Cache::has($this->entityCacheKey) || $this->checkChanges()) {
                Cache::put($this->entityCacheKey, $this->legalEntity, now()->addDays(self::DRAFT_CACHE_DAYS));
            }
        }
    }

    /**
     * Update only the confirmed step in the cached registration draft.
     *
     * @param  int  $step  The step number to save
     * @return void
     */
    protected function saveStep(int $step): void
    {
        $form = $this->legalEntityForm;

        $draft = $this->legalEntity; // draft here saved LegalEntity data in cache for the current user

        // Calculate the expiration time for the cache entry
        $expiresAt = now()->addDays(self::DRAFT_CACHE_DAYS);

        switch ($step) {
            case 1:
                $draft->edrpou = $form->edrpou;

                $draft->type()->associate(LegalEntityType::firstWhere('name', $form->type));

                $this->setLicenseTypeFromLegalEntity();

                break;
            case 2:
                // Saving the owner doing in a separate cache so skip rewriting the legal entity draft.
                Cache::put($this->ownerCacheKey, $form->owner, $expiresAt);

                return;
            case 3:
                $draft->fill([
                    'email' => $form->email,
                    'website' => $form->website
                ]);

                // Associate the legal entity with the phones
                $phones = collect($form->phones)->map(
                    fn (array $phone) => new Phone($this->convertArrayKeysToSnakeCase($phone))
                );

                $draft->setRelation('phones', $phones);

                break;
            case 4:
                // Create the new Address (rely on $this->address)
                $address = new Address($this->address);

                // Associate the legal entity with the address
                $draft->setRelation('address', $address);

                break;
            case 5:
                $draft->accreditation = $this->convertArrayKeysToSnakeCase($form->accreditation ?? []);

                $this->steps['accreditationShow'] = $form->accreditationShow;

                break;
            case 6:
                // Create the new License model based on the form data
                $license = new License($this->convertArrayKeysToSnakeCase($form->license));

                // Attach the newly created License model to the current LegalEntity model
                $draft->setRelation('licenses', $license);

                break;
            case 7:
                $draft->fill([
                    'archive' => $this->convertArrayKeysToSnakeCase($form->archive ?? []),
                    'beneficiary' => $form->beneficiary,
                    'receiver_funds_code' => $form->receiverFundsCode,
                ]);

                $this->steps['archivationShow'] = $form->archivationShow;

                break;
        }

        // Put the legal entity in the cache with a 90-day expiration
        Cache::put($this->entityCacheKey, $draft, $expiresAt);
    }

    /**
     * Check if there are changes in the Legal Entity attributes by comparing with cached data.
     *
     * @return bool Returns true if Legal Entity attributes have changed, false otherwise.
     */
    protected function checkChanges(): bool
    {
        // Check if entity cache exists
        if (Cache::has($this->entityCacheKey)) {
            $cachedLegalEntity = Cache::get($this->entityCacheKey);

            $legalEntity = $this->flattenArray($this->getAllAttributes($this->legalEntity));

            $cachedLegalEntity = $this->flattenArray($this->getAllAttributes(Cache::get($this->entityCacheKey)));

            // If the Legal Entity has not changed, return false
            if (! empty(array_diff_assoc($legalEntity, $cachedLegalEntity)) ||
                ! empty(array_diff_assoc($cachedLegalEntity, $legalEntity))
            ) {
                return true; // Legal Entity has changed
            }

            return false; // Legal Entity has not changed
        }

        return true; // Legal Entity has changed
    }

    protected function setLicenseTypeFromLegalEntity(): void
    {
        // Set the license type based on the saved legal entity type for the license step
        $type = $this->legalEntity->type?->name ?? $this->legalEntityForm->type;

        $this->legalEntityForm->license['type'] = $this->getLicenseTypesByLegalEntityType($type) ?: LicenseType::MSP->value;
    }

    /**
     * Clear the tax ID when the owner has none and remove empty document and phone rows after the first row.
     *
     * @return void
     */
    protected function normalizeOwnerFields(): void
    {
        // If no_tax_id=true set related fields to empty
        if (Arr::boolean($this->legalEntityForm->owner, 'noTaxId')) {
            Arr::set($this->legalEntityForm->owner, 'taxId', '');
        }

        // Remove empty documents and phones records from the owner array
        foreach (['documents', 'phones'] as $field) {
            if (! empty($this->legalEntityForm->owner[$field])) {
                $this->legalEntityForm->owner[$field] = array_values(
                    array_filter(
                        $this->legalEntityForm->owner[$field],
                        fn ($item, $index) => $index === 0 || ! empty(array_filter($item)),
                        ARRAY_FILTER_USE_BOTH
                    )
                );
            }
        }
    }

    /* - STEPS - */

    // Step #1 set EDRPOU number
    protected function stepEdrpou(): void
    {
        $this->legalEntityForm->rulesForEdrpou();

        //TODO: Метод для перевірки ЕДРПОУ getLegalEntity
        $getLegalEntity = [];

        if (! empty($getLegalEntity)) {
            $this->saveLegalEntityFromExistingData($getLegalEntity);
        }
    }

    // Step #2 Create Owner
    protected function stepOwner(): void
    {
        $this->normalizeOwnerFields();

        $this->legalEntityForm->rulesForOwner();
    }

    // Step #3 Create/Update Contact [Phones, Email, Website]
    protected function stepContact(): void
    {
        $this->legalEntityForm->rulesForContact();
    }

    // Step #4 Create/Update Address
    protected function stepAddress(): void
    {
        $this->legalEntityForm->rulesForAddresses();
    }

    // Step #5 Create/Update Accreditation
    protected function stepAccreditation(): void
    {
        if ($this->legalEntityForm->accreditationShow) {
            $this->legalEntityForm->rulesForAccreditation();
        }
    }

    // Step #6 Create/Update License
    protected function stepLicense(): void
    {
        $this->setLicenseTypeFromLegalEntity();

        $this->legalEntityForm->rulesForLicense();
    }

    // Step #7 Create/Update Additional Information
    protected function stepAdditionalInformation(): void
    {
        if ($this->legalEntityForm->archivationShow) {
            $this->legalEntityForm->rulesForAdditionalInformation();
        }
    }

    // Step #8 KEP Significancy (called on creating new Legal Entity only)
    protected function stepSignificancy(): void
    {
        $this->legalEntityForm->rulesForSignificancy();
    }

    /**
     * Summary of validationRequest
     *
     * @return bool
     */
    protected function validationRequest(): bool
    {
        $step = '';
        $field = '';

        $stepNames = [
            'edrpou' => __('forms.edrpou'),
            'owner' => __('forms.owner'),
            'contact' => __('forms.contacts'),
            'address' => __('forms.address'),
            'accreditation' => __('forms.accreditation'),
            'license' => __('forms.licenses'),
            'archivation' => __('forms.information'),
            'information' => __('forms.information'),
            'significancy' => __('forms.complete'),
        ];

        try {
            $this->legalEntityForm->allFieldsValidate();
        } catch (ValidationException $err) {
            $this->setErrorBag($err->errors());

            $key = array_key_first($err->errors());
            $error = $err->errors()[$key][0];

            if (str_contains($key, 'legalEntityForm.')) {
                $stepGroup = explode('.', str_replace('legalEntityForm.', '', $key));
                $_step = $stepGroup[0];
                $field = $stepGroup[count($stepGroup) - 1];

                $step = match ($_step) {
                    'owner', 'accreditation', 'license' => $_step,
                    'significancy' => 'significancy',
                    'edrpou', 'type' => 'edrpou',
                    'email' => 'contact',
                    'website' => 'contact',
                    'phones' => 'contact',
                    'archive' => 'archivation',
                    'receiverFundsCode' => 'information',
                    'beneficiary' => 'information',
                    default => 'undefined'
                };
            } elseif (str_contains($key, 'address.')) {
                $step = 'address';
            }

            if (! $step) {
                $step = 'undefined';
            }

            $this->validationErrorStep = $stepNames[$step];

            $this->dispatchErrorMessage("[$step : $field] $error");

            return false;
        }

        return true;
    }

    /**
     * Restore and validate the saved draft, then sign and submit it for registration.
     *
     * @param  string  $keyContainer  The signing key container.
     * @param  string  $password  The password for the signing key.
     * @return void
     * @throws ValidationException If the signing fields or public offer consent are invalid.
     */
    public function createLegalEntity(string $keyContainer = '', string $password = '')
    {
        if (! $this->discardUnsavedChanges()) {
            $this->dispatchErrorMessage(__('legal-entity.errors.draft_missing'));

            return;
        }

        $this->legalEntityForm->useSigningSecrets($keyContainer, $password);
        $this->stepSignificancy();

        // Validate All the data from the form
        if ($this->validationRequest()) {
            try {
                $this->legalEntityCreate();
            } catch (Exception $err) {
                return;
            }
        }
    }

    public function render()
    {
        return view('livewire.legal-entity.create-legal-entity', [
            'activeStep' => $this->steps['index'],
            'currentStep' => $this->steps['index'],
            'isEdit' => false,
            'isNew' => $this->isNew
        ]);
    }
}
