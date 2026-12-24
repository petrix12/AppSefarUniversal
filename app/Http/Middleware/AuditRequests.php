<?php

namespace App\Http\Middleware;

use App\Models\RequestAudit;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class AuditRequests
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $user = $request->user();
            $userId = $user?->getAuthIdentifier();

            if ($userId === null || $request->routeIs('crm.capture.public', 'crm.capture.submit', 'quotes.public.*', 'quick-payments.create', 'quick-payments.store', 'quick-payments.status', 'quick-payments.session', 'quick-payments.state', 'quick-payments.cancel', 'quick-payments.alias.*', 'banca-online.*')) {
                return $response;
            }

            RequestAudit::create([
                'user_id'          => $userId,
                'name'             => $user->name,
                'email'            => $user->email,
                'is_authenticated' => true,
                'method'           => $request->method(),
                'route_name'       => optional($request->route())->getName(),
                'url'              => $request->fullUrlWithoutQuery(['payment_intent_client_secret', 'client_secret', 'code', 'state', 'access_token', 'id_token']),
                'path'             => $request->path(),
                'ip_address'       => $request->ip(),
                'user_agent'       => $request->userAgent(),
                'visited_at'       => now(),
            ]);
        } catch (\Throwable $e) {
            // Evita romper la app por un fallo del auditor
            \Log::error('Error guardando auditoría de request', [
                'message' => $e->getMessage(),
            ]);
        }

        return $response;
    }
}
