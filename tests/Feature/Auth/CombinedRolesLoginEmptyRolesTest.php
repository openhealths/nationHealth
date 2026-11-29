<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;

/**
 * Runs every CombinedRolesLoginTest scenario against a database without any installed roles.
 * The deletion happens inside the test transaction and is rolled back.
 */
class CombinedRolesLoginEmptyRolesTest extends CombinedRolesLoginTest
{
    protected function setUp(): void
    {
        parent::setUp();

        DB::table('roles')->delete();
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
