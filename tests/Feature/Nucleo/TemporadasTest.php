<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Temporadas\ServicioTemporadas;
use App\Nucleo\Temporadas\Temporada;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/*
| Fechas esperadas calculadas a mano con un calendario (docs/temporadas.md):
| tercer domingo de junio 2026 = 21 jun; 2027 = 20 jun; 2025 = 15 jun; 2030 = 16 jun.
*/

function servicioTemporadas(): ServicioTemporadas
{
    return app(ServicioTemporadas::class);
}

function claveEn(string $fecha, ?int $empresaId = null): ?string
{
    return servicioTemporadas()->actual($empresaId, CarbonImmutable::parse($fecha.' 12:00', 'America/Mexico_City'))['clave'] ?? null;
}

beforeEach(function () {
    config(['temporadas.habilitadas' => true, 'temporadas.forzada' => null]);
});

it('elige la temporada por fecha, inclusive en ambos extremos', function () {
    expect(claveEn('2026-12-12'))->toBe('navidad')
        ->and(claveEn('2026-12-25'))->toBe('navidad')
        ->and(claveEn('2026-12-26'))->toBe('fin_de_ano')
        ->and(claveEn('2026-11-01'))->toBe('dia_de_muertos')
        ->and(claveEn('2026-09-16'))->toBe('fiestas_patrias')
        ->and(claveEn('2026-08-10'))->toBeNull();

    $navidad = servicioTemporadas()->actual(null, CarbonImmutable::parse('2026-12-18 09:00', 'America/Mexico_City'));
    expect($navidad)->toBe(['clave' => 'navidad', 'nombre' => 'Navidad', 'desde' => '2026-12-12', 'hasta' => '2026-12-25', 'vista_previa' => false]);
});

it('resuelve rangos que cruzan el año desde ambos lados', function () {
    config(['temporadas.temporadas.fin_de_ano' => ['desde' => '12-30', 'hasta' => '01-02', 'prioridad' => 70]]);

    $diciembre = servicioTemporadas()->actual(null, CarbonImmutable::parse('2026-12-31 10:00', 'America/Mexico_City'));
    $enero = servicioTemporadas()->actual(null, CarbonImmutable::parse('2027-01-02 10:00', 'America/Mexico_City'));

    expect($diciembre)->toMatchArray(['clave' => 'fin_de_ano', 'desde' => '2026-12-30', 'hasta' => '2027-01-02'])
        ->and($enero)->toMatchArray(['clave' => 'fin_de_ano', 'desde' => '2026-12-30', 'hasta' => '2027-01-02'])
        ->and(claveEn('2027-01-03'))->toBe('ano_nuevo');
});

it('en traslapes gana la prioridad mayor', function () {
    // 29 y 30 de abril: Día del Niño (60) le gana a Día del Trabajo (50); el 1 de mayo solo queda Trabajo.
    expect(claveEn('2026-04-29'))->toBe('dia_del_nino')
        ->and(claveEn('2026-04-30'))->toBe('dia_del_nino')
        ->and(claveEn('2026-05-01'))->toBe('dia_del_trabajo');
});

it('calcula el Día del Padre como el tercer domingo de junio con dos días previos', function () {
    $servicio = servicioTemporadas();

    expect($servicio->tercerDomingoDeJunio(2026)->toDateString())->toBe('2026-06-21')
        ->and($servicio->tercerDomingoDeJunio(2027)->toDateString())->toBe('2027-06-20')
        ->and($servicio->tercerDomingoDeJunio(2025)->toDateString())->toBe('2025-06-15')
        // 2030: el 1 de junio no es domingo y el primer domingo es el 2 → tercero el 16.
        ->and($servicio->tercerDomingoDeJunio(2030)->toDateString())->toBe('2030-06-16');

    // 2026: 19–21 jun es Día del Padre (gana a Verano el 21); el 22 ya es Verano.
    expect(claveEn('2026-06-18'))->toBeNull()
        ->and(claveEn('2026-06-19'))->toBe('dia_del_padre')
        ->and(claveEn('2026-06-21'))->toBe('dia_del_padre')
        ->and(claveEn('2026-06-22'))->toBe('verano');
});

it('evalúa la fecha en la zona horaria de la empresa', function () {
    $empresa = Empresa::factory()->create(['zona_horaria' => 'America/Tijuana']);
    // 12 dic 01:00 en CDMX = 11 dic 23:00 en Tijuana: aún no es Navidad allá.
    $instante = CarbonImmutable::parse('2026-12-12 01:00', 'America/Mexico_City');

    expect(servicioTemporadas()->actual(null, $instante)['clave'] ?? null)->toBe('navidad')
        ->and(servicioTemporadas()->actual($empresa->id, $instante))->toBeNull();
});

it('respeta la temporada forzada de plataforma y la de la empresa', function () {
    $empresa = Empresa::factory()->create();
    servicioTemporadas()->configurar($empresa->id, ['forzada' => 'dia_de_muertos']);

    expect(claveEn('2026-08-10', $empresa->id))->toBe('dia_de_muertos')
        ->and(claveEn('2026-08-10'))->toBeNull();

    config(['temporadas.forzada' => 'navidad']);
    expect(claveEn('2026-08-10', $empresa->id))->toBe('navidad')
        ->and(claveEn('2026-08-10'))->toBe('navidad');

    config(['temporadas.forzada' => 'no_existe']);
    expect(claveEn('2026-08-10'))->toBeNull();
});

it('se apaga por plataforma, por empresa o por temporada excluida', function () {
    $empresa = Empresa::factory()->create();
    $otra = Empresa::factory()->create();

    servicioTemporadas()->configurar($empresa->id, ['excluidas' => ['navidad']]);
    expect(claveEn('2026-12-18', $empresa->id))->toBeNull()
        ->and(claveEn('2026-12-26', $empresa->id))->toBe('fin_de_ano')
        ->and(claveEn('2026-12-18', $otra->id))->toBe('navidad');

    servicioTemporadas()->configurar($empresa->id, ['habilitadas' => false, 'excluidas' => []]);
    expect(claveEn('2026-12-18', $empresa->id))->toBeNull()
        ->and(claveEn('2026-12-18', $otra->id))->toBe('navidad');

    config(['temporadas.habilitadas' => false]);
    expect(claveEn('2026-12-18', $otra->id))->toBeNull()
        ->and(servicioTemporadas()->actual(null, null, Temporada::Navidad))->toBeNull();
});

it('la vista previa muestra cualquier temporada y conserva su rango', function () {
    $vista = servicioTemporadas()->actual(null, CarbonImmutable::parse('2026-08-10', 'America/Mexico_City'), Temporada::FiestasPatrias);

    expect($vista)->toBe(['clave' => 'fiestas_patrias', 'nombre' => 'Fiestas Patrias', 'desde' => '2026-09-01', 'hasta' => '2026-09-16', 'vista_previa' => true]);
});

it('comparte la temporada en Inertia y la vista previa vive solo en la sesión', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00', 'America/Mexico_City'));

    $this->get('/login')->assertOk()->assertInertia(fn ($pagina) => $pagina->where('temporada.clave', 'navidad')->where('temporada.vista_previa', false));
    $this->get('/login?temporada=dia_de_muertos')->assertInertia(fn ($pagina) => $pagina->where('temporada.clave', 'dia_de_muertos')->where('temporada.vista_previa', true));
    $this->get('/login')->assertInertia(fn ($pagina) => $pagina->where('temporada.clave', 'dia_de_muertos'));
    $this->get('/login?temporada=real')->assertInertia(fn ($pagina) => $pagina->where('temporada.clave', 'navidad'));
    $this->get('/login?temporada=%27%3B%20DROP')->assertInertia(fn ($pagina) => $pagina->where('temporada.clave', 'navidad'));
});

it('fuera de desarrollo la vista previa exige permiso', function () {
    config(['temporadas.vista_previa_libre_en' => []]);
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00', 'America/Mexico_City'));

    $this->get('/login?temporada=dia_de_muertos')->assertInertia(fn ($pagina) => $pagina->where('temporada.clave', 'navidad'));
});

it('administra la temporada de la empresa por API con permiso y auditoría', function () {
    sincronizarPermisos();
    $this->travelTo(CarbonImmutable::parse('2026-12-18 10:00', 'America/Mexico_City'));
    $a = Empresa::factory()->create();
    $b = Empresa::factory()->create();
    $admin = usuarioConPermisos($a, ['organizacion.temporada.ver', 'organizacion.temporada.configurar']);
    $lector = usuarioConPermisos($a, ['organizacion.temporada.ver']);

    $this->withHeaders(encabezadosApi($admin, $a))->getJson('/api/v1/organizacion/temporadas')
        ->assertOk()
        ->assertJsonPath('data.habilitadas', true)
        ->assertJsonPath('data.vigente.clave', 'navidad')
        ->assertJsonCount(15, 'data.calendario');

    $this->withHeaders(encabezadosApi($admin, $a))->putJson('/api/v1/organizacion/temporadas', ['excluidas' => ['navidad'], 'forzada' => null])
        ->assertOk()
        ->assertJsonPath('data.excluidas', ['navidad'])
        ->assertJsonPath('data.vigente', null);

    $this->withHeaders(encabezadosApi($admin, $a))->putJson('/api/v1/organizacion/temporadas', ['forzada' => 'no_existe', 'excluidas' => ["'; DROP TABLE empresas; --"]])
        ->assertStatus(422)
        ->assertJsonFragment(['La temporada indicada no existe.']);

    olvidarAutenticacion();
    $this->withHeaders(encabezadosApi($lector, $a))->putJson('/api/v1/organizacion/temporadas', ['habilitadas' => false])->assertForbidden();

    // La otra empresa no se ve afectada.
    expect(servicioTemporadas()->actual($b->id)['clave'] ?? null)->toBe('navidad')
        ->and(DB::table('bitacoras_auditoria')->where('empresa_id', $a->id)->where('accion', 'organizacion.configuracion.editada')->count())->toBe(2);
});
