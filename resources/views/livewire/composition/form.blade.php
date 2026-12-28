@use('App\Enums\Composition\CompositionType')
@php
    $record = $readonly && $compositionUuid ? $this->submittedRecord : null;
    $type = $newborn ? CompositionType::NEWBORN : CompositionType::TEMP_DISABILITY;
    $family = $prepersonId ? 'prepersons' : 'persons';
    $card = [legalEntity(), $prepersonId ?? $personId];
    $historyUrl = route("$family.compositions", [...$card, 'type' => $type->value]);
    $needsPatient = !$readonly && $newborn && ($this->needsMother || $this->needsNewborn);
    $title = $readonly ? $type->label() : ($editing ? __('compositions.actions.edit_draft') . ': ' . __($labels . '.title') : __($labels . '.new'));
@endphp
<x-layouts.patient
    :showLegacyMessages="false"
    :personId="$personId"
    :prepersonId="$prepersonId"
    :patientFullName="$patientFullName"
    :hideNavigation="true"
    :title="$title . ' - ' . $patientFullName"
>
    <x-slot name="headerActions">
        @if ($readonly)
            @can('viewAny', \App\Models\MedicalEvents\Sql\Composition::class)
                <a class="button-minor" href="{{ $historyUrl }}">{{ __('compositions.search_title') }}</a>
            @endcan
        @elseif (!$selectedEncounter)
            <x-composition.history :url="$historyUrl" :label="__($labels . '.previous')" />
        @endif
    </x-slot>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <div class="breadcrumb-form shift-content p-4">
        <div class="flex w-full max-w-screen-xl flex-col pb-16">
            @if ($needsPatient)
                <x-forms.section outlined :title="__('compositions.wizard.basic')">
                    @include('livewire.composition.parts.birth-patients')
                </x-forms.section>
            @else
                @include('livewire.composition.parts.encounter')
            @endif

            @if ($selectedEncounter)
                @if (!$readonly && $newborn && $this->hasExistingActiveBirthConclusion)
                    <p class="status-alert-yellow mb-10">{{ __($labels . '.existing_warning') }}</p>
                @elseif (!$readonly && !$newborn && $form->relatesToTargetUuid)
                    <p class="status-alert-yellow mb-10">
                        {{ __($labels . ($form->relatesToCode === 'appends' ? '.continuation_notice' : '.related_notice')) }}
                    </p>
                @endif

                <x-forms.section
                    outlined
                    id="composition-details"
                    :title="__('compositions.wizard.basic')"
                    wire:key="details-{{ (int) $readonly }}"
                >
                    <x-forms.readonly-field
                        :label="__('compositions.wizard.doctor')"
                        :value="$selectedEncounter['authorName'] ?? $selectedEncounter['authorUuid'] ?? null"
                        :title="__('compositions.fields.encounter_author') . ': ' . ($this->dictionaries['POSITION'][$selectedEncounter['authorPosition'] ?? ''] ?? $selectedEncounter['authorPosition'] ?? '')"
                    />
                    @include($newborn ? 'livewire.composition.parts.newborn-details' : 'livewire.composition.parts.disability-details')
                </x-forms.section>
                @unless ($newborn)
                    @include('livewire.composition.parts.disability-additional')
                @endunless
                @include('livewire.composition.parts.auth-method')
            @elseif (!$needsPatient && $newborn)
                <x-forms.section outlined :title="__('compositions.wizard.basic')">
                    @include('livewire.composition.parts.birth-patients')
                </x-forms.section>
            @endif

            @if ($readonly)
                <div class="flex flex-col gap-10 sm:gap-14">
                    @include('livewire.composition.parts.review')
                </div>
            @else
                @if ($selectedEncounter || $editing)
                    @include('livewire.composition.parts.actions')
                @endif
                @if ($newborn || $form->requiresCaregiver())
                    @include('livewire.composition.parts.counterpart-search')
                @endif
            @endif
        </div>
    </div>
    @if ($readonly)
        @if ($signing)
            <x-signature-modal method="sign" />
        @endif
        @include('livewire.composition.parts.print')
    @endif
</x-layouts.patient>
