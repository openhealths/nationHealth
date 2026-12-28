<?php

declare(strict_types=1);

namespace Tests\Feature\Composition;

use Illuminate\Foundation\Testing\DatabaseTransactions;

trait RefreshCompositionDatabase
{
    // Keep the historical trait name for callers; never rebuild a shared database.
    use DatabaseTransactions;
    use UsesCompositionDictionaries;

    protected function setUpRefreshCompositionDatabase(): void
    {
        \Illuminate\Support\Facades\Bus::fake();
        $this->withSession([config('ehealth.api.oauth.bearer_token') => 'composition-test-token']);
    }
}
