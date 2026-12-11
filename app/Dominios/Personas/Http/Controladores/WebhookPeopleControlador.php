<?php

namespace App\Dominios\Personas\Http\Controladores;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Personas\Integraciones\People\SincronizadorColaboradores;
use App\Nucleo\Outbox\ProcesadorIdempotente;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Str;

/**
 * Webhook de People (POST /api/v1/integraciones/people/webhook/{empresa_uuid}).
 *
 * Formato del emisor de avisos de People (hoy solo dirigido a Inventario; para CoreLana
 * People debe registrar este destino):
 *   Cabeceras  X-People-Evento, X-People-Timestamp (unix), X-People-Firma: sha256=<hex>
 *   Firma      HMAC-SHA256("{timestamp}.{cuerpo crudo}", PEOPLE_WEBHOOK_SECRETO)
 *   Cuerpo     {evento, id_evento (uuid), colaborador_id, ocurrido_en}
 *   Eventos    colaborador.baja | colaborador.reactivado | colaborador.actualizado
 *
 * Idempotente por id_evento (eventos_procesados). El webhook solo dispara la relectura
 * del colaborador desde la API (fuente de verdad); no confía en el cuerpo.
 */
final class WebhookPeopleControlador extends Controller
{
    private const EVENTOS = ['colaborador.baja', 'colaborador.reactivado', 'colaborador.actualizado'];

    public function __invoke(Request $request, string $empresa, SincronizadorColaboradores $sincronizador, ContextoEmpresa $contexto): JsonResponse
    {
        $secreto = (string) config('services.people.webhook_secreto');
        abort_if($secreto === '', 503, 'Webhook de People no configurado.');

        $timestamp = (string) $request->header('X-People-Timestamp', '');
        $firma = (string) $request->header('X-People-Firma', '');
        $esperada = 'sha256='.hash_hmac('sha256', $timestamp.'.'.$request->getContent(), $secreto);
        $tolerancia = (int) config('services.people.webhook_tolerancia_segundos', 300);

        abort_unless(ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= $tolerancia, 401, 'Firma inválida.');
        abort_unless(hash_equals($esperada, $firma), 401, 'Firma inválida.');

        $datos = $request->validate([
            'evento' => ['required', 'string'],
            'id_evento' => ['required', 'uuid'],
            'colaborador_id' => ['required', 'integer', 'min:1'],
        ]);

        $empresaId = Str::isUuid($empresa) ? Empresa::query()->where('uuid', $empresa)->value('id') : null;
        abort_if($empresaId === null, 404);

        if (! in_array($datos['evento'], self::EVENTOS, true)) {
            return response()->json(['data' => ['procesado' => false, 'motivo' => 'evento_ignorado']]);
        }

        $procesado = $contexto->ejecutarEn((int) $empresaId, fn () => ProcesadorIdempotente::unaVez(
            'personas.webhook_people',
            $datos['id_evento'],
            function () use ($sincronizador, $datos) {
                $sincronizador->sincronizarColaborador((int) $datos['colaborador_id']);
            },
        ));

        return response()->json(['data' => ['procesado' => $procesado, 'repetido' => ! $procesado]]);
    }
}
