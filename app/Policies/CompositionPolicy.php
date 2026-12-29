<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Composition\CompositionAction;
use App\Enums\Composition\CompositionStatus;
use App\Enums\Composition\CompositionType;
use App\Models\LegalEntity;
use App\Models\MedicalEvents\Sql\Composition;
use App\Models\MedicalEvents\Sql\CompositionLink;
use App\Models\Person\Person;
use App\Models\Preperson;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/**
 * Authorisation for Medical Conclusions (МВН / МВТН).
 *
 * Every action is gated by the matching `composition:*` scope, and creation additionally
 * by the legal entity type and employee role *as a pair* — TV 3.8.1.1 and 3.8.2.1 name
 * combinations, not two separate conditions:
 *
 *   - МВН (NEWBORN)          — OUTPATIENT + SPECIALIST.
 *   - МВТН (TEMP_DISABILITY) — PRIMARY_CARE + DOCTOR, or OUTPATIENT + SPECIALIST.
 *
 * eHealth enforces the same rules again on its side.
 */
class CompositionPolicy
{
    /** A remote denial applies only to this reader in this organization and patient context. */
    public static function deniedContextsKey(User $user, string $subject): string
    {
        return 'composition_denials.' . $user->id . '.' . legalEntity()->id . '.' . $subject;
    }

    public function viewAny(User $user): Response
    {
        return $user->can('composition:search') && $this->inConclusionIssuingEntity()
            ? Response::allow()
            : Response::denyAsNotFound();
    }

    public function view(User $user, Composition $composition, Person|Preperson|null $card = null): Response
    {
        if ($card && !$composition->belongsToCard($card)) {
            return Response::denyAsNotFound();
        }
        if ($card instanceof Person && $composition->prepersonId && $user->cannot('view', $composition->preperson)) {
            return Response::denyAsNotFound();
        }
        if ($composition->status === CompositionStatus::DRAFT) {
            return ($user->can('composition:create') || $user->can('composition:read')) && $this->ownsDraft($user, $composition)
                ? Response::allow() : Response::denyAsNotFound();
        }
        if ($this->hasDeniedContext($user, $composition->subjectUuid, $composition)) {
            return Response::denyAsNotFound();
        }

        return $this->refreshDetails($user, $composition);
    }

    /**
     * A draft author may lack read access. A signed merge also does not grant access to the old card.
     */
    public function viewRelated(User $user, Composition $composition): bool
    {
        return ($composition->status !== CompositionStatus::DRAFT || $user->can('composition:read'))
            && $user->can('view', $composition)
            && (!$composition->prepersonId || ($composition->preperson && $user->can('view', $composition->preperson)));
    }

    public function viewClarifications(User $user): bool
    {
        return $user->can('composition:read') && $user->can('viewAny', Preperson::class);
    }

    /** After approval the reader can retry the remote lookup before seeing cached details. */
    public function refreshDetails(User $user, Composition $composition): Response
    {
        return $composition->uuid && $user->can('composition:read') && $this->inConclusionIssuingEntity()
            ? Response::allow() : Response::denyAsNotFound();
    }

    /**
     * A clinician who can add medical events may still lack access to the patient's card.
     */
    public function writeForPreperson(User $user, Preperson $patient): Response
    {
        if ($user->cannot('view', $patient)) {
            return Response::denyAsNotFound(__('preperson.policy.view'));
        }

        return $user->can('createMedicalEvents', $patient)
            ? Response::allow()
            : Response::denyAsNotFound(__('preperson.policy.create_medical_events'));
    }

    public function update(User $user, Composition $composition, Person|Preperson|null $card = null): Response
    {
        if (!$composition->isEditable || !$composition->encounterUuid || !$composition->sectionFocusUuid
            || !$this->ownsDraft($user, $composition) || ($card && !$composition->belongsToCard($card))) {
            return Response::denyAsNotFound();
        }

        if ($composition->prepersonId && (!$composition->preperson || $this->writeForPreperson($user, $composition->preperson)->denied())) {
            return Response::denyAsNotFound();
        }

        return $this->createForType($user, $composition->type);
    }

    public function delete(User $user, Composition $composition, Person|Preperson $card): Response
    {
        // Rejected attempts still need their original draft for the job history.
        return $composition->latestSubmission ? Response::denyAsNotFound() : $this->update($user, $composition, $card);
    }

    /**
     * A job URL must not reveal whether another clinician's submission exists.
     */
    public function openSubmission(User $user, CompositionLink $link): Response
    {
        return $this->viewSubmission($user, $link) ? Response::allow() : Response::denyAsNotFound();
    }

    public function viewSubmission(User $user, CompositionLink $link): bool
    {
        return (!$link->hasSubmitter || $link->submittedBy($user->id, legalEntity()->id))
            && $link->compositionType && $user->conclusionAuthorUuids($link->compositionType)->containsStrict($link->authorUuid);
    }

    public function viewRejection(User $user, Composition $composition, Person|Preperson $card): Response
    {
        // A newborn's conclusion can be opened from the mother's card.
        if ($this->hasDeniedContext($user, $card->uuid, $composition)) {
            return Response::denyAsNotFound();
        }

        $link = $composition->latestSubmission;
        if (!$link?->hasRejectionDetails || !$this->view($user, $composition, $card)->allowed()) {
            return Response::deny();
        }

        $allowed = $link->action === CompositionAction::ERLN_RETRY
            ? $this->resumeSubmission($user, $link)
            : $this->viewSubmission($user, $link);

        return $allowed ? Response::allow() : Response::deny();
    }

    /**
     * A non-author may have requested an ERLN retry. Only fall back to the author for old jobs.
     */
    public function resumeSubmission(User $user, CompositionLink $link): bool
    {
        return $link->hasSubmitter ? $link->submittedBy($user->id, legalEntity()->id) : $this->viewSubmission($user, $link);
    }

    /**
     * Recovery may require both searching for a conclusion and reading its details.
     */
    public function recoverSubmission(User $user): bool
    {
        return $user->can('viewAny', Composition::class) && $user->can('composition:read');
    }

    public function reopenSubmission(User $user, Composition $composition, Person|Preperson $card): bool
    {
        if ($composition->status !== CompositionStatus::DRAFT) {
            return false;
        }
        $link = $composition->latestSubmission;

        return $link?->remoteJobId && $link->submissionSnapshot && $this->viewSubmission($user, $link)
            && ($card instanceof Preperson || $link->compositionType !== CompositionType::NEWBORN
                || $link->submissionSnapshot['form']['sectionFocusUuid'] === $card->uuid)
            && $this->createForType($user, $link->compositionType)->allowed();
    }

    /**
     * Editing a draft requires the same author qualifications as creating it.
     */
    public function createForType(User $user, CompositionType $type, Person|Preperson|null $patient = null): Response
    {
        if ($patient instanceof Preperson) {
            $access = $this->writeForPreperson($user, $patient);
            if ($access->denied()) {
                return $access;
            }
        }

        return match ($type) {
            CompositionType::NEWBORN => $this->createNewborn($user),
            CompositionType::TEMP_DISABILITY => $this->createTempDisability($user),
        };
    }

    /**
     * Create a birth conclusion — OUTPATIENT + SPECIALIST (TV 3.8.1.1).
     */
    public function createNewborn(User $user): Response
    {
        return $this->mayCreate(
            $user,
            CompositionType::NEWBORN,
            __('compositions.errors.create_newborn_not_allowed'),
        );
    }

    /**
     * Create a temporary disability conclusion (TV 3.8.2.1).
     *
     * PRIMARY_CARE + DOCTOR, or OUTPATIENT + SPECIALIST.
     */
    public function createTempDisability(User $user): Response
    {
        return $this->mayCreate(
            $user,
            CompositionType::TEMP_DISABILITY,
            __('compositions.errors.create_temp_disability_not_allowed'),
        );
    }

    /**
     * Sign an unsigned conclusion (TV 3.8.1.7, 3.8.2.9).
     *
     * Signing is what turns a draft into a legal document, so it is restricted to the
     * author rather than to anyone holding the scope.
     */
    public function sign(User $user, Composition $composition): Response
    {
        if (!$user->can('composition:sign')) {
            return Response::deny(__('compositions.errors.sign_not_allowed'));
        }

        if (!$composition->isSignable) {
            return $composition->status->isSignable()
                ? $this->reviewDenial($composition)
                : Response::deny(__('compositions.errors.sign_status_not_preliminary'));
        }

        return $this->isAuthor($user, $composition)
            ? Response::allow()
            : Response::deny(__('compositions.errors.sign_not_author'));
    }

    /**
     * Mark a conclusion as entered in error (TV 3.8.1.10.1, 3.8.2.15.1).
     *
     * The registry also checks the encounter performer and current integration results before signing.
     */
    public function cancel(User $user, Composition $composition): Response
    {
        if (!$user->can('composition:cancel')) {
            return Response::deny(__('compositions.errors.cancel_not_allowed'));
        }

        if (!$composition->isCancellable) {
            return $composition->status->isCancellable()
                ? $this->reviewDenial($composition)
                : Response::deny(__('compositions.errors.cancel_status_not_final'));
        }

        if (!$this->isAuthor($user, $composition)) {
            return Response::deny(__('compositions.errors.cancel_not_author'));
        }
        if (!$composition->withinCancellationWindow()) {
            $days = config('composition.cancel_days.' . $composition->type->value);

            return Response::deny(__('compositions.errors.cancel_expired', compact('days')), 'unavailable');
        }

        return Response::allow();
    }

    /**
     * Retry ERLN registration for a temporary disability conclusion (TV 3.8.2.14.1).
     */
    public function resendErln(User $user, Composition $composition): Response
    {
        if (!$this->inConclusionIssuingEntity() || !$user->can('composition:create') || !$user->can('composition:read')) {
            return Response::deny(__('compositions.errors.erln_resend_not_allowed'));
        }

        if (!$composition->supportsErln()) {
            return Response::deny(__('compositions.errors.erln_resend_not_applicable'));
        }

        if (!$composition->status->isCancellable()) {
            return Response::deny(__('compositions.errors.erln_resend_not_final'));
        }

        if (!$composition->isReviewable) {
            return $this->reviewDenial($composition);
        }

        return $composition->hasRetryableErlnError()
            ? Response::allow()
            : Response::deny(__('compositions.errors.erln_resend_not_error'));
    }

    protected function reviewDenial(Composition $composition): Response
    {
        return Response::deny($composition->hasReadContext
            ? __('compositions.async.pending')
            : __('compositions.errors.missing_read_context'), 'unavailable');
    }

    /**
     * The scope, the legal entity type and the employee role, checked as one rule.
     *
     * Checking the entity type on its own is what allowed an outpatient DOCTOR to reach
     * the birth conclusion flow: the pair is the requirement, so the pair is the check.
     */
    private function mayCreate(User $user, CompositionType $type, string $denial): Response
    {
        if (!$user->can('composition:create')) {
            return Response::deny($denial);
        }

        if (legalEntity()?->compositionAuthorRole($type) === null) {
            return Response::deny($denial);
        }

        if ($user->conclusionAuthorUuids($type)->isNotEmpty()) {
            return Response::allow();
        }

        // SPECIALIST/DOCTOR is present, but none of their positions may issue this
        // category (e.g. endocrinologist P56 vs LIVE_BIRTH). Surface that, not a
        // generic "create not allowed".
        if ($type === CompositionType::NEWBORN && $user->conclusionAuthorUuids(CompositionType::TEMP_DISABILITY)->isNotEmpty()) {
            return Response::deny(__('errors.ehealth.messages.illegal_author_position'));
        }

        return Response::deny($denial);
    }

    /**
     * Whether the current legal entity may issue conclusions at all.
     */
    private function inConclusionIssuingEntity(): bool
    {
        return in_array(
            legalEntity()?->type?->name,
            [LegalEntity::TYPE_PRIMARY_CARE, LegalEntity::TYPE_OUTPATIENT],
            true,
        );
    }

    private function hasDeniedContext(User $user, ?string $patientUuid, Composition $composition): bool
    {
        return $patientUuid && session()->has(self::deniedContextsKey($user, $patientUuid) . '.' . $composition->uuid);
    }

    private function ownsDraft(User $user, Composition $composition): bool
    {
        $link = $composition->latestSubmission;

        return $composition->uuid === null && $composition->custodian?->value && $composition->custodian->value === legalEntity()?->uuid
            && $this->isAuthor($user, $composition)
            && (!$link || ($link->authorUuid === $composition->authorUuid && $link->compositionType === $composition->type
                && (!$link->hasSubmitter || $link->submittedBy($user->id, legalEntity()->id))));
    }

    private function isAuthor(User $user, Composition $composition): bool
    {
        $authorUuid = $composition->authorUuid;

        return $composition->type && $authorUuid
            && $user->conclusionAuthorUuids($composition->type)->containsStrict($authorUuid);
    }
}
