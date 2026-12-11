<?php

use App\Dominios\Riesgos\Enums\TipoConsultaBuro;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\ConsultaBuro;
use App\Dominios\Riesgos\Servicios\AlmacenReporteBuro;
use App\Dominios\Riesgos\Servicios\ServicioConsultasBuro;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Soporte/ayudantes.php';

/*
 * Consultas a buró con el simulador determinista (sin proveedores reales).
 * Valores esperados para CURP PELJ900101HDFRPN09 calculados de forma independiente con la regla
 * documentada (SHA-256 en Python, ver docs/riesgos.md): score 593, MOP 04 (89 días), 4 cuentas,
 * saldo 97580.00, 0 consultas en 6 meses, sin hit PLD. GOMA800202MDFRRR01 ⇒ sin hit.
 */
beforeEach(function () {
    Storage::fake('local');
    $this->empresa = riesgosEmpresa();
    $this->config = configurarSimulador();
    $this->persona = personaRiesgo();
    $this->usuario = User::factory()->create();
    $this->servicio = app(ServicioConsultasBuro::class);
});

function errorRiesgos(Closure $f): ErrorRiesgos
{
    try {
        $f();
    } catch (ErrorRiesgos $e) {
        return $e;
    }
    throw new RuntimeException('Se esperaba ErrorRiesgos');
}

it('consulta con el simulador y guarda el resumen normalizado esperado', function () {
    $c = consentimientoBuro($this->persona);
    $r = $this->servicio->consultar($this->persona, $c->id, TipoConsultaBuro::InformeCompleto, $this->usuario);

    $q = $r->consulta->fresh();
    expect($r->reutilizada)->toBeFalse()
        ->and($q->estado->value)->toBe('exitosa')
        ->and($q->score)->toBe(593)
        ->and($q->mop_maximo)->toBe('04')
        ->and($q->peor_atraso_dias)->toBe(89)
        ->and($q->num_cuentas_abiertas)->toBe(4)
        ->and((string) $q->saldo_total)->toBe('97580.00')
        ->and($q->consultas_6m)->toBe(0)
        ->and($q->hit_pld)->toBeFalse()
        ->and($q->folio_proveedor)->toBe('SIM-87A9BB3243FB')
        ->and((string) $q->costo)->toBe('35.50')
        ->and($q->folio)->toStartWith('BUR')
        ->and(DB::table('eventos_outbox')->where('tipo', 'riesgos.consulta_buro_realizada')->count())->toBe(1)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'riesgos.consulta.realizada')->count())->toBe(1);
});

it('el simulador es determinista: misma persona, mismo resultado incluso en otra empresa', function () {
    $a = $this->servicio->consultar($this->persona, consentimientoBuro($this->persona)->id, TipoConsultaBuro::Prospector, $this->usuario, forzar: true)->consulta;
    $b = $this->servicio->consultar($this->persona, consentimientoBuro($this->persona)->id, TipoConsultaBuro::Prospector, $this->usuario, forzar: true)->consulta;

    riesgosEmpresa();
    configurarSimulador();
    $otra = personaRiesgo();
    $c = $this->servicio->consultar($otra, consentimientoBuro($otra)->id, TipoConsultaBuro::Prospector, $this->usuario)->consulta;

    expect($b->id)->not->toBe($a->id)
        ->and([$a->score, $a->mop_maximo, (string) $a->saldo_total])->toBe([$b->score, $b->mop_maximo, (string) $b->saldo_total])
        ->and($c->score)->toBe(593);
});

it('una persona sin historial en el simulador queda sin_hit (sin costo de error)', function () {
    $p = personaRiesgo(['nombres' => 'Ana', 'curp' => 'GOMA800202MDFRRR01']);
    $q = $this->servicio->consultar($p, consentimientoBuro($p)->id, TipoConsultaBuro::InformeCompleto, $this->usuario)->consulta;

    expect($q->estado->value)->toBe('sin_hit')->and($q->score)->toBeNull();
});

it('rechaza la consulta sin consentimiento de buró válido (falla cerrado)', function () {
    $otro = personaRiesgo(['nombres' => 'Otro', 'curp' => 'HEMR750315HJCRRB02']);

    $deOtraPersona = errorRiesgos(fn () => $this->servicio->consultar($this->persona, consentimientoBuro($otro)->id, TipoConsultaBuro::Score, $this->usuario));
    $otroTipo = errorRiesgos(fn () => $this->servicio->consultar($this->persona, consentimientoBuro($this->persona, tipo: 'tratamiento_datos')->id, TipoConsultaBuro::Score, $this->usuario));
    $revocado = errorRiesgos(fn () => $this->servicio->consultar($this->persona, consentimientoBuro($this->persona, revocado: CarbonImmutable::now())->id, TipoConsultaBuro::Score, $this->usuario));

    expect($deOtraPersona->codigo)->toBe('riesgos.consentimiento_invalido')
        ->and($otroTipo->codigo)->toBe('riesgos.consentimiento_invalido')
        ->and($revocado->codigo)->toBe('riesgos.consentimiento_revocado')
        ->and(ConsultaBuro::count())->toBe(0);
});

it('rechaza un consentimiento vencido (más de 3 años) y uno otorgado después de la consulta', function () {
    $vencido = consentimientoBuro($this->persona, CarbonImmutable::now()->subDays(1096));
    $posterior = consentimientoBuro($this->persona, CarbonImmutable::now()->addMinutes(5));
    $justo = consentimientoBuro($this->persona, CarbonImmutable::now()->subDays(1094));

    expect(errorRiesgos(fn () => $this->servicio->consultar($this->persona, $vencido->id, TipoConsultaBuro::Score, $this->usuario))->codigo)->toBe('riesgos.consentimiento_vencido')
        ->and(errorRiesgos(fn () => $this->servicio->consultar($this->persona, $posterior->id, TipoConsultaBuro::Score, $this->usuario))->codigo)->toBe('riesgos.consentimiento_posterior')
        ->and($this->servicio->consultar($this->persona, $justo->id, TipoConsultaBuro::Score, $this->usuario)->consulta->estado->value)->toBe('exitosa');
});

it('reutiliza una consulta válida dentro de la ventana y vuelve a consultar fuera de ella o forzando', function () {
    $c = consentimientoBuro($this->persona);
    $primera = $this->servicio->consultar($this->persona, $c->id, TipoConsultaBuro::InformeCompleto, $this->usuario);
    $score = $this->servicio->consultar($this->persona, $c->id, TipoConsultaBuro::Score, $this->usuario);

    expect($score->reutilizada)->toBeTrue()
        ->and($score->consulta->id)->toBe($primera->consulta->id)
        ->and(ConsultaBuro::count())->toBe(1)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'riesgos.consulta.reutilizada')->count())->toBe(1);

    $forzada = $this->servicio->consultar($this->persona, $c->id, TipoConsultaBuro::InformeCompleto, $this->usuario, forzar: true);
    expect($forzada->reutilizada)->toBeFalse()->and($forzada->consulta->forzada)->toBeTrue()->and(ConsultaBuro::count())->toBe(2);

    $this->travel(31)->days();
    $nueva = $this->servicio->consultar($this->persona, $c->id, TipoConsultaBuro::InformeCompleto, $this->usuario);
    expect($nueva->reutilizada)->toBeFalse()->and(ConsultaBuro::count())->toBe(3);
});

it('un score previo no cubre un informe completo', function () {
    $c = consentimientoBuro($this->persona);
    $this->servicio->consultar($this->persona, $c->id, TipoConsultaBuro::Score, $this->usuario);
    $informe = $this->servicio->consultar($this->persona, $c->id, TipoConsultaBuro::InformeCompleto, $this->usuario);

    expect($informe->reutilizada)->toBeFalse()->and(ConsultaBuro::count())->toBe(2);
});

it('limita las consultas diarias de la empresa', function () {
    $this->config->forceFill(['limite_consultas_dia' => 2])->save();
    $c = consentimientoBuro($this->persona);
    $this->servicio->consultar($this->persona, $c->id, TipoConsultaBuro::Score, $this->usuario, forzar: true);
    $this->servicio->consultar($this->persona, $c->id, TipoConsultaBuro::Score, $this->usuario, forzar: true);

    $e = errorRiesgos(fn () => $this->servicio->consultar($this->persona, $c->id, TipoConsultaBuro::Score, $this->usuario, forzar: true));
    expect($e->codigo)->toBe('riesgos.limite_diario_excedido')->and($e->estado)->toBe(429)->and(ConsultaBuro::count())->toBe(2);

    $this->travel(1)->days();
    expect($this->servicio->consultar($this->persona, $c->id, TipoConsultaBuro::Score, $this->usuario, forzar: true)->consulta->exists)->toBeTrue();
});

it('guarda la respuesta cruda cifrada en almacenamiento con su sha256 y detecta alteraciones', function () {
    $q = $this->servicio->consultar($this->persona, consentimientoBuro($this->persona)->id, TipoConsultaBuro::InformeCompleto, $this->usuario)->consulta->fresh();
    $cifrado = Storage::disk('local')->get($q->reporte_ruta);
    $claro = Crypt::decryptString($cifrado);

    expect($q->reporte_ruta)->toStartWith('empresas/'.$this->empresa->uuid.'/buro/')
        ->and($cifrado)->not->toContain('"score"')->not->toContain('593')
        ->and(hash('sha256', $claro))->toBe($q->reporte_sha256)
        ->and(json_decode($claro, true)['score']['valor'])->toBe(593)
        ->and(app(AlmacenReporteBuro::class)->leer($q))->toBe($claro);

    // Ninguna columna JSON de la consulta contiene el reporte.
    expect(json_encode(DB::table('consultas_buro')->where('id', $q->id)->first()))->not->toContain('OTORGANTE SIMULADO');

    Storage::disk('local')->put($q->reporte_ruta, Crypt::encryptString($claro.' '));
    expect(errorRiesgos(fn () => app(AlmacenReporteBuro::class)->leer($q))->codigo)->toBe('riesgos.reporte_corrupto');
});

it('las consultas son inmutables', function () {
    $q = $this->servicio->consultar($this->persona, consentimientoBuro($this->persona)->id, TipoConsultaBuro::Score, $this->usuario)->consulta;

    expect(fn () => DB::table('consultas_buro')->where('id', $q->id)->update(['score' => 800]))->toThrow(QueryException::class);
});

it('una persona fusionada no se consulta', function () {
    $destino = personaRiesgo(['nombres' => 'Destino', 'curp' => 'HEMR750315HJCRRB02']);
    $c = consentimientoBuro($this->persona);
    DB::table('personas')->where('id', $this->persona->id)->update(['estado' => 'fusionada', 'fusionada_en' => now(), 'persona_destino_id' => $destino->id]);

    expect(errorRiesgos(fn () => $this->servicio->consultar($this->persona->fresh(), $c->id, TipoConsultaBuro::Score, $this->usuario))->codigo)->toBe('riesgos.persona_fusionada');
});
