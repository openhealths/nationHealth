<?php

declare(strict_types=1);

namespace Tests\Feature\Declaration;

use App\Jobs\CompleteSync;
use App\Jobs\DeclarationDetailsSync;
use App\Jobs\PersonAuthMethodSync;
use App\Models\Declaration;
use App\Models\LegalEntity;
use App\Models\Person\Person;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use ReflectionMethod;
use Tests\TestCase;

class DeclarationDetailsSyncPersonScopeTest extends TestCase
{
    use DatabaseTransactions;

    #[DataProvider('tokenScopes')]
    public function test_person_sync_requires_person_read_in_the_session_token(array $scopes, string $expectedJob): void
    {
        $legalEntity = LegalEntity::factory()->create();
        $user = User::factory()->create();

        DB::table('sessions')->insert([
            'id' => 'declaration-details-sync-test',
            'user_id' => $user->id,
            'payload' => base64_encode(serialize([
                config('ehealth.api.oauth.bearer_token') => 'token',
                config('ehealth.api.oauth.token_scopes') => $scopes,
                'ehealth_legal_entity_uuid' => $legalEntity->uuid,
                'auth_token_expires_at' => time() + 3600,
            ])),
            'last_activity' => time(),
        ]);
        $user->setAttribute('session_id', 'declaration-details-sync-test');

        $declaration = new Declaration();
        $declaration->setRelation('person', new Person());
        $job = new DeclarationDetailsSync($declaration, $legalEntity);
        $job->user = $user;

        $next = new ReflectionMethod($job, 'getNextEntityJob')->invoke($job);

        $this->assertInstanceOf($expectedJob, $next);
    }

    public static function tokenScopes(): array
    {
        return [
            'with person:read' => [['declaration:read', 'person:read'], PersonAuthMethodSync::class],
            'without person:read' => [['declaration:read'], CompleteSync::class],
        ];
    }
}
