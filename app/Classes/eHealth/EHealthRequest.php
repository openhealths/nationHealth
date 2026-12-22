<?php

declare(strict_types=1);

namespace App\Classes\eHealth;

use App\Classes\eHealth\Errors\BaseErrorTranslator;
use App\Contracts\ApiErrorTranslator;
use App\Exceptions\EHealth\EHealthConnectionException;
use App\Exceptions\EHealth\EHealthResponseException;
use App\Exceptions\EHealth\EHealthValidationException;
use App\Traits\EHealthApiFormatter;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\HigherOrderTapProxy;
use Illuminate\Support\Str;

abstract class EHealthRequest extends PendingRequest
{
    use EHealthApiFormatter;

    public const string QUERY_PARAM_PAGE_SIZE = 'page_size';

    /**
     * The HTTP request timeout in seconds.
     * This is specifically needed to load dictionaries
     * TODO load dictionaries during first-run or similar installation process
     */
    public const int TIMEOUT = 100;

    protected ?Closure $validator = null;

    protected ?Closure $mapper = null;

    public function __construct(?Factory $factory = null, $middleware = [])
    {
        parent::__construct($factory, $middleware);

        $this->withHeaders([
            'X-Custom-PSK' => config('ehealth.api.token'),
            'API-key' => config('ehealth.api.api_key'),
        ]);

        $token = session()->get(
            config('ehealth.api.oauth.bearer_token')
        );

        if ($token) {
            $this->withToken($token);
        }

        $this->baseUrl(
            config('ehealth.api.domain')
        );
    }

    /**
     * Sends an HTTP request to the eHealth API and handles the response.
     *
     * This method overrides the parent send method to provide custom error handling:
     * - Returns the response if it is not an EHealthResponse instance.
     * - Returns the response if it is successful.
     * - Throws EHealthValidationException if the response status is 422 (validation error).
     * - Throws EHealthResponseException for all other unsuccessful responses.
     *
     * @param  string  $method  The HTTP method (e.g., 'GET', 'POST', etc.).
     * @param  string  $url  The endpoint URL.
     * @param  array  $options  Additional request options (query, body, headers, etc.).
     * @return EHealthResponse|Response
     * @throws EHealthConnectionException|EHealthValidationException|EHealthResponseException
     */
    public function send(string $method, string $url, array $options = []): EHealthResponse|Response
    {
        Log::debug("eHealth Request: {$method} {$url}", [
            'options' => $this->sanitizeOptionsForLog($options),
        ]);

        try {
            $response = parent::send($method, $url, $options);
        } catch (ConnectionException $exception) {
            throw new EHealthConnectionException($exception->getMessage(), $exception->getCode(), $exception);
        }

        if (!is_a($response, EHealthResponse::class)) {
            return $response;
        }

        if ($response->successful() || $response->redirect()) {
            return $response;
        }

        if ($response->status() === 422) {
            Log::error('eHealth validation failed 422', [
                'url' => $url,
                'request' => $this->sanitizeOptionsForLog($options),
                'response' => $response->json()
            ]);
            throw new EHealthValidationException($response->json(), $this->errorTranslator());
        }

        $exception = new EHealthResponseException($response, $this->errorTranslator());
        Log::error('eHealth request failed', [
            'status' => $response->status(),
            'url' => $url,
            ...$exception->responseLogContext(),
        ]);

        throw $exception;
    }

    /**
     * Remove sensitive and too-large values from HTTP client logs.
     */
    protected function sanitizeOptionsForLog(array $options): array
    {
        if (isset($options['json']) && is_array($options['json'])) {
            $json = $options['json'];

            foreach (['signed_content', 'signed_medication_request_request', 'signed_medication_reject', 'signed_device_request_request', 'signed_data', 'signed_legal_entity_request'] as $signedKey) {
                if (isset($json[$signedKey]) && is_string($json[$signedKey])) {
                    $json[$signedKey] = '[base64_signed_content_redacted length=' . strlen($json[$signedKey]) . ']';
                }
            }

            // Composition sign/cancel carry the PKCS#7 blob in `data`.
            if (isset($json['data']) && is_string($json['data']) && strlen($json['data']) > 512) {
                $json['data'] = '[base64_signed_content_redacted length=' . strlen($json['data']) . ']';
            }

            foreach (['token.password', 'token.client_secret', 'token.refresh_token'] as $credentialKey) {
                if (Arr::has($json, $credentialKey)) {
                    Arr::set($json, $credentialKey, '[redacted]');
                }
            }

            $options['json'] = $json;
        }

        if (isset($options['body']) && is_string($options['body']) && strlen($options['body']) > 512) {
            $options['body'] = '[body_redacted length=' . strlen($options['body']) . ' preview=' . Str::limit($options['body'], 120) . ']';
        }

        return $options;
    }

    /**
     * Set a Callable validator for the response, which accepts an EHealthResponse instance as an argument.
     * See EHealthResponse::validate().
     *
     * @param  callable  $validator
     */
    protected function setValidator(callable $validator): void
    {
        $this->validator = $validator;
    }

    /**
     * Set a Callable mapper for the response, which accepts an EHealthResponse instance as an argument.
     * See EHealthResponse::map().
     *
     * @param  callable  $mapper
     * @return void
     */
    protected function setMapper(callable $mapper): void
    {
        $this->mapper = $mapper;
    }

    /**
     * Set the default page size for the request.
     * It's the maximum number of items that can be returned per page.
     */
    protected function setDefaultPageSize(): void
    {
        $this->withQueryParameters([
            self::QUERY_PARAM_PAGE_SIZE => config('ehealth.api.page_size'),
        ]);
    }

    /**
     * Get the translator of the errors this resource returns. A resource with its own errors overrides it.
     *
     * @return ApiErrorTranslator
     */
    protected function errorTranslator(): ApiErrorTranslator
    {
        return new BaseErrorTranslator();
    }

    /**
     * Overrides the HTTP Client Request method to get a custom response.
     */
    protected function newResponse($response): HigherOrderTapProxy|EHealthResponse
    {
        return tap(new EHealthResponse($response, $this->validator, $this->mapper, $this->errorTranslator()), function (EHealthResponse $laravelResponse) {

            if ($this->truncateExceptionsAt === null) {
                return;
            }

            $this->truncateExceptionsAt === false
                ? $laravelResponse->dontTruncateExceptions()
                : $laravelResponse->truncateExceptionsAt($this->truncateExceptionsAt);
        });
    }

    public function asMis(): self
    {
        $misToken = config('ehealth.api.mis_token');
        $misApiKey = config('ehealth.api.mis_api_key');

        if (empty($misApiKey)) {
            throw new \RuntimeException('CRITICAL: MIS API Key is missing!');
        }

        if (empty($misToken)) {
            throw new \RuntimeException('CRITICAL: MIS Token is missing! Check if it is expired.');
        }

        // 1. We forcibly replace the Bearer Token with the MIS token
        $this->withToken($misToken);

        // 2. Update the API-key and add a User-Agent to bypass WAF (Cloudflare)
        $this->withHeaders([
            'API-key' => $misApiKey,
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36',
            'Accept' => 'application/json',
        ]);

        return $this;
    }
}
