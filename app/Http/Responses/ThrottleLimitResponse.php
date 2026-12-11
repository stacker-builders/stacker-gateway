<?php

namespace App\Http\Responses;

use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class ThrottleLimitResponse
{
    public const MESSAGE = 'Muitas tentativas. Aguarde alguns minutos e tente novamente.';

    public static function make(ThrottleRequestsException $exception, Request $request): Response
    {
        $headers = self::rateLimitHeaders($exception);

        if (self::isInertia($request)) {
            return self::inertia($request, $headers);
        }

        if ($request->expectsJson() || $request->is('api/*') || $request->wantsJson()) {
            return self::json($headers);
        }

        return self::redirect($headers);
    }

    /**
     * @param  array<string, int|string>  $headers
     */
    private static function inertia(Request $request, array $headers): Response
    {
        $retryAfter = $headers['Retry-After'] ?? null;
        $retryAfter = is_numeric($retryAfter) ? (int) $retryAfter : null;

        // Sem este header o Inertia renderiza o HTML raiz (e o modal volta se a resposta não for JSON de página).
        if (trim((string) $request->headers->get('X-Inertia', '')) === '') {
            $request->headers->set('X-Inertia', 'true');
        }

        $response = Inertia::render('Errors/TooManyRequests', [
            'message' => self::MESSAGE,
            'retry_after' => $retryAfter,
        ])->toResponse($request);

        $response->setStatusCode(Response::HTTP_TOO_MANY_REQUESTS);
        $response->headers->set('X-Inertia', 'true');
        self::applyHeaders($response, $headers);

        return $response;
    }

    /**
     * @param  array<string, int|string>  $headers
     */
    private static function json(array $headers): JsonResponse
    {
        $response = response()->json([
            'message' => self::MESSAGE,
        ], Response::HTTP_TOO_MANY_REQUESTS);

        self::applyHeaders($response, $headers);

        return $response;
    }

    /**
     * Formulário HTML clássico: volta para a página com flash.
     * O 429 fica nas respostas Inertia e JSON, que o cliente lê direto.
     *
     * @param  array<string, int|string>  $headers
     */
    private static function redirect(array $headers): RedirectResponse
    {
        $response = redirect()->back()->with('error', self::MESSAGE);
        self::applyHeaders($response, $headers);

        return $response;
    }

    private static function isInertia(Request $request): bool
    {
        $marker = strtolower(trim((string) $request->headers->get('X-Inertia', '')));
        if ($marker !== '' && $marker !== 'false' && $marker !== '0') {
            return true;
        }

        if (trim((string) $request->headers->get('X-Inertia-Version', '')) !== '') {
            return true;
        }

        $accept = strtolower((string) $request->headers->get('Accept', ''));

        return $request->headers->get('X-Requested-With') === 'XMLHttpRequest'
            && str_contains($accept, 'text/html')
            && str_contains($accept, 'application/xhtml+xml')
            && ! $request->wantsJson();
    }

    /**
     * @return array<string, int|string>
     */
    private static function rateLimitHeaders(ThrottleRequestsException $exception): array
    {
        $headers = [];
        foreach ($exception->getHeaders() as $name => $value) {
            if (! is_string($name) || $name === '') {
                continue;
            }
            if (is_array($value)) {
                $value = $value[0] ?? null;
            }
            if ($value === null || $value === '') {
                continue;
            }
            $headers[$name] = is_numeric($value) ? (string) (int) $value : (string) $value;
        }

        return $headers;
    }

    /**
     * @param  array<string, int|string>  $headers
     */
    private static function applyHeaders(Response $response, array $headers): void
    {
        foreach ($headers as $name => $value) {
            $response->headers->set($name, (string) $value);
        }
    }
}
