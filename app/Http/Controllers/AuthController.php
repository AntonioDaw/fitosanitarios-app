<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

class AuthController extends Controller
{
    // Login: recibe email y password, devuelve token + usuario
    public function login(Request $request)
    {
        try {
            $credentials = $request->only('email', 'password');

            $guard = Auth::guard('api');
            if (!$token = $guard->attempt($credentials)) {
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
        } catch (\Throwable $e) {
            Log::error('Error al autenticar un usuario.', ['code' => $e->getCode()]);

            return response()->json([
                'error' => 'Error interno del servidor',
            ], 500);
        }
    }


    /** Expone la identidad vigente y la expiración real del JWT, en segundos Unix. */
    public function me()
    {
        $guard = Auth::guard('api');

        return response()->json([
            'id' => $guard->user()->id,
            'name' => $guard->user()->name,
            'role' => $guard->user()->role,
            'expires_at' => $guard->payload()->get('exp'),
        ])->header('Cache-Control', 'no-store');
    }

    public function logout()
    {
        Auth::guard('api')->logout();
        return response()->json(['message' => 'Sesión cerrada']);
    }
}

