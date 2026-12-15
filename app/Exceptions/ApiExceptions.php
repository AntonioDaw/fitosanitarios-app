<?php

namespace App\Exceptions;

use Illuminate\Database\QueryException;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Throwable;

class ApiExceptions
{
    public static function configure(Exceptions $exceptions): void
    {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => self::matches($request) || $request->expectsJson()
        );

        $exceptions->render(function (NotFoundHttpException $exception, Request $request) {
            if (self::matches($request)) {
                return response()->json(['message' => 'Recurso no encontrado.'], 404);
            }
        });

        $exceptions->render(function (MethodNotAllowedHttpException $exception, Request $request) {
            if (self::matches($request)) {
                return response()->json(['message' => 'Método no permitido.'], 405, $exception->getHeaders());
            }
        });

        $exceptions->report(function (Throwable $exception) {
            $request = request();
            if (! self::matches($request)) {
                return;
            }

            self::logFailure($request, $exception);

            // El registro por defecto incluye el mensaje y la traza, con posibles parámetros SQL.
            return false;
        });

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            $status = $response->getStatusCode();
            if (! self::matches($request) || $status < 500) {
                return $response;
            }

            self::logFailure($request, $exception);

            $body = match (true) {
                $request->is('api/login') && $request->isMethod('POST') => [
                    'error' => 'Error interno del servidor',
                ],
                $request->is('api/unidadproductos/lote') && $request->isMethod('POST') => [
                    'message' => 'Error al registrar las unidades.',
                    'error' => 'Error interno del servidor',
                ],
                $request->is('api/usuarios', 'api/usuarios/*')
                    && ($request->isMethod('POST') || $request->isMethod('PUT')) => [
                        'message' => 'No se pudo guardar el usuario.',
                    ],
                default => ['message' => 'Error interno del servidor'],
            };

            $safeResponse = response()->json($body, $status, [
                'Cache-Control' => 'no-store',
                'X-Error-Id' => $request->attributes->get('api_error_id'),
            ]);

            $retryAfter = $response->headers->get('Retry-After');
            if ($retryAfter !== null) {
                $safeResponse->headers->set('Retry-After', $retryAfter);
            }

            return $safeResponse;
        });
    }

    private static function matches(Request $request): bool
    {
        return $request->is('api', 'api/*');
    }

    /** Registra una sola incidencia por petición con contexto estructurado y sin datos del cliente. */
    private static function logFailure(Request $request, Throwable $exception): void
    {
        if ($request->attributes->has('api_error_id')) {
            return;
        }

        $id = (string) Str::uuid();
        $request->attributes->set('api_error_id', $id);
        $context = [
            'error_id' => $id,
            'method' => $request->method(),
            'route' => $request->route()?->uri(),
            'exception' => $exception::class,
        ];

        if ($exception instanceof QueryException) {
            $sqlState = $exception->errorInfo[0] ?? null;
            $driverCode = $exception->errorInfo[1] ?? null;
            if (is_string($sqlState) && preg_match('/^[A-Z0-9]{5}$/D', $sqlState)) {
                $context['sqlstate'] = $sqlState;
            }
            if (is_int($driverCode)) {
                $context['driver_code'] = $driverCode;
            }
        }

        Log::error('Fallo de la API.', $context);
    }
}
