<?php

namespace ESolution\WhatsApp\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Verifies Meta's X-Hub-Signature-256 (HMAC-SHA256 of the raw body keyed with the App Secret).
 * Fails closed when no app secret is configured.
 */
class VerifyWebhookSignature
{
    public function handle(Request $request, Closure $next)
    {
        $secret = (string) config('whatsapp.app_secret');
        $given = (string) $request->header('X-Hub-Signature-256', '');
        $expected = 'sha256=' . hash_hmac('sha256', $request->getContent(), $secret);

        if ($secret === '' || !hash_equals($expected, $given)) {
            return response()->json(['message' => 'Invalid signature'], 401);
        }

        return $next($request);
    }
}
