<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureCustomerRole
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $role = strtolower(trim((string) ($user?->role ?? '')));

        if (! $user || $role !== 'customer') {
            return response()->json([
                'success' => false,
                'error_code' => 'CUSTOMER_ROLE_REQUIRED',
                'message' => 'Akses ditolak. Endpoint ini khusus untuk akun Customer.',
            ], 403);
        }

        return $next($request);
    }
}
