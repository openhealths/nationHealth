<?php

declare(strict_types=1);

namespace Tests\Feature\Equipment;

use App\Enums\Equipment\Status;
use App\Enums\User\Role;
use App\Models\Division;
use App\Models\Equipment;
use App\Models\LegalEntity;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshInstalledDatabase;
use Tests\TestCase;

/**
 * Who may view, create and change the equipment of the legal entity.
 *
 * Creating equipment, changing its status and editing or deleting its draft are given only to the owner and the
 * administrator, while viewing it and changing its availability are given to the six roles the requirements list,
 * although the medical administrator holds the read scope too. The expected roles are written out here instead of
 * being read from the configuration, so an accidental change of the role scopes fails this test.
 */
class EquipmentPolicyTest extends TestCase
{
    use RefreshInstalledDatabase;

    /**
     * Roles allowed to manage equipment, each in a legal entity type that has it.
     *
     * @return array
     */
    public static function managingRoles(): array
    {
        return [
            'owner' => [LegalEntity::TYPE_PRIMARY_CARE, Role::OWNER],
            'admin' => [LegalEntity::TYPE_PRIMARY_CARE, Role::ADMIN],
        ];
    }

    /**
     * Roles allowed to view equipment and change its availability only, each in a legal entity type that has it.
     *
     * @return array
     */
    public static function availabilityRoles(): array
    {
        return [
            'doctor' => [LegalEntity::TYPE_PRIMARY_CARE, Role::DOCTOR],
            'specialist' => [LegalEntity::TYPE_OUTPATIENT, Role::SPECIALIST],
            'assistant' => [LegalEntity::TYPE_PRIMARY_CARE, Role::ASSISTANT],
            'laborant' => [LegalEntity::TYPE_PRIMARY_CARE, Role::LABORANT],
        ];
    }

    /**
     * The role may view equipment, create it, and change its status and availability.
     *
     * @param  string  $legalEntityType
     * @param  Role  $role
     * @return void
     */
    #[DataProvider('managingRoles')]
    public function test_role_can_view_create_and_change_equipment(string $legalEntityType, Role $role): void
    {
        $legalEntity = LegalEntity::factory()->ofType($legalEntityType)->create();
        $equipment = Equipment::factory()->for(Division::factory()->for($legalEntity))->create();
        $user = $this->userWithRole($legalEntity, $role);

        $this->assertTrue($user->can('viewAny', Equipment::class));
        $this->assertTrue($user->can('view', $equipment));
        $this->assertTrue($user->can('create', Equipment::class));
        $this->assertTrue($user->can('updateStatus', $equipment));
        $this->assertTrue($user->can('updateAvailabilityStatus', $equipment));
    }

    /**
     * The role holds the write scope, but may only view equipment and change its availability: it may neither create
     * equipment nor change its status.
     *
     * @param  string  $legalEntityType
     * @param  Role  $role
     * @return void
     */
    #[DataProvider('availabilityRoles')]
    public function test_role_can_view_equipment_and_change_only_its_availability(string $legalEntityType, Role $role): void
    {
        $legalEntity = LegalEntity::factory()->ofType($legalEntityType)->create();
        $equipment = Equipment::factory()->for(Division::factory()->for($legalEntity))->create();
        $user = $this->userWithRole($legalEntity, $role);
        $this->assertTrue($user->can('equipment:write'), "Role $role->value doesn't hold the write scope");

        $this->assertTrue($user->can('viewAny', Equipment::class));
        $this->assertTrue($user->can('view', $equipment));
        $this->assertTrue($user->can('updateAvailabilityStatus', $equipment));
        $this->assertFalse($user->can('create', Equipment::class));
        $this->assertFalse($user->can('updateStatus', $equipment));
    }

    /**
     * The medical administrator holds the read scope, but is not among the roles that may view equipment.
     *
     * @return void
     */
    public function test_medical_administrator_with_read_scope_cannot_view_equipment(): void
    {
        $legalEntity = LegalEntity::factory()->create();
        $equipment = Equipment::factory()->for(Division::factory()->for($legalEntity))->create();
        $user = $this->userWithRole($legalEntity, Role::MED_ADMIN);
        $this->assertTrue($user->can('equipment:read'));

        $this->assertFalse($user->can('viewAny', Equipment::class));
        $this->assertFalse($user->can('view', $equipment));
    }

    /**
     * The role holds the write scope, but may not delete a draft: only the owner and the administrator manage drafts.
     *
     * @param  string  $legalEntityType
     * @param  Role  $role
     * @return void
     */
    #[DataProvider('availabilityRoles')]
    public function test_role_cannot_delete_draft(string $legalEntityType, Role $role): void
    {
        $legalEntity = LegalEntity::factory()->ofType($legalEntityType)->create();
        $draft = Equipment::factory()->for(Division::factory()->for($legalEntity))->draft()->create();
        $user = $this->userWithRole($legalEntity, $role);

        $this->assertFalse($user->can('delete', $draft));
    }

    /**
     * Equipment of another legal entity can be neither viewed nor changed, and its draft can't be deleted.
     *
     * @return void
     */
    public function test_equipment_of_another_legal_entity_is_not_available(): void
    {
        $equipment = Equipment::factory()->create();
        $draft = Equipment::factory()->draft()->create();
        $user = $this->userWithRole(LegalEntity::factory()->create(), Role::OWNER);

        $this->assertFalse($user->can('view', $equipment));
        $this->assertFalse($user->can('updateStatus', $equipment));
        $this->assertFalse($user->can('updateAvailabilityStatus', $equipment));
        $this->assertFalse($user->can('delete', $draft));
    }

    /**
     * Statuses of equipment that is not active.
     *
     * @return array
     */
    public static function statusesOtherThanActive(): array
    {
        return [
            'inactive' => [Status::INACTIVE],
            'entered in error' => [Status::ENTERED_IN_ERROR],
            'draft' => [Status::DRAFT],
        ];
    }

    /**
     * The availability can be changed only for active equipment.
     *
     * @param  Status  $status
     * @return void
     */
    #[DataProvider('statusesOtherThanActive')]
    public function test_availability_of_equipment_that_is_not_active_cannot_be_changed(Status $status): void
    {
        $legalEntity = LegalEntity::factory()->create();
        $equipment = Equipment::factory()->for(Division::factory()->for($legalEntity))->create(['status' => $status]);
        $user = $this->userWithRole($legalEntity, Role::OWNER);

        $this->assertFalse($user->can('updateAvailabilityStatus', $equipment));
    }

    /**
     * Statuses of equipment whose status can't be changed any more.
     *
     * @return array
     */
    public static function finalStatuses(): array
    {
        return [
            'entered in error' => [Status::ENTERED_IN_ERROR],
            'draft' => [Status::DRAFT],
        ];
    }

    /**
     * The status of equipment entered in error, or of a draft not registered yet, can't be changed.
     *
     * @param  Status  $status
     * @return void
     */
    #[DataProvider('finalStatuses')]
    public function test_status_of_equipment_entered_in_error_or_draft_cannot_be_changed(Status $status): void
    {
        $legalEntity = LegalEntity::factory()->create();
        $equipment = Equipment::factory()->for(Division::factory()->for($legalEntity))->create(['status' => $status]);
        $user = $this->userWithRole($legalEntity, Role::OWNER);

        $this->assertFalse($user->can('updateStatus', $equipment));
    }

    /**
     * Only a draft can be edited or deleted; equipment registered in eHealth can't.
     *
     * @param  string  $legalEntityType
     * @param  Role  $role
     * @return void
     */
    #[DataProvider('managingRoles')]
    public function test_only_draft_can_be_edited_or_deleted(string $legalEntityType, Role $role): void
    {
        $legalEntity = LegalEntity::factory()->ofType($legalEntityType)->create();
        $division = Division::factory()->for($legalEntity)->create();
        $draft = Equipment::factory()->for($division)->draft()->create();
        $registered = Equipment::factory()->for($division)->create();
        $user = $this->userWithRole($legalEntity, $role);

        $this->assertTrue($user->can('edit', $draft));
        $this->assertTrue($user->can('delete', $draft));
        $this->assertFalse($user->can('edit', $registered));
        $this->assertFalse($user->can('delete', $registered));
    }

    /**
     * Statuses of the legal entity and whether equipment can be created in it.
     *
     * @return array
     */
    public static function legalEntityStatuses(): array
    {
        return [
            'suspended' => ['SUSPENDED', true],
            'closed' => ['CLOSED', false],
        ];
    }

    /**
     * A suspended legal entity still creates equipment, a closed one doesn't.
     *
     * @param  string  $legalEntityStatus
     * @param  bool  $canCreate
     * @return void
     */
    #[DataProvider('legalEntityStatuses')]
    public function test_equipment_is_created_only_in_an_active_or_suspended_legal_entity(string $legalEntityStatus, bool $canCreate): void
    {
        $legalEntity = LegalEntity::factory()->create(['status' => $legalEntityStatus]);
        $user = $this->userWithRole($legalEntity, Role::OWNER);

        $this->assertSame($canCreate, $user->can('create', Equipment::class));
    }
}
