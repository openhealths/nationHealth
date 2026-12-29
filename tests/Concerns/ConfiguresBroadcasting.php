<?php

declare(strict_types=1);

namespace Tests\Concerns;

use App\Providers\BroadcastServiceProvider;

trait ConfiguresBroadcasting
{
    protected function configureBroadcasting(string $connection = 'reverb', ?string $secret = 'testing'): void
    {
        config([
            'broadcasting.default' => $connection,
            'broadcasting.connections.reverb.app_id' => 'testing',
            'broadcasting.connections.reverb.key' => 'testing',
            'broadcasting.connections.reverb.secret' => $secret,
            'broadcasting.connections.reverb.options.host' => 'localhost',
        ]);
        $this->app->getProvider(BroadcastServiceProvider::class)->boot();
    }
}
