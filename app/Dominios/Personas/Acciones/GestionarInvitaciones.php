<?php

namespace App\Dominios\Personas\Acciones;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Contratos\ConsultaCreditosCliente;
use App\Dominios\Personas\Datos\InvitacionEmitida;
use App\Dominios\Personas\Enums\OperacionBloqueo;
use App\Dominios\Personas\Excepciones\ReglaNegocioPersonas;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\InvitacionRegistro;
use App\Dominios\Personas\Servicios\VerificadorBloqueos;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Emisión y revocación de invitaciones QR para registro en la app del cliente.
 * Solo clientes oficiales con crédito vigente; no existe auto-registro abierto.
 * El token en claro se devuelve UNA vez (en el QR) y solo se guarda su SHA-256.
 */
final class GestionarInvitaciones
{
    private const ALFABETO_CODIGO = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly ConsultaCreditosCliente $creditos,
        private readonly VerificadorBloqueos $bloqueos,
        private readonly Auditoria $auditoria,
    ) {}

    public function emitir(Cliente $cliente, User $emisor): InvitacionEmitida
    {
        $persona = $cliente->persona;
        if ($persona->estaFusionada()) {
            throw new ReglaNegocioPersonas('La persona del cliente fue fusionada.');
        }
        if (! $this->creditos->tieneCreditoVigente($cliente->id)) {
            throw new ReglaNegocioPersonas('Solo se invita a clientes con un crédito vigente (activo o desembolsado).');
        }
        if ($this->bloqueos->verificar($persona->id, OperacionBloqueo::RegistroApp->value) !== []) {
            throw new ReglaNegocioPersonas('La persona tiene un bloqueo vigente.');
        }
        if (User::query()->where('persona_id', $persona->id)->where('tipo_usuario', 'cliente')->exists()) {
            throw new ReglaNegocioPersonas('El cliente ya está registrado en la app.', 409);
        }

        for ($intento = 0; $intento < 5; $intento++) {
            try {
                return DB::transaction(function () use ($cliente, $emisor) {
                    // Una sola invitación vigente por cliente: las anteriores se revocan.
                    InvitacionRegistro::query()
                        ->where('cliente_id', $cliente->id)
                        ->whereNull('usado_en')->whereNull('revocado_en')
                        ->update(['revocado_en' => Carbon::now(), 'revocado_por' => $emisor->id, 'motivo_revocacion' => 'Reemplazada por nueva invitación']);

                    $token = Str::random(64);
                    $invitacion = InvitacionRegistro::create([
                        'persona_id' => $cliente->persona_id,
                        'cliente_id' => $cliente->id,
                        'token_hash' => InvitacionRegistro::hashToken($token),
                        'codigo_corto' => $this->codigoCorto(),
                        'emitido_por' => $emisor->id,
                        'expira_en' => Carbon::now()->addHours((int) config('personas.invitaciones.horas_vigencia', 72)),
                    ]);

                    $this->auditoria->registrar('personas.invitacion.emitida', $invitacion, null, [
                        'cliente_uuid' => $cliente->uuid, 'expira_en' => $invitacion->expira_en->toIso8601String(),
                    ]);

                    $empresaUuid = (string) Empresa::query()->whereKey($cliente->empresa_id)->value('uuid');
                    $url = (string) config('personas.invitaciones.url_registro').'?'.http_build_query([
                        'token' => $token, 'empresa' => $empresaUuid, 'codigo' => $invitacion->codigo_corto,
                    ]);

                    return new InvitacionEmitida($invitacion, $token, $url, self::qrSvg($url));
                });
            } catch (UniqueConstraintViolationException) {
                // Colisión improbable de código corto: reintentar con otro.
            }
        }

        throw new ReglaNegocioPersonas('No fue posible generar la invitación; intente de nuevo.', 503);
    }

    public function revocar(InvitacionRegistro $invitacion, User $usuario, string $motivo): InvitacionRegistro
    {
        return DB::transaction(function () use ($invitacion, $usuario, $motivo) {
            /** @var InvitacionRegistro $fila */
            $fila = InvitacionRegistro::query()->whereKey($invitacion->id)->lockForUpdate()->firstOrFail();
            if ($fila->usado_en !== null || $fila->revocado_en !== null) {
                throw new ReglaNegocioPersonas('La invitación ya fue usada o revocada.', 409);
            }
            $fila->forceFill(['revocado_en' => Carbon::now(), 'revocado_por' => $usuario->id, 'motivo_revocacion' => $motivo])->save();
            $this->auditoria->registrar('personas.invitacion.revocada', $fila, null, ['motivo' => $motivo]);

            return $fila;
        });
    }

    public static function qrSvg(string $contenido): string
    {
        $writer = new Writer(new ImageRenderer(new RendererStyle(320, 2), new SvgImageBackEnd));

        return $writer->writeString($contenido);
    }

    private function codigoCorto(): string
    {
        $codigo = '';
        for ($i = 0; $i < 8; $i++) {
            $codigo .= self::ALFABETO_CODIGO[random_int(0, strlen(self::ALFABETO_CODIGO) - 1)];
        }

        return $codigo;
    }
}
