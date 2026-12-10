<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Classes\eHealth\EHealthRequest;
use Closure;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;

/**
 * Fake of an eHealth API client. The container gives a new client on every resolve, as in the application; each one
 * answers the prepared way, without network access, and records its requests here. Only the transport is replaced:
 * the client still builds the request, validates the response and reports errors as it does in the application.
 */
abstract class EHealthApiFake
{
    /**
     * Requests the clients received, in the order they were sent.
     *
     * @var Request[]
     */
    public array $receivedRequests = [];

    /**
     * Put a client answering with the given response into the container, where the application takes it from.
     *
     * @param  int  $status
     * @param  array  $body
     * @return static
     */
    public static function respond(int $status, array $body): static
    {
        return self::bind(static fn(): PromiseInterface => Factory::response($body, $status));
    }

    /**
     * Put a client answering each request the way the given closure decides into the container, where the
     * application takes it from.
     *
     * @param  Closure  $answer  Gets the request and returns the response
     * @return static
     */
    public static function respondUsing(Closure $answer): static
    {
        return self::bind($answer);
    }

    /**
     * Put a client that can't connect to eHealth into the container, where the application takes it from.
     *
     * @return static
     */
    public static function unreachable(): static
    {
        return self::bind(Factory::failedConnection());
    }

    /**
     * Class of the eHealth API client the fake replaces.
     *
     * @return class-string<EHealthRequest>
     */
    abstract protected static function client(): string;

    /**
     * Make the container build a client answering every request with the given answer.
     *
     * @param  Closure  $answer
     * @return static
     */
    private static function bind(Closure $answer): static
    {
        $fake = new static();
        $client = static::client();

        app()->bind(
            $client,
            static fn(): EHealthRequest => new $client(app(Factory::class))
                ->stub([
                    static function (Request $request) use ($fake, $answer): PromiseInterface {
                        $fake->receivedRequests[] = $request;

                        return $answer($request);
                    },
                ])
                ->preventStrayRequests(),
        );

        return $fake;
    }
}
