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

        $isAdminOnly = $user && (
            in_array($role, ['admin', 'super-admin', 'staff'], true)
            || ($role === '' && method_exists($user, 'isAdmin') && $user->isAdmin())
        );

        if (! $user || $isAdminOnly) {
            return response()->json([
                'success' => false,
                'error_code' => 'CUSTOMER_ROLE_REQUIRED',
                'message' => 'Akses ditolak. Endpoint ini khusus untuk akun Customer.',
            ], 403);
        }

        // Dual-mode: akun aplikasi ('customer', 'courier', 'both', 'user', atau default kosong)
        // dapat memakai dompet Customer pribadinya (wallet_type = 'customer'), tetap terisolasi
        // penuh dari dompet pendapatan Kurir (wallet_type = 'courier').
        if (! in_array($role, ['customer', 'courier', 'both', 'user', ''], true)) {
            return response()->json([
                'success' => false,
                'error_code' => 'CUSTOMER_ROLE_REQUIRED',
                'message' => 'Akses ditolak. Endpoint ini khusus untuk akun Customer.',
            ], 403);
        }

        return $next($request);
    }
}
