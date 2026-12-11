<?php

use App\Dominios\Impresion\Acciones\EliminarRecursoTicket;
use App\Dominios\Impresion\Acciones\PublicarPlantillaTicket;
use App\Dominios\Impresion\Acciones\SubirRecursoTicket;
use App\Dominios\Impresion\Enums\TipoComprobante;
use App\Dominios\Impresion\Enums\TipoRecurso;
use App\Dominios\Impresion\Excepciones\DisenoInvalido;
use App\Dominios\Impresion\Excepciones\ErrorImpresion;
use App\Dominios\Impresion\Modelos\RecursoTicket;
use App\Dominios\Impresion\Servicios\ProveedorPaqueteImpresion;
use App\Dominios\Organizacion\Modelos\Empresa;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    $this->disco = (string) config('documentos.disco', 'local');
    Storage::fake($this->disco);
    $this->empresa = impEmpresa();
    $this->subir = fn (string $bytes, TipoRecurso $tipo = TipoRecurso::Logo, int $ancho = 58, ?int $anchoPx = null, int $intensidad = 100) => app(SubirRecursoTicket::class)->ejecutar($bytes, 'Logo', $tipo, $ancho, $anchoPx, $intensidad, null);
});

it('rasteriza a 1 bit al ancho pedido, guarda original y PBM bajo la carpeta de la empresa con su SHA-256', function () {
    $png = impPng(800, 400);
    $recurso = ($this->subir)($png, TipoRecurso::Logo, 58, 200);

    expect($recurso->ancho_px)->toBe(200)->and($recurso->alto_px)->toBe(100)
        ->and($recurso->ancho_original)->toBe(800)->and($recurso->mime)->toBe('image/png')
        ->and($recurso->ruta_original)->toBe("empresas/{$this->empresa->uuid}/tickets/recursos/{$recurso->uuid}/original.png")
        ->and($recurso->ruta_raster)->toBe("empresas/{$this->empresa->uuid}/tickets/recursos/{$recurso->uuid}/raster.pbm")
        ->and($recurso->sha256_original)->toBe(hash('sha256', $png));

    $pbm = Storage::disk($this->disco)->get($recurso->ruta_raster);
    expect($pbm)->toStartWith("P4\n200 100\n")
        ->and(strlen($pbm))->toBe(strlen("P4\n200 100\n") + 25 * 100)
        ->and(hash('sha256', $pbm))->toBe($recurso->sha256_raster)
        ->and(Storage::disk($this->disco)->get($recurso->ruta_original))->toBe($png);

    // El rectángulo negro (esquina superior izquierda) queda negro; el fondo blanco, blanco.
    $datos = substr($pbm, strlen("P4\n200 100\n"));
    expect(ord($datos[10 * 25 + 1]))->toBe(0xFF)->and(ord($datos[10 * 25 + 20]))->toBe(0x00);
});

it('la rasterización es determinista y no agranda imágenes pequeñas', function () {
    $png = impPng(300, 120);
    $a = ($this->subir)($png);
    $b = ($this->subir)($png);
    expect($a->sha256_raster)->toBe($b->sha256_raster)
        ->and($a->ancho_px)->toBe(300)->and($a->alto_px)->toBe(120); // 58 mm = 384, sin agrandar

    $tenue = ($this->subir)($png, TipoRecurso::Fondo, 58, null, 20);
    expect($tenue->sha256_raster)->not->toBe($a->sha256_raster)->and($tenue->intensidad)->toBe(20);
});

it('compone la transparencia sobre blanco', function () {
    $recurso = ($this->subir)(impPng(64, 64, transparente: true));
    $datos = substr((string) Storage::disk($this->disco)->get($recurso->ruta_raster), strlen("P4\n64 64\n"));
    // Fuera del rectángulo negro (4..21) todo es blanco.
    expect(ord($datos[40 * 8 + 6]))->toBe(0x00)->and(ord($datos[10 * 8 + 1]) & 0xF0)->toBe(0xF0);
});

it('rechaza tipos no permitidos, imágenes demasiado grandes o pequeñas y anchos mayores al papel', function () {
    expect(fn () => ($this->subir)('<?php echo 1;'))->toThrow(fn (ErrorImpresion $e) => expect($e->codigo)->toBe('imagen_tipo_no_permitido'));
    expect(fn () => ($this->subir)(impPng(4100, 10)))->toThrow(fn (ErrorImpresion $e) => expect($e->codigo)->toBe('imagen_dimensiones'));
    expect(fn () => ($this->subir)(impPng(6, 6)))->toThrow(fn (ErrorImpresion $e) => expect($e->codigo)->toBe('imagen_dimensiones'));
    expect(fn () => ($this->subir)(impPng(), TipoRecurso::Logo, 58, 500))->toThrow(fn (ErrorImpresion $e) => expect($e->codigo)->toBe('ancho_invalido'));
    expect(fn () => ($this->subir)(str_repeat('a', 2_100_000)))->toThrow(fn (ErrorImpresion $e) => expect($e->codigo)->toBe('imagen_muy_grande'));
    expect(fn () => ($this->subir)(impPng(100, 3000), TipoRecurso::Logo, 80, 576))->toThrow(fn (ErrorImpresion $e) => expect($e->codigo)->toBe('imagen_muy_alta'));
    expect(RecursoTicket::query()->count())->toBe(0)
        ->and(Storage::disk($this->disco)->allFiles())->toBe([]);
});

it('el diseño valida que la imagen exista, no esté dada de baja y quepa en el papel', function () {
    $ancho80 = ($this->subir)(impPng(600, 100), TipoRecurso::Logo, 80, 576);
    expect(fn () => impPlantilla(diseno: impDiseno(58, [['id' => 'l', 'tipo' => 'imagen', 'recurso' => $ancho80->uuid]])))
        ->toThrow(fn (DisenoInvalido $e) => expect($e->errores[0]['mensaje'])->toContain('576 px'));

    $logo = ($this->subir)(impPng(600, 100), TipoRecurso::Logo, 58);
    $plantilla = impPlantilla(diseno: impDiseno(58, [['id' => 'l', 'tipo' => 'imagen', 'recurso' => $logo->uuid], ['id' => 't', 'tipo' => 'texto', 'contenido' => 'x']]));
    app(PublicarPlantillaTicket::class)->ejecutar($plantilla, null, null);

    app(EliminarRecursoTicket::class)->ejecutar($logo, null);
    // La versión publicada sigue viajando con su recurso (archivos conservados)...
    $paquete = app(ProveedorPaqueteImpresion::class)->construir(1, null);
    expect((array) $paquete['recursos'])->toHaveKey($logo->uuid)
        ->and(base64_decode(((array) $paquete['recursos'])[$logo->uuid]['pbm_base64']))->toStartWith("P4\n384 64\n");
    // ...pero ya no se puede usar en diseños nuevos ni volver a publicar el borrador.
    expect(fn () => impPlantilla(diseno: impDiseno(58, [['id' => 'l', 'tipo' => 'imagen', 'recurso' => $logo->uuid]])))->toThrow(DisenoInvalido::class);
    expect(fn () => app(PublicarPlantillaTicket::class)->ejecutar($plantilla->fresh(), null, null))->toThrow(DisenoInvalido::class);
});

it('los recursos de otra empresa no existen para el diseño ni para la API', function () {
    $logo = ($this->subir)(impPng());
    $otra = Empresa::factory()->create();
    enEmpresa($otra, function () use ($logo) {
        expect(fn () => impPlantilla(diseno: impDiseno(58, [['id' => 'l', 'tipo' => 'imagen', 'recurso' => $logo->uuid]])))->toThrow(DisenoInvalido::class);
    });
    $usuario = usuarioConPermisos($otra, impPermisos());
    $this->withHeaders(encabezadosApi($usuario, $otra))->getJson('/api/v1/impresion/recursos/'.$logo->uuid)->assertNotFound();
});

it('API: sube, consulta con raster base64 y da de baja', function () {
    $admin = usuarioConPermisos($this->empresa, impPermisos());
    $h = encabezadosApi($admin, $this->empresa);

    $r = $this->withHeaders($h)->post('/api/v1/impresion/recursos', [
        'archivo' => UploadedFile::fake()->createWithContent('logo.png', impPng(400, 200)),
        'nombre' => 'Logo principal', 'tipo' => 'logo', 'ancho_papel' => 58,
    ])->assertCreated();
    $uuid = $r->json('data.uuid');
    expect($r->json('data.raster'))->toMatchArray(['ancho' => 384, 'alto' => 192, 'intensidad' => 100])
        ->and($r->json('data'))->not->toHaveKey('ruta_original');

    $show = $this->withHeaders($h)->getJson("/api/v1/impresion/recursos/$uuid")->assertOk();
    expect(base64_decode($show->json('data.pbm_base64')))->toStartWith("P4\n384 192\n");

    $fondo = $this->withHeaders($h)->post('/api/v1/impresion/recursos', [
        'archivo' => UploadedFile::fake()->createWithContent('fondo.png', impPng(100, 100)),
        'nombre' => 'Marca de agua', 'tipo' => 'fondo', 'ancho_papel' => 80,
    ])->assertCreated();
    expect($fondo->json('data.raster.intensidad'))->toBe(20);

    $this->withHeaders($h)->deleteJson("/api/v1/impresion/recursos/$uuid")->assertOk()->assertJsonPath('data.eliminado', true);
    $this->withHeaders($h)->getJson('/api/v1/impresion/recursos')->assertOk()->assertJsonCount(1, 'data');
    $this->withHeaders($h)->post('/api/v1/impresion/recursos', [
        'archivo' => UploadedFile::fake()->createWithContent('x.txt', 'hola'), 'nombre' => 'x', 'tipo' => 'logo', 'ancho_papel' => 58,
    ], ['Accept' => 'application/json'])->assertStatus(422);
});

it('usa el tipo de comprobante en el enum de la base', function () {
    expect(array_map(fn ($t) => $t->value, TipoComprobante::cases()))->toBe(['pago', 'desembolso', 'entrega_efectivo', 'promesa_pago', 'convenio', 'visita', 'reimpresion']);
});
