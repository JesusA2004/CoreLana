<?php

use App\Dominios\Creditos\Enums\EstadoTraspaso;
use App\Dominios\Creditos\Escuchas\AplicarRotacionRutas;
use App\Dominios\Creditos\Escuchas\MarcarCarteraPorBaja;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\TraspasoCartera;
use App\Dominios\Creditos\Servicios\ServicioCartera;
use App\Dominios\Creditos\Trabajos\EjecutarTraspasoCartera;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Nucleo\Outbox\EventoOutbox;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararCreditos($this);
    $this->creditos = [creditoActivo($this->c), creditoActivo($this->c), creditoActivo($this->c)];
    $this->origen = $this->c['usuario'];
    $this->destino = usuarioOriginacion($this->c['empresa']);
    $this->autoriza = usuarioOriginacion($this->c['empresa']);
});

function titularDe(int $creditoId): ?int
{
    $id = DB::table('asignaciones_cartera')->where('credito_id', $creditoId)->where('rol', 'titular')->whereNull('vigente_hasta')->value('usuario_id');

    return $id === null ? null : (int) $id;
}

it('asigna titular y promotor al crear el crédito', function () {
    foreach ($this->creditos as $credito) {
        expect(titularDe($credito->id))->toBe($this->origen->id);
        expect(DB::table('asignaciones_cartera')->where('credito_id', $credito->id)->where('rol', 'promotor')->count())->toBe(1);
    }
});

it('traspasa todos los créditos de un gestor en lotes con progreso y segregación', function () {
    $cartera = app(ServicioCartera::class);
    $t = $cartera->crearTraspaso(['criterio' => 'todos', 'origen_usuario_id' => $this->origen->id, 'destino_usuario_id' => $this->destino->id, 'motivo' => 'Reorganización de cartera'], $this->origen);
    expect($t->folio)->toStartWith('TRC-');
    $t = $cartera->validar($t, $this->origen);
    expect($t->total_creditos)->toBe(3)->and($t->estado)->toBe(EstadoTraspaso::Validado);

    // Nadie autoriza su propio traspaso (además, CHECK en BD).
    expect(fn () => $cartera->autorizar($t, $this->origen))->toThrow(AuthorizationException::class);
    expect(fn () => $cartera->ejecutar($t, $this->origen))->toThrow(ErrorCredito::class); // aún no autorizado
    $t = $cartera->autorizar($t, $this->autoriza);

    Queue::fake();
    $t = $cartera->ejecutar($t, $this->origen);
    Queue::assertPushedOn('operaciones', EjecutarTraspasoCartera::class);
    expect($t->estado)->toBe(EstadoTraspaso::Ejecutando);

    expect($cartera->procesarLote($t->id, 2))->toBe(1);
    expect(TraspasoCartera::query()->find($t->id)->procesados)->toBe(2);
    expect($cartera->procesarLote($t->id, 2))->toBe(0);
    $t->refresh();
    expect($t->estado)->toBe(EstadoTraspaso::Ejecutado)->and($t->procesados)->toBe(3)->and($t->omitidos)->toBe(0);
    foreach ($this->creditos as $credito) {
        expect(titularDe($credito->id))->toBe($this->destino->id);
    }
    // El historial conserva la asignación anterior cerrada.
    expect(DB::table('asignaciones_cartera')->where('usuario_id', $this->origen->id)->where('rol', 'titular')->whereNotNull('vigente_hasta')->count())->toBe(3);
    expect(DB::table('eventos_outbox')->where('tipo', 'creditos.cartera_traspasada')->count())->toBe(1);
});

it('traspasa por selección y por filtro de número de contrato ejecutando el job', function () {
    $cartera = app(ServicioCartera::class);
    $t = $cartera->crearTraspaso(['criterio' => 'seleccion', 'seleccion' => [$this->creditos[0]->id], 'destino_usuario_id' => $this->destino->id, 'motivo' => 'Cliente cambia de zona'], $this->origen);
    $t = $cartera->autorizar($cartera->validar($t, $this->origen), $this->autoriza);
    $cartera->ejecutar($t, $this->origen); // cola sync
    expect(TraspasoCartera::query()->find($t->id)->estado)->toBe(EstadoTraspaso::Ejecutado);
    expect(titularDe($this->creditos[0]->id))->toBe($this->destino->id)->and(titularDe($this->creditos[1]->id))->toBe($this->origen->id);

    $f = $cartera->crearTraspaso(['criterio' => 'filtro', 'filtro' => ['numero_contrato' => $this->creditos[2]->numero_contrato], 'destino_usuario_id' => $this->destino->id, 'motivo' => 'Filtro por contrato'], $this->origen);
    $f = $cartera->validar($f, $this->origen);
    expect($f->total_creditos)->toBe(1);
    $cartera->ejecutar($cartera->autorizar($f, $this->autoriza), $this->origen);
    expect(titularDe($this->creditos[2]->id))->toBe($this->destino->id);

    // Un crédito no puede estar pendiente en dos traspasos a la vez.
    $a = $cartera->validar($cartera->crearTraspaso(['criterio' => 'seleccion', 'seleccion' => [$this->creditos[1]->id], 'destino_usuario_id' => $this->destino->id, 'motivo' => 'Primero'], $this->origen), $this->origen);
    $b = $cartera->crearTraspaso(['criterio' => 'seleccion', 'seleccion' => [$this->creditos[1]->id], 'destino_usuario_id' => $this->autoriza->id, 'motivo' => 'Segundo'], $this->origen);
    expect($a->total_creditos)->toBe(1)->and(fn () => $cartera->validar($b, $this->origen))->toThrow(ErrorCredito::class);
});

it('busca por nombre con similitud (trigram) en el filtro', function () {
    $nombre = DB::table('personas')->where('id', $this->creditos[1]->persona_id)->value('nombre_completo');
    $cartera = app(ServicioCartera::class);
    $f = $cartera->crearTraspaso(['criterio' => 'filtro', 'filtro' => ['nombre' => mb_strtoupper((string) $nombre)], 'destino_usuario_id' => $this->destino->id, 'motivo' => 'Por nombre'], $this->origen);
    $f = $cartera->validar($f, $this->origen);
    expect(DB::table('detalle_traspaso_cartera')->where('traspaso_id', $f->id)->pluck('credito_id')->all())->toContain($this->creditos[1]->id);
});

it('marca la cartera como pendiente de traspaso cuando el colaborador es dado de baja', function () {
    $evento = new EventoOutbox((string) Str::uuid7(), $this->c['empresa']->id, 'personas.colaborador_dado_de_baja', 'colaborador', 1,
        ['colaborador_uuid' => (string) Str::uuid7(), 'persona_uuid' => (string) Str::uuid7(), 'usuario_id' => $this->origen->id, 'fecha_baja' => '2026-03-01', 'origen' => 'people'], null);
    app(MarcarCarteraPorBaja::class)->handle($evento);
    app(MarcarCarteraPorBaja::class)->handle($evento); // idempotente
    expect(DB::table('asignaciones_cartera')->where('usuario_id', $this->origen->id)->where('rol', 'titular')->whereNotNull('pendiente_traspaso_desde')->count())->toBe(3);
    expect(DB::table('eventos_outbox')->where('tipo', 'creditos.cartera_pendiente_traspaso')->count())->toBe(1);
});

it('mueve el titular de los créditos de una ruta al gestor entrante en la rotación', function () {
    $ruta = Ruta::factory()->create(['sucursal_id' => $this->c['sucursal']->id]);
    DB::table('creditos')->whereIn('id', [$this->creditos[0]->id, $this->creditos[1]->id])->update(['ruta_id' => $ruta->id]);
    $evento = new EventoOutbox((string) Str::uuid7(), $this->c['empresa']->id, 'rutas.rotacion_ejecutada', 'plan_rotacion_ruta', 1, [
        'version' => 1, 'plan_uuid' => (string) Str::uuid7(), 'folio' => 'ROT-00000001', 'fecha_efectiva' => '2026-03-01', 'cartera_sigue_a' => 'ruta',
        'movimientos' => [['orden' => 1, 'ruta_uuid' => $ruta->uuid, 'ruta_clave' => $ruta->clave, 'gestor_saliente_uuid' => $this->origen->uuid, 'gestor_entrante_uuid' => $this->destino->uuid]],
        'ciclos' => [],
    ], null);
    app(AplicarRotacionRutas::class)->handle($evento);
    expect(titularDe($this->creditos[0]->id))->toBe($this->destino->id)
        ->and(titularDe($this->creditos[1]->id))->toBe($this->destino->id)
        ->and(titularDe($this->creditos[2]->id))->toBe($this->origen->id);
});
