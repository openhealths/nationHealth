<?php

declare(strict_types=1);

namespace App\Models\MedicalEvents\Sql;

use App\Classes\eHealth\EHealth;
use App\Enums\Composition\CompositionAction;
use App\Enums\Composition\CompositionJobStatus;
use App\Enums\Composition\CompositionType;
use App\Enums\JobStatus;
use App\Models\EhealthLink;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Models\User;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Arr;

/** A job link with the composition API's polling URL and submission metadata. */
final class CompositionLink extends EhealthLink
{
    protected $table = 'ehealth_links';

    protected function remoteJobId(): Attribute
    {
        return Attribute::get(fn() => $this->href ? rawurldecode(basename($this->href)) : null);
    }

    protected function action(): Attribute
    {
        return Attribute::get(fn() => CompositionAction::from($this->job->request_data['action']));
    }

    protected function compositionType(): Attribute
    {
        return Attribute::get(fn() => CompositionType::tryFrom($this->job->request_data['context']['type'] ?? ''));
    }

    protected function authorUuid(): Attribute
    {
        return Attribute::get(fn() => $this->job->request_data['context']['author'] ?? null);
    }

    protected function encounterUuid(): Attribute
    {
        return Attribute::get(fn() => $this->job->request_data['context']['encounter'] ?? null);
    }

    protected function episodeUuid(): Attribute
    {
        return Attribute::get(fn() => $this->job->request_data['context']['episode'] ?? null);
    }

    protected function hasSubmitter(): Attribute
    {
        // Only legacy submissions lack both fields. Incomplete ownership must not grant access.
        return Attribute::get(function (): bool {
            $request = $this->job->request_data ?? [];

            return array_key_exists('userId', $request) || array_key_exists('legalEntityId', $request);
        });
    }

    protected function resultStatus(): Attribute
    {
        return Attribute::get(fn() => match ($this->job->status) {
            JobStatus::COMPLETED->value => CompositionJobStatus::DONE->value,
            JobStatus::FAILED->value => CompositionJobStatus::FAILED->value,
            default => CompositionJobStatus::PENDING->value,
        });
    }

    protected function resultCompositionUuid(): Attribute
    {
        // A corrected draft keeps its ID. A later attempt's UUID does not belong to the rejected creation.
        return Attribute::get(fn(): ?string => $this->action === CompositionAction::CREATE && $this->resultStatus !== CompositionJobStatus::DONE->value
            ? null : $this->composition?->uuid);
    }

    /**
     * Restore the submitted form, encounter and optional authentication method.
     * Older jobs stored the form and selected encounter at the top level.
     */
    protected function submissionSnapshot(): Attribute
    {
        return Attribute::get(function (): ?array {
            $request = $this->job->request_data;
            $snapshot = $request['wizard'] ?? $request;
            if (empty($snapshot['form']) || !$this->encounterUuid || !$this->authorUuid) {
                return null;
            }

            $form = Arr::except($snapshot['form'], ['knedp', 'keyContainer', 'password']);
            if ($this->compositionType === CompositionType::NEWBORN) {
                $form['subjectUuid'] ??= $form['prepersonUuid'] ?? null;
                $form['sectionFocusUuid'] ??= $form['personUuid'] ?? null;
            }
            if (empty($form['subjectUuid']) || empty($form['sectionFocusUuid'])) {
                return null;
            }

            $form['encounterUuid'] = $this->encounterUuid;
            $encounter = [
                'uuid' => $this->encounterUuid,
                'authorUuid' => $this->authorUuid,
                'subjectUuid' => $form['subjectUuid'],
                'episodeUuid' => $this->episodeUuid,
            ] + ($snapshot['encounter'] ?? $snapshot['selectedEncounter'] ?? []);

            return compact('form', 'encounter') + Arr::only($snapshot, ['authMethod']);
        });
    }

    protected function isSuspended(): Attribute
    {
        return Attribute::get(fn(): bool => $this->job->status === JobStatus::SUSPENDED->value);
    }

    protected function hasRejectionDetails(): Attribute
    {
        return Attribute::get(fn(): bool => $this->resultStatus === CompositionJobStatus::FAILED->value && $this->remoteJobId !== null);
    }

    protected function errorMessage(): Attribute
    {
        return Attribute::get(function (): string {
            if ($this->isSuspended) {
                return __($this->remoteJobId ? 'compositions.errors.polling_suspended' : 'compositions.errors.submission_unconfirmed');
            }

            $message = implode(' ', $this->job->response_data['errors'] ?? []);

            return $message === '' && $this->job->status === JobStatus::FAILED->value
                ? __('compositions.errors.async_job_failed') : $message;
        });
    }

    protected function pendingMessage(): Attribute
    {
        return Attribute::get(fn() => $this->errorMessage ?: __('compositions.async.pending'));
    }

    public function composition(): BelongsTo
    {
        return $this->belongsTo(Composition::class, 'linkable_id');
    }

    #[Scope]
    protected function forPatient(Builder $query, Person|Preperson $patient): void
    {
        $query->whereHas('composition', fn(Builder $records) => $records->forPatient($patient));
    }

    #[Scope]
    protected function visibleOnCard(Builder $query, Person|Preperson $card, User $user): void
    {
        $query->whereHas('composition', fn(Builder $records) => $records->visibleOnCard($card, $user));
    }

    #[Scope]
    protected function visibleForPatient(Builder $query, Person|Preperson $patient, User $user): void
    {
        // Recovery reads eHealth with the subject's UUID. A mother's card can show a birth job but cannot supply that UUID.
        $query->whereHas('composition', fn(Builder $records) => $records->forPatient($patient)->visibleTo($user));
    }

    #[Scope]
    protected function creationOrSignature(Builder $query, ?CompositionType $type = null): Builder
    {
        return $query->whereHas('job', function (Builder $job) use ($type): void {
            $job->whereIn('request_data->action', [CompositionAction::CREATE, CompositionAction::SIGN]);
            if ($type !== null) {
                $job->where('request_data->context->type', $type->value);
            }
        });
    }

    #[Scope]
    protected function pending(Builder $query): void
    {
        $query->whereHas('job', fn(Builder $job) => $job->whereIn('status', [JobStatus::PENDING, JobStatus::SUSPENDED]));
    }

    #[Scope]
    protected function pendingCreations(Builder $query, CompositionType $type): Builder
    {
        return $query->pending()->whereHas('job', static fn(Builder $job) => $job
            ->where('request_data->action', CompositionAction::CREATE->value)
            ->where('request_data->context->type', $type->value));
    }

    #[Scope]
    protected function suspendedWithReceipt(Builder $query): Builder
    {
        return $query->whereNotNull('href')->whereRelation('job', 'status', JobStatus::SUSPENDED->value);
    }

    #[Scope]
    protected function recoverableBy(Builder $query, int $userId, int $legalEntityId): void
    {
        $query->whereNull('href')
            ->whereHas('job', fn(Builder $job) => $job->whereStatus(JobStatus::SUSPENDED->value)
                ->whereIn('request_data->action', [CompositionAction::CREATE, CompositionAction::SIGN, CompositionAction::ERLN_RETRY])
                ->where('request_data->userId', $userId)->where('request_data->legalEntityId', $legalEntityId));
    }

    public static function jobHref(string $id): string
    {
        return '/composition/job/' . rawurlencode($id);
    }

    public function translatedErrorMessage(): string
    {
        $errors = $this->job->response_data['errors'] ?? [];
        if ($this->isSuspended || !$errors) {
            return $this->errorMessage;
        }

        // Older jobs can contain several untranslated errors. Translate each before joining them.
        return implode(' ', array_map(EHealth::composition()->translateError(...), $errors));
    }

    public function submittedBy(int $userId, int $legalEntityId): bool
    {
        $request = $this->job->request_data;

        return ($request['userId'] ?? null) === $userId && ($request['legalEntityId'] ?? null) === $legalEntityId;
    }

    protected static function booted(): void
    {
        static::addGlobalScope('composition', static fn(Builder $query) => $query
            ->where($query->qualifyColumn('linkable_type'), (new Composition())->getMorphClass())
            ->where($query->qualifyColumn('entity'), 'job'));
    }
}
