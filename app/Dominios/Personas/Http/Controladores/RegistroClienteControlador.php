<?php

namespace App\Dominios\Personas\Http\Controladores;

use App\Dominios\Personas\Servicios\RegistroClienteApp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;

/**
 * Endpoints PÚBLICOS (sin sesión) del registro en la app del cliente por QR.
 * Protegidos por: token de un solo uso (solo hash en BD), límite de tasa por IP,
 * segundo factor (fecha de nacimiento) con contador de intentos y auditoría.
 */
final class RegistroClienteControlador extends Controller
{
    public function validar(Request $request, RegistroClienteApp $registro): JsonResponse
    {
        $datos = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'empresa_uuid' => ['required', 'uuid'],
        ]);

        return response()->json(['data' => $registro->validar($datos['token'], $datos['empresa_uuid'])])
            ->header('Cache-Control', 'no-store');
    }

    public function completar(Request $request, RegistroClienteApp $registro): JsonResponse
    {
        $datos = $request->validate([
            'token' => ['required', 'string', 'size:64'],
            'empresa_uuid' => ['required', 'uuid'],
            'correo' => ['required', 'email', 'max:255'],
            'password' => ['required', 'string', 'min:10', 'max:200', 'confirmed'],
            'fecha_nacimiento' => ['required', 'date_format:Y-m-d'],
            'dispositivo' => ['required', 'array'],
            'dispositivo.id' => ['required', 'string', 'max:120'],
            'dispositivo.plataforma' => ['nullable', 'in:android,ios'],
            'dispositivo.modelo' => ['nullable', 'string', 'max:120'],
        ]);

        $r = $registro->completar(
            $datos['token'],
            $datos['empresa_uuid'],
            $datos['correo'],
            $datos['password'],
            $datos['fecha_nacimiento'],
            $datos['dispositivo'],
        );

        return response()->json(['data' => [
            'registrado' => true,
            'persona_uuid' => $r['persona_uuid'],
            'repetida' => $r['repetida'],
        ]], $r['repetida'] ? 200 : 201)->header('Cache-Control', 'no-store');
    }
}
