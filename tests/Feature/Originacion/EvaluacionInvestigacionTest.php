<?php

use App\Dominios\Originacion\Acciones\CancelarSolicitud;
use App\Dominios\Originacion\Acciones\ConcluirInvestigacion;
use App\Dominios\Originacion\Acciones\EnviarARevision;
use App\Dominios\Originacion\Acciones\EvaluarSolicitud;
use App\Dominios\Originacion\Acciones\ExpirarSolicitudes;
use App\Dominios\Originacion\Acciones\GenerarContrato;
use App\Dominios\Originacion\Acciones\GestionarReglasEvaluacion;
use App\Dominios\Originacion\Acciones\GestionarVisitas;
use App\Dominios\Originacion\Acciones\RegistrarEstudioSocioeconomico;
use App\Dominios\Originacion\Acciones\ValidarMesaControl;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\Contrato;
use App\Dominios\Originacion\Modelos\EvaluacionCrediticia;
use App\Dominios\Originacion\Modelos\ReglaEvaluacion;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Personas\Modelos\Consentimiento;
use App\Dominios\Personas\Modelos\Domicilio;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->ctx = prepararOriginacion($this);
    [$this->producto, $this->version] = productoOriginacion($this->ctx['usuario']);
    $this->cliente = clienteOriginacion($this->ctx['sucursal']);
});

function hastaInvestigacion(SolicitudCredito $s, User $u): void
{
    app(EnviarARevision::class)->ejecutar($s, $u);
    app(ValidarMesaControl::class)->ejecutar($s, $u);
}

it('visita con geolocalización calcula la distancia PostGIS al domicilio declarado', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    hastaInvestigacion($s, $c['usuario']);

    $consentimiento = Consentimiento::query()->create([
        'persona_id' => $s->persona_id, 'tipo' => 'geolocalizacion', 'version_texto' => 'v1', 'hash_texto' => hash('sha256', 'texto'),
        'medio' => 'app', 'otorgado_en' => now(),
    ]);
    $domicilio = Domicilio::query()->create(['persona_id' => $s->persona_id, 'tipo' => 'particular', 'calle' => 'Av. Juárez']);
    // Zócalo CDMX.
    DB::update("UPDATE domicilios SET ubicacion = ST_SetSRID(ST_MakePoint(-99.1332, 19.4326), 4326)::geography, origen_ubicacion = 'captura_manual', consentimiento_id = ? WHERE id = ?", [$consentimiento->id, $domicilio->id]);

    $visitas = app(GestionarVisitas::class);
    $visita = $visitas->programar($s, ['tipo' => 'domicilio', 'programada_para' => now()->addDay()->toIso8601String(), 'investigador_usuario_id' => $c['usuario']->id, 'domicilio_id' => $domicilio->id], $c['usuario']);

    // Concluir con visita pendiente no procede.
    expect(fn () => app(ConcluirInvestigacion::class)->ejecutar($s, $c['usuario']))->toThrow(ErrorOriginacion::class);

    // ~0.001° de latitud al norte ≈ 110.6 m.
    $visita = $visitas->registrarResultado($visita, [
        'resultado' => 'positiva', 'latitud' => '19.4336', 'longitud' => '-99.1332', 'precision_metros' => '8.00', 'origen_ubicacion' => 'gps_dispositivo',
        'evidencias' => [['tipo' => 'fotografia', 'ruta' => 'empresas/'.$c['empresa']->uuid.'/visitas/foto1.jpg', 'mime' => 'image/jpeg', 'tamano_bytes' => 2048, 'hash_sha256' => str_repeat('a', 64)]],
    ], $c['usuario']);

    $distancia = (float) (string) $visita->distancia_domicilio_metros;
    expect($distancia)->toBeGreaterThan(105.0)->toBeLessThan(115.0)
        ->and($visita->coordenadas())->toBe(['latitud' => '19.4336', 'longitud' => '-99.1332']);

    // Evidencia fuera de la carpeta de la empresa → 422.
    $otra = $visitas->programar($s, ['tipo' => 'negocio', 'programada_para' => now()->addDay()->toIso8601String(), 'investigador_usuario_id' => $c['usuario']->id], $c['usuario']);
    expect(fn () => $visitas->registrarResultado($otra, ['resultado' => 'positiva', 'evidencias' => [['tipo' => 'fotografia', 'ruta' => 'otra/foto.jpg', 'mime' => 'image/jpeg', 'tamano_bytes' => 1, 'hash_sha256' => str_repeat('b', 64)]]], $c['usuario']))
        ->toThrow(ErrorOriginacion::class);
    $visitas->cancelar($otra, $c['usuario'], 'Negocio cerrado');

    app(ConcluirInvestigacion::class)->ejecutar($s, $c['usuario']);
    expect($s->fresh()->estado)->toBe(EstadoSolicitud::EnAnalisis);
});

it('evalúa capacidad de pago con la cuota del Motor y aplica reglas versionadas como sugerencia', function () {
    $c = $this->ctx;
    $reglas = app(GestionarReglasEvaluacion::class);
    $reglas->guardarParametros(['ratio_maximo_cuota_ingreso' => '0.30', 'puntaje_minimo_sugerir_aprobar' => 10], $c['usuario']);
    $reglas->publicar(['clave' => 'ratio_bajo', 'nombre' => 'Ratio cuota/ingreso bajo', 'variable' => 'ratio_cuota_ingreso', 'operador' => 'lte', 'valor' => '0.20', 'puntaje' => 10], $c['usuario']);
    $v2 = $reglas->publicar(['clave' => 'ratio_bajo', 'nombre' => 'Ratio cuota/ingreso bajo v2', 'variable' => 'ratio_cuota_ingreso', 'operador' => 'lte', 'valor' => '0.15', 'puntaje' => 15], $c['usuario']);
    $reglas->publicar(['clave' => 'visita_negativa', 'nombre' => 'Visita negativa', 'variable' => 'visitas_negativas', 'operador' => 'gt', 'valor' => '0', 'decision_sugerida' => 'rechazar'], $c['usuario']);
    expect(ReglaEvaluacion::query()->where('clave', 'ratio_bajo')->where('activa', true)->value('version'))->toBe(2);

    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    hastaInvestigacion($s, $c['usuario']);
    app(RegistrarEstudioSocioeconomico::class)->ejecutar($s, [
        'ingreso_principal_mensual' => '12000.00', 'otros_ingresos_mensuales' => '0.00', 'gastos_familiares_mensuales' => '4000.00',
        'renta_vivienda_mensual' => '0.00', 'pagos_deudas_mensuales' => '1000.00', 'otros_egresos_mensuales' => '0.00', 'fuente_ingresos' => 'empleo',
    ], $c['usuario']);
    $visitas = app(GestionarVisitas::class);
    $visita = $visitas->programar($s, ['tipo' => 'domicilio', 'programada_para' => now()->toIso8601String(), 'investigador_usuario_id' => $c['usuario']->id], $c['usuario']);
    $visitas->registrarResultado($visita, ['resultado' => 'positiva'], $c['usuario']);
    app(ConcluirInvestigacion::class)->ejecutar($s, $c['usuario']);

    $e = app(EvaluarSolicitud::class)->ejecutar($s, $c['usuario']);
    $e->load('resultadosReglas');
    // Disponible = 12,000 − 4,000 − 1,000 = 7,000; cuota mensual 888.49 (Motor) → ratio 0.126927…
    expect((string) $e->cuota_periodica)->toBe('888.49')
        ->and((string) $e->ingreso_disponible_mensual)->toBe('7000.00')
        ->and((string) $e->capacidad_pago_mensual)->toBe('2100.00')
        ->and($e->cumple_capacidad)->toBeTrue()
        ->and($e->puntaje_total)->toBe(15)
        ->and($e->decision_sugerida->value)->toBe('aprobar')
        ->and($e->resultadosReglas->firstWhere('clave', 'ratio_bajo')->version)->toBe($v2->version)
        ->and($e->consulta_buro_id)->toBeNull();

    // La sugerencia no cambia el estado; reevaluar crea la evaluación 2 (inmutable la 1).
    expect($s->fresh()->estado)->toBe(EstadoSolicitud::EnAnalisis);
    app(EvaluarSolicitud::class)->ejecutar($s, $c['usuario']);
    expect(EvaluacionCrediticia::query()->where('solicitud_credito_id', $s->id)->pluck('numero')->all())->toBe([1, 2]);
    expect(fn () => DB::transaction(fn () => DB::update('UPDATE evaluaciones_crediticias SET puntaje_total = 99 WHERE id = ?', [$e->id])))
        ->toThrow(QueryException::class);
});

it('cancelar retira la solicitud y cancela el contrato; expirar cierra las inactivas', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);
    aprobarConNuevo($s, $c['empresa']);
    $contrato = app(GenerarContrato::class)->ejecutar($s, $c['usuario']);

    app(CancelarSolicitud::class)->ejecutar($s, $c['usuario'], 'El cliente desistió del crédito');
    expect($s->fresh()->estado)->toBe(EstadoSolicitud::Cancelada)
        ->and(Contrato::query()->findOrFail($contrato->id)->estado->value)->toBe('cancelado');

    $vieja = capturar(clienteOriginacion($c['sucursal']), $this->producto, $c['sucursal'], $c['usuario']);
    $this->travel(61)->days();
    $reciente = capturar(clienteOriginacion($c['sucursal']), $this->producto, $c['sucursal'], $c['usuario'], ['fecha_desembolso_estimada' => now()->addDays(5)->format('Y-m-d')]);

    expect(app(ExpirarSolicitudes::class)->ejecutar(60))->toBe(1)
        ->and($vieja->fresh()->estado)->toBe(EstadoSolicitud::Expirada)
        ->and($reciente->fresh()->estado)->toBe(EstadoSolicitud::Captura);
});
