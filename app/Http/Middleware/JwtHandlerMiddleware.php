<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JWTAuth;
use Tymon\JWTAuth\Exceptions\JWTException;

class JwtHandlerMiddleware
{
    /**
     * Auth web service antrean online (Mobile JKN/BPJS) via header x-token.
     *
     * dr. Yoga 2026-11-29: token tidak valid (mis. pengecekan rutin BPJS dgn
     * x-token dummy tiap jam) tidak lagi dicatat ERROR "Could not decode token".
     * Dibalas JSON format BPJS (metadata.code 201) + log warning. Status HTTP
     * tetap 401 seperti sebelumnya.
     */
    public function handle(Request $request, Closure $next)
    {
        $request->headers->set('Authorization', 'Bearer ' . $request->header('x-token'));
        try {
            $user = JWTAuth::parseToken()->authenticate();
        } catch (JWTException $e) {
            return $this->tolak($request, $e);
        }
        if (!$user) {
            return $this->tolak($request, null);
        }
        return $next($request);
    }

    private function tolak(Request $request, ?\Throwable $e)
    {
        Log::warning('JWT_TOKEN_TIDAK_VALID', [
            'path'  => $request->path(),
            'ip'    => $request->ip(),
            'error' => $e ? class_basename($e) . ': ' . $e->getMessage() : 'user tidak ditemukan',
        ]);
        return response()->json([
            'metadata' => [
                'message' => 'Token tidak valid',
                'code'    => 201,
            ],
        ], 401);
    }
}
