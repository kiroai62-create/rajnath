<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * /api/v1 responses:
 * - Signed-in (bearer token) responses are private data: "Cache-Control: private, no-store", so neither the app's
 *   HTTP cache nor a proxy keeps them.
 * - Every JSON error carries {"error": {"code", "message"}}. The keys Laravel already sends ("message", and
 *   "errors" for validation) stay as they are, because the app reads "errors" for field messages.
 */
class ApiResponseEnvelope
{
    private const CODES = [400 => 'bad_request', 401 => 'unauthenticated', 402 => 'payment_required', 403 => 'forbidden', 404 => 'not_found',
        405 => 'method_not_allowed', 409 => 'conflict', 413 => 'too_large', 419 => 'session_expired', 422 => 'validation_failed', 429 => 'rate_limited'];

    private const MESSAGES = [401 => 'Please sign in again.', 403 => 'You cannot do this.', 404 => 'Not found.', 422 => 'Please check the details you entered.',
        429 => 'Too many attempts. Please wait a minute and try again.'];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->bearerToken() !== null) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }
        if ($response instanceof JsonResponse && $response->getStatusCode() >= 400) {
            $data = $response->getData(true);
            if (is_array($data) && ! (isset($data['error']) && is_array($data['error']))) {
                $status = $response->getStatusCode();
                $message = is_string($data['message'] ?? null) && $data['message'] !== '' && $status < 500 ? $data['message'] : null;
                if (isset($data['errors']) && is_array($data['errors'])) {
                    $first = collect($data['errors'])->flatten()->first();
                    $message = is_string($first) ? $first : $message;
                }
                $data['error'] = [
                    'code' => self::CODES[$status] ?? ($status >= 500 ? 'server_error' : 'error'),
                    'message' => $message ?? (self::MESSAGES[$status] ?? ($status >= 500 ? 'Our server had a problem. Please try again in a minute.' : 'Something went wrong. Please try again.')),
                ];
                $response->setData($data);
            }
        }

        return $response;
    }
}
