<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Support\Facades\Auth;

class CheckRole
{
    /**
     * Handle an incoming request.
     *
     * @param  \Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ...$roles): Response
    {
        // Cek apakah user sudah login
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        // Cek apakah user memiliki role yang sesuai dengan rute
        if (!in_array(Auth::user()->role, $roles)) {
            // Jika role tidak sesuai, alihkan ke dashboard role masing-masing secara aman
            if (Auth::user()->role === 'umpeg') {
                return redirect()->route('umpeg.dashboard');
            }

            if (Auth::user()->role === 'peminjam') {
                return redirect()->route('peminjam.dashboard');
            }

            abort(403, 'Anda tidak memiliki akses ke halaman ini.');
        }

        return $next($request);
    }
}