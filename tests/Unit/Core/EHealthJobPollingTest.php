<?php

declare(strict_types=1);

namespace Tests\Unit\Core;

use App\Classes\eHealth\Api\Job;
use App\Classes\eHealth\EHealthResponse;
use App\Enums\JobStatus;
use App\Jobs\RemoteEHealthLinksProcessing;
use App\Models\EhealthLink;
use App\Models\LegalEntity;
use GuzzleHttp\Psr7\Response;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Crypt;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EHealthJobPollingTest extends TestCase
{
    public static function pendingPolls(): array
    {
        return [
            'initial poll' => ['pending', 1, 5],
            'still processing' => ['processing', 2, 10],
            'first capped delay' => ['accepted', 7, 300],
            'long-running job' => ['queued', 250, 300],
        ];
    }

    #[DataProvider('pendingPolls')]
    public function test_pending_link_delays_the_next_poll_without_finishing_the_sync(string $status, int $attempt, int $delay): void
    {
        Bus::fake();
        $entity = $this->mock(LegalEntity::class)->makePartial();
        $entity->shouldReceive('setEntityStatus')->once()->with(JobStatus::PROCESSING, '');
        $link = new EhealthLink(['entity' => 'job', 'href' => '/api/jobs/pending-job']);
        $api = $this->mock(Job::class);
        $api->shouldReceive('withToken')->once()->with('test-token')->andReturnSelf();
        $api->shouldReceive('getDetails')->once()->with('pending-job')
            ->andReturn(new EHealthResponse(new Response(), static fn() => ['status' => $status]));

        $worker = new RemoteEHealthLinksProcessing($link, $entity);
        $worker->withFakeBatch(options: ['token' => Crypt::encryptString('test-token')]);
        $worker->withFakeQueueInteractions();
        $worker->job->attempts = $attempt;
        $worker->handle();

        $worker->assertReleased($delay);
        Bus::assertNothingBatched();
    }
}
