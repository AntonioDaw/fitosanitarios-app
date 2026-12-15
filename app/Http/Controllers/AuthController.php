<?php

namespace App\Http\Controllers;

use App\Http\Requests\LoginRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Tymon\JWTAuth\JWTGuard;

class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $credentials = $request->validated() + ['activo' => true];

        $guard = $this->jwt();
        if (! $token = $guard->attempt($credentials)) {
            return response()->json(['error' => 'Credenciales inválidas'], 401)
                ->header('Cache-Control', 'no-store');
        }

        return response()->json([
            'token' => $token,
            'id' => $guard->user()->id,
            'name' => $guard->user()->name,
            'role' => $guard->user()->role,
            'expires_at' => $guard->payload()->get('exp'),
        ])->header('Cache-Control', 'no-store');
    }

    /** Expone la identidad vigente y la expiración real del JWT, en segundos Unix. */
    public function me(): JsonResponse
    {
        $guard = $this->jwt();

        return response()->json([
            'id' => $guard->user()->id,
            'name' => $guard->user()->name,
            'role' => $guard->user()->role,
            'expires_at' => $guard->payload()->get('exp'),
        ])->header('Cache-Control', 'no-store');
    }

    public function logout(): JsonResponse
    {
        $this->jwt()->logout();

        return response()->json(['message' => 'Sesión cerrada']);
    }

    private function jwt(): JWTGuard
    {
        $guard = Auth::guard('api');
        if (! $guard instanceof JWTGuard) {
            throw new \LogicException('El guard de la API debe usar JWT.');
        }

        return $guard;
    }
}
