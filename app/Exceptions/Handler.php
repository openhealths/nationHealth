<?php

declare(strict_types=1);

namespace App\Exceptions;

use App\Exceptions\MedicalEvents\ClinicalStorageException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class Handler extends ExceptionHandler
{
    /**
     * Register the exception handling callbacks for the application.
     */
    public function register(): void
    {
        // The frontend's API calls get JSON errors whatever they accept, a redirect or an HTML page would break them
        $this->shouldRenderJsonWhen(static fn(Request $request): bool => $request->is('api/*') || $request->expectsJson());

        // Unknown URLs, missing records and policies denying with 404 all answer the API with the same message
        $this->renderable(static function (HttpExceptionInterface $exception, Request $request): ?JsonResponse {
            if ($exception->getStatusCode() !== Response::HTTP_NOT_FOUND || !$request->is('api/*')) {
                return null;
            }

            return response()->json(['message' => __('errors.not_found')], Response::HTTP_NOT_FOUND);
        });

        $this->reportable(static function (QueryException $exception): bool {
            ClinicalStorageException::fromQueryException($exception, 'unhandledQuery');

            return false;
        });

        // A clinical storage failure has its own message; any other database error may come from any module, so it gets the general one
        $this->renderable(function (QueryException|ClinicalStorageException $exception, Request $request): Response {
            $message = $exception instanceof ClinicalStorageException
                ? $exception->getMessage() : __('messages.database_error');

            return $this->shouldReturnJson($request, $exception)
                ? response()->json(['message' => $message], 503)
                : response($message, 503)->header('Content-Type', 'text/plain; charset=UTF-8');
        });
    }
}
