<?php

declare(strict_types=1);

namespace Tests\Unit\Livewire;

use App\Livewire\Components\FlashMessage;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class IgnoreSpuriousToJsonCallsTest extends TestCase
{
    #[Test]
    public function to_json_livewire_rpc_is_swallowed_instead_of_method_not_found(): void
    {
        Livewire::test(FlashMessage::class)
            ->call('toJSON')
            ->assertSuccessful();
    }

    /**
     * @return void
     */
    #[Test]
    public function livewire_serializes_the_wire_proxy_locally_before_the_rpc_fallback(): void
    {
        // Livewire 4 handles JSON serialization in the proxy before building a commit.
        $script = file_get_contents(base_path('vendor/livewire/livewire/dist/livewire.js'));
        $this->assertNotFalse($script);
        $this->assertMatchesRegularExpression(
            '/property === "toJSON"\)\s*\{\s*return \(\) => component\.toJSON\(\);\s*\} else if [^{]+\{\s*return getFallback\(component\)\(property\);/',
            $script
        );
    }
}
