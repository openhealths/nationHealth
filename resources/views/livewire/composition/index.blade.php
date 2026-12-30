@use('App\Models\MedicalEvents\Sql\Composition')
@use('App\Models\MedicalEvents\Sql\Encounter')
@use('App\Enums\Composition\CompositionType')
@use('App\Enums\Composition\CompositionStatus')
@use('App\Enums\Composition\CompositionJobStatus')
@use('App\Enums\Composition\CompositionAction')
<x-layouts.patient
    :showLegacyMessages="false"
    :personId="$personId"
    :prepersonId="$prepersonId"
    :patientFullName="$patientFullName"
>
    <x-slot name="headerActions">
        @if ($personId)
            @can('create', \App\Models\MedicalEvents\Sql\Approval::class)
                <livewire:person.records.patient-approval
                    :person-id="$personId"
                    :key="'composition-approval-' . $personId"
                />
            @endcan
        @endif
        @if ($this->canCreateMedicalEvent(Encounter::class))
            <x-buttons.create :href="route(($prepersonId ? 'prepersons' : 'persons') . '.encounters.create', [legalEntity(), $prepersonId ?? $personId])">
                {{ __('encounters.start') }}
            </x-buttons.create>
        @endif
        @can('viewAny', Composition::class)
            <x-buttons.sync wire:click="sync" wire:loading.attr="disabled" wire:target="sync,search" />
        @endcan
    </x-slot>
    <livewire:components.x-message :consume-messages="true" :key="(string) str()->uuid()" />
    <div class="breadcrumb-form shift-content p-4">
        <form
            wire:submit="search"
            class="mt-6 w-full"
            x-data="{ showAdditionalParams: @js(filled($filterEncounterId)) }"
        >
            <h2 class="mb-4 flex items-center gap-1 font-semibold text-gray-900 dark:text-gray-100">
                @icon('search-outline', 'w-4.5 h-4.5')
                {{ __('compositions.search_title') }}
            </h2>
            <div class="form-row-3 mb-6">
                <x-forms.listbox
                    id="filterType"
                    bind="filterType"
                    :options="CompositionType::options()"
                    :label="__('compositions.filter.type')"
                    :is-clearable="true"
                />
                <x-forms.listbox
                    id="filterStatus"
                    bind="filterStatus"
                    :options="CompositionStatus::options()"
                    :label="__('compositions.filter.status')"
                    :is-clearable="true"
                />
            </div>
            <div class="mb-9 flex flex-wrap items-center justify-between gap-4">
                <div class="flex flex-wrap gap-2">
                    <x-buttons.search wire:loading.attr="disabled" />
                    <button
                        type="button"
                        wire:click="resetFilters"
                        @click="showAdditionalParams = false"
                        class="button-primary-outline-red"
                    >
                        {{ __('forms.reset_all_filters') }}
                    </button>
                    <x-buttons.additional-filters
                        @click="showAdditionalParams = ! showAdditionalParams"
                        ::aria-expanded="showAdditionalParams"
                        aria-controls="composition-search-filters"
                    />
                </div>
                @if ($this->canCreateMedicalEvents)
                    <div class="flex flex-wrap items-center gap-4">
                        @can('createNewborn', Composition::class)
                            <a class="button-sync-link" href="{{ $this->createNewbornUrl }}">
                                @icon('plus', 'size-4 shrink-0')
                                {{ __('compositions.actions.create_newborn') }}
                            </a>
                        @endcan
                        @can('createTempDisability', Composition::class)
                            <a class="button-sync-link" href="{{ $this->createTempDisabilityUrl }}">
                                @icon('plus', 'size-4 shrink-0')
                                {{ __('compositions.actions.create_temp_disability') }}
                            </a>
                        @endcan
                    </div>
                @endif
            </div>
            <div
                id="composition-search-filters"
                class="form-row-3 mb-6"
                x-show="showAdditionalParams"
                x-transition
                x-cloak
            >
                @foreach (['filterEncounterId' => 'encounter', 'filterEpisodeOfCareId' => 'episodeOfCare', 'filterSectionFocusUuid' => 'focus'] as $field => $label)
                    <div class="form-group group">
                        <input class="peer input w-full" placeholder=" " id="{{ $field }}" wire:model="{{ $field }}" />
                        <label class="label" for="{{ $field }}">{{ __('compositions.detail.' . $label) }} (UUID)</label>
                        @error($field)
                            <p class="text-error" x-init="showAdditionalParams = true">{{ $message }}</p>
                        @enderror
                    </div>
                @endforeach
            </div>
        </form>
        @php($deniedContexts = $this->deniedContexts)
        @foreach ($deniedContexts as $uuid => [$episode, $encounter])
            <p class="status-alert-yellow mb-4 wrap-anywhere" role="alert">
                {{ __('compositions.errors.access_required', compact('uuid', 'episode', 'encounter')) }}
            </p>
        @endforeach
        <x-submission-updates :ids="$this->unresolvedSubmissions->modelKeys()" action="$refresh" />
        @if ($this->hasPendingAsyncJobs)
            <div class="mb-4 flex flex-wrap items-center gap-3">
                <p role="status" class="status-info-cyan">{{ __('compositions.async.pending') }}</p>
                <button type="button" class="button-outline-primary" wire:click="$refresh" wire:loading.attr="disabled">
                    {{ __('forms.update') }}
                </button>
            </div>
        @endif
        @php($records = $this->paginatedCompositions)
        @foreach ($this->submissionWarnings->diff($records->getCollection()->pluck('latestSubmission.errorMessage')) as $warning)
            <p class="status-alert-yellow mb-4" role="alert">{{ $warning }}</p>
        @endforeach
        @foreach ($this->recoverableSubmissions as $submission)
            <div wire:key="recover-composition-{{ $submission->id }}" class="record-inner-card items-start gap-2 p-4">
                <p class="record-inner-value">
                    {{ $submission->action === CompositionAction::ERLN_RETRY ? __('compositions.erln_resend.title') : $submission->compositionType->label() }}
                </p>
                <p class="record-inner-id-value">
                    {{ __('compositions.columns.encounter') }}: {{ $submission->encounterUuid }}
                </p>
                <button
                    type="button"
                    class="button-outline-primary"
                    wire:click="recoverSubmission({{ $submission->id }})"
                    wire:loading.attr="disabled"
                >
                    {{ __('compositions.async.retry_read') }}
                </button>
            </div>
        @endforeach
        @can('createTempDisability', Composition::class)
            @if ($this->clarifiableUnidentifiedConclusions->isNotEmpty())
                <section class="fieldset-card mb-4 flex flex-col items-start gap-3 p-6">
                    <h2 class="font-semibold">{{ __('compositions.clarification.title') }}</h2>
                    <p>{{ __('compositions.clarification.hint') }}</p>
                    @foreach ($this->clarifiableUnidentifiedConclusions as $merged)
                        <a
                            class="button-outline-primary"
                            href="{{ $this->createTempDisabilityUrl }}?refineFrom={{ $merged->uuid }}"
                        >
                            {{ __('compositions.actions.clarify_after_identification') }}: {{ $merged->title ?: $merged->uuid }}
                        </a>
                    @endforeach
                </section>
            @endif
        @endcan
        @if ($focusSummaries)
            <h2 class="mb-4 font-semibold">{{ __('compositions.focus_results') }}</h2>
            @foreach ($focusSummaries as $item)
                <article class="record-inner-card p-4" wire:key="focus-{{ $item['uuid'] }}">
                    <h3 class="font-semibold">
                        {{ $item['title'] ?: $item['uuid'] }} · {{ CompositionStatus::fromEHealth($item['status'])->label() }}
                    </h3>
                    <dl class="mt-3 grid gap-4 sm:grid-cols-2">
                        @foreach (['type', 'category', 'date', 'subject', 'episodeOfCare', 'encounter'] as $field)
                            @if (filled($item[$field]))
                                <div>
                                    <dt class="record-inner-label">{{ __('compositions.detail.' . $field) }}</dt>
                                    <dd class="record-inner-value wrap-anywhere">{{ $item[$field] }}</dd>
                                </div>
                            @endif
                        @endforeach
                    </dl>
                </article>
            @endforeach
        @endif
        @forelse ($records as $record)
            <article class="record-inner-card min-w-0" wire:key="conclusion-{{ $record->id }}">
                <div class="record-inner-header">
                    <div class="record-inner-column min-w-0 flex-1">
                        <div class="record-inner-label">{{ __('compositions.filter.type') }}</div>
                        <div class="record-inner-value text-[16px]">
                            {{ ($record->type ?? $record->latestSubmission?->compositionType)?->label() ?? '—' }}
                        </div>
                    </div>
                    @if ($record->title)
                        <div class="record-inner-column-bordered min-w-0">
                            <div class="record-inner-label">{{ __('compositions.columns.title') }}</div>
                            <div class="record-inner-value wrap-anywhere">{{ $record->title }}</div>
                        </div>
                    @endif
                    <div class="record-inner-column-bordered shrink-0 md:w-48 xl:w-56">
                        <div class="record-inner-label">{{ __('compositions.columns.status') }}</div>
                        <div><span class="{{ $record->status->color() }}">{{ $record->status->label() }}</span></div>
                    </div>
                    @unless (isset($deniedContexts[$record->uuid]))
                        @include('livewire.composition.parts.record-actions')
                    @endunless
                </div>
                <div class="record-inner-body">
                    <dl class="grid min-w-0 flex-1 grid-cols-2 gap-4 p-4">
                        <div class="col-span-2 sm:col-span-1">
                            <dt class="record-inner-label">{{ __('compositions.columns.category') }}</dt>
                            <dd class="record-inner-value">{{ $record->categoryLabel ?? '—' }}</dd>
                        </div>
                        <div class="col-span-2 sm:col-span-1">
                            <dt class="record-inner-label">{{ __('compositions.columns.date') }}</dt>
                            <dd class="record-inner-value">{{ $record->compositionDateFormatted ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="record-inner-label">{{ __('compositions.columns.period_start') }}</dt>
                            <dd class="record-inner-value">{{ $record->eventPeriodStartDate ?? '—' }}</dd>
                        </div>
                        <div>
                            <dt class="record-inner-label">{{ __('compositions.columns.period_end') }}</dt>
                            <dd class="record-inner-value">{{ $record->eventPeriodEndDate ?? '—' }}</dd>
                        </div>
                        @if (!isset($deniedContexts[$record->uuid]) && $record->erln)
                            <div class="col-span-2 sm:col-span-1">
                                <dt class="record-inner-label">{{ __('compositions.columns.erln_status') }}</dt>
                                <dd class="record-inner-value wrap-anywhere">
                                    {{ $record->erln->integrationStatus ?: $record->erln->taskStatus }} {{ $record->erln->statusMessage }}
                                </dd>
                            </div>
                            @if (filled($record->erln->recordNumber))
                                <div class="col-span-2 sm:col-span-1">
                                    <dt class="record-inner-label">{{ __('compositions.integration.erln_number') }}</dt>
                                    <dd class="record-inner-value">{{ $record->erln->recordNumber }}</dd>
                                </div>
                            @endif
                        @endif
                    </dl>
                    <dl class="record-inner-id-col min-w-0 xl:w-72">
                        @if ($record->uuid)
                            <div>
                                <dt class="record-inner-label">{{ __('compositions.detail.identifier') }}</dt>
                                <dd class="record-inner-id-value">{{ $record->uuid }}</dd>
                            </div>
                        @endif
                        <div>
                            <dt class="record-inner-label">{{ __('compositions.columns.encounter') }}</dt>
                            <dd class="record-inner-id-value">
                                {{ $record->encounterUuid ?? $record->latestSubmission?->encounterUuid ?? '—' }}
                            </dd>
                        </div>
                    </dl>
                </div>
                @if ($record->latestSubmission?->hasRejectionDetails)
                    <p role="alert" class="status-alert-red mx-4 mb-4">{{ __('compositions.async.status.failed') }}</p>
                @elseif ($record->latestSubmission?->errorMessage)
                    <p
                        role="alert"
                        @class([
                            'mx-4 mb-4 wrap-anywhere',
                            'status-alert-yellow' => $record->latestSubmission->resultStatus === CompositionJobStatus::PENDING->value,
                            'status-alert-red' => $record->latestSubmission->resultStatus !== CompositionJobStatus::PENDING->value,
                        ])
                    >
                        {{ $record->latestSubmission->errorMessage }}
                    </p>
                @elseif ($record->latestSubmission?->resultStatus === CompositionJobStatus::PENDING->value)
                    <p role="status" class="status-info-cyan mx-4 mb-4">
                        {{ __('compositions.async.status.pending') }}
                    </p>
                @elseif ($record->status === CompositionStatus::ENTERED_IN_ERROR && $record->latestSubmission?->action === CompositionAction::CANCEL && $record->latestSubmission->resultStatus === CompositionJobStatus::DONE->value)
                    <p role="status" class="status-info-cyan mx-4 mb-4">{{ __('compositions.messages.cancelled') }}</p>
                @endif
            </article>
        @empty
            @if (!$focusSummaries)
                <x-nothing-found :title="__('compositions.errors.not_found')" />
            @endif
        @endforelse
        <div class="mt-6">{{ $records->links() }}</div>
    </div>

    <x-dialog-modal id="conclusion-rejection" wire:model.live="showRejectionModal">
        <x-slot name="title">{{ __('encounters.submission.details') }}</x-slot>
        <x-slot name="content">
            @if ($showRejectionModal && $rejectionDetails)
                <p>{{ __('encounters.submission.job_id') }}: {{ $rejectionDetails['id'] }}</p>
                <p class="text-error wrap-anywhere">{{ $rejectionDetails['error'] }}</p>
            @endif
        </x-slot>
        <x-slot name="footer">
            <button class="button-outline-primary" wire:click="$set('showRejectionModal', false)">{{ __('forms.close') }}</button>
        </x-slot>
    </x-dialog-modal>
    <x-dialog-modal id="conclusion-details" maxWidth="3xl" wire:model.live="showDetailModal">
        <x-slot name="title">{{ __('compositions.detail.title') }}</x-slot>
        <x-slot name="content">
            @if ($showDetailModal && $this->viewingComposition)
                @include('livewire.composition.parts.summary', ['record' => $this->viewingComposition])
            @endif
        </x-slot>
        <x-slot name="footer">
            <button class="button-outline-primary" wire:click="closeDetailModal">{{ __('forms.close') }}</button>
        </x-slot>
    </x-dialog-modal>
    <x-signature-modal
        method="cancelComposition"
        :agreementText="__($form->reasonDictionary === CompositionType::NEWBORN->cancellationReasonDictionary() ? 'compositions.cancel.warning_message_newborn' : 'compositions.cancel.warning_message')"
    >
        <x-slot name="customFields">
            <label class="default-label" for="reason">{{ __('compositions.cancel.reason_label') }} *</label>
            <select class="input-modal" id="reason" wire:model="form.reason">
                <option value="">{{ __('forms.select') }}</option>
                @foreach ($this->cancellationReasons as $code => $description)
                    <option value="{{ $code }}">{{ $description }}</option>
                @endforeach
            </select>
            @error('form.reason')
                <p class="text-error">{{ $message }}</p>
            @enderror
            <label class="default-label" for="reasonText">{{ __('compositions.cancel.justification_label') }} *</label>
            <textarea class="default-input" id="reasonText" rows="3" wire:model="form.reasonText"></textarea>
            @error('form.reasonText')
                <p class="text-error">{{ $message }}</p>
            @enderror
        </x-slot>
    </x-signature-modal>
    @include('livewire.composition.parts.print')
    <x-dialog-modal id="conclusion-erln" wire:model.live="showErlnResendModal">
        <x-slot name="title">{{ __('compositions.erln_resend.title') }}</x-slot>
        <x-slot name="content">{{ __('compositions.erln_resend.confirm_message') }}</x-slot>
        <x-slot name="footer">
            <button class="button-primary" wire:click="resendErln">
                {{ __('compositions.erln_resend.confirm_button') }}
            </button>
            <button class="button-minor" wire:click="closeErlnResendModal">{{ __('forms.close') }}</button>
        </x-slot>
    </x-dialog-modal>
</x-layouts.patient>
