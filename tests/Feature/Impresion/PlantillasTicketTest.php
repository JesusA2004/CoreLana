<?php

use App\Dominios\Impresion\Acciones\ArchivarPlantillaTicket;
use App\Dominios\Impresion\Acciones\EditarPlantillaTicket;
use App\Dominios\Impresion\Acciones\PublicarPlantillaTicket;
use App\Dominios\Impresion\Acciones\RestaurarVersionPlantilla;
use App\Dominios\Impresion\Enums\EstadoPlantilla;
use App\Dominios\Impresion\Enums\TipoComprobante;
use App\Dominios\Impresion\Excepciones\DisenoInvalido;
use App\Dominios\Impresion\Excepciones\ErrorImpresion;
use App\Dominios\Impresion\Modelos\PlantillaTicket;
use App\Dominios\Impresion\Modelos\VersionPlantillaTicket;
use App\Dominios\Impresion\Servicios\ProveedorPaqueteImpresion;
use App\Dominios\Impresion\Servicios\ResolutorPlantilla;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\SinContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Soporte/ayudantes.php';

beforeEach(function () {
    Storage::fake((string) config('documentos.disco', 'local'));
    $this->empresa = impEmpresa(['nombre_comercial' => 'Financiera Lana']);
    $this->sucursal = enEmpresa($this->empresa, fn () => Sucursal::factory()->create(['nombre' => 'Orizaba']));
    $this->otraSucursal = enEmpresa($this->empresa, fn () => Sucursal::factory()->create(['nombre' => 'Córdoba']));
});

describe('validación del diseño', function () {
    it('rechaza bloques no permitidos, propiedades desconocidas y variables fuera de la lista blanca', function () {
        $casos = [
            'bloque html' => [['id' => 'x', 'tipo' => 'html', 'contenido' => '<b>x</b>'], 'bloques[0].tipo'],
            'propiedad extra' => [['id' => 'x', 'tipo' => 'texto', 'contenido' => 'Hola', 'script' => 'x'], 'bloques[0].script'],
            'variable curp' => [['id' => 'x', 'tipo' => 'campo', 'etiqueta' => 'CURP', 'valor' => '{{cliente.curp}}'], 'bloques[0].valor'],
            'marcador blade' => [['id' => 'x', 'tipo' => 'texto', 'contenido' => '{{ $cliente->rfc }}'], 'bloques[0].contenido'],
            'tamaño inválido' => [['id' => 'x', 'tipo' => 'texto', 'contenido' => 'x', 'estilo' => ['tamano' => 'gigante']], 'bloques[0].estilo.tamano'],
            'condición eval' => [['id' => 'x', 'tipo' => 'texto', 'contenido' => 'x', 'visible_si' => ['op' => 'eval', 'var' => 'pago.monto']], 'bloques[0].visible_si.op'],
            'condición variable' => [['id' => 'x', 'tipo' => 'texto', 'contenido' => 'x', 'visible_si' => ['op' => 'existe', 'var' => 'cliente.rfc']], 'bloques[0].visible_si.var'],
            'espacio fuera de rango' => [['id' => 'x', 'tipo' => 'espacio', 'alto' => 9000], 'bloques[0].alto'],
            'tabla con campo no permitido' => [['id' => 'x', 'tipo' => 'tabla', 'origen' => 'desglose', 'columnas' => [['campo' => 'saldo_cliente', 'titulo' => 'S', 'peso' => 1]]], 'bloques[0].columnas[0].campo'],
            'qr demasiado largo' => [['id' => 'x', 'tipo' => 'qr', 'contenido' => str_repeat('a', 214)], 'bloques[0].contenido'],
            'imagen inexistente' => [['id' => 'x', 'tipo' => 'imagen', 'recurso' => '0190a0b1-0000-7000-8000-000000000000'], 'bloques[0].recurso'],
        ];

        foreach ($casos as $nombre => [$bloque, $ruta]) {
            try {
                impPlantilla(diseno: impDiseno(58, [$bloque]));
                $this->fail("Debió rechazar: $nombre");
            } catch (DisenoInvalido $e) {
                expect(array_column($e->errores, 'ruta'))->toContain($ruta);
            }
        }
        expect(PlantillaTicket::query()->count())->toBe(0);
    });

    it('rechaza ids duplicados, versión desconocida y anidamiento excesivo de condiciones', function () {
        $c = ['op' => 'es_reimpresion'];
        for ($i = 0; $i < 6; $i++) {
            $c = ['op' => 'no', 'condicion' => $c];
        }
        $diseno = impDiseno(58, [
            ['id' => 'a', 'tipo' => 'texto', 'contenido' => 'x', 'visible_si' => $c],
            ['id' => 'a', 'tipo' => 'espacio', 'alto' => 4],
        ]);
        $diseno['version'] = 2;

        expect(fn () => impPlantilla(diseno: $diseno))->toThrow(function (DisenoInvalido $e) {
            $rutas = array_column($e->errores, 'ruta');
            expect($rutas)->toContain('version')->toContain('bloques[1].id');
            expect(collect($e->errores)->contains(fn ($x) => str_contains($x['mensaje'], 'anidada')))->toBeTrue();
        });
    });

    it('rechaza un diseño de 80 mm en una plantilla de 58 mm', function () {
        expect(fn () => impPlantilla(diseno: impDiseno(80), ancho: 58))->toThrow(DisenoInvalido::class);
    });
});

describe('publicación, versiones y vuelta atrás', function () {
    it('publica versiones inmutables y restaura una anterior como versión nueva', function () {
        $plantilla = impPlantilla();
        $v1 = app(PublicarPlantillaTicket::class)->ejecutar($plantilla, null, null);
        expect($v1->version)->toBe(1)->and($plantilla->fresh()->estado)->toBe(EstadoPlantilla::Publicada);

        $nuevo = impDiseno(58, [['id' => 'solo', 'tipo' => 'texto', 'contenido' => 'Versión 2 {{folio}}']]);
        app(EditarPlantillaTicket::class)->ejecutar($plantilla->fresh(), null, $nuevo, null);
        // Editar el borrador no cambia lo publicado.
        expect(app(ResolutorPlantilla::class)->vigente(TipoComprobante::Pago, null)?->version)->toBe(1);

        $v2 = app(PublicarPlantillaTicket::class)->ejecutar($plantilla->fresh(), null, null);
        expect($v2->version)->toBe(2)->and($v2->hash_diseno)->not->toBe($v1->hash_diseno);

        $v3 = app(RestaurarVersionPlantilla::class)->ejecutar($plantilla->fresh(), 1, null);
        expect($v3->version)->toBe(3)
            ->and($v3->restaurada_de)->toBe(1)
            ->and($v3->hash_diseno)->toBe($v1->hash_diseno)
            ->and($plantilla->fresh()->hash_diseno)->toBe($v1->hash_diseno)
            ->and(app(ResolutorPlantilla::class)->vigente(TipoComprobante::Pago, null)?->version)->toBe(3);

        // Las versiones son inmutables en la base (trigger).
        expect(fn () => DB::table('versiones_plantilla_ticket')->where('id', $v1->id)->update(['version' => 99]))->toThrow(QueryException::class);
    });

    it('programa una versión a futuro sin dejar de imprimir la vigente', function () {
        $plantilla = impPlantilla();
        app(PublicarPlantillaTicket::class)->ejecutar($plantilla, null, null);
        app(EditarPlantillaTicket::class)->ejecutar($plantilla->fresh(), 'Nueva', impDiseno(58, [['id' => 'n', 'tipo' => 'texto', 'contenido' => 'nuevo']]), null);
        $manana = CarbonImmutable::now()->addDay();
        app(PublicarPlantillaTicket::class)->ejecutar($plantilla->fresh(), $manana, null);

        $resolutor = app(ResolutorPlantilla::class);
        expect($resolutor->vigente(TipoComprobante::Pago, null)?->version)->toBe(1)
            ->and($resolutor->vigente(TipoComprobante::Pago, null, $manana->addMinute())?->version)->toBe(2);
    });

    it('archivar y publicar desde archivada exige restaurar', function () {
        $plantilla = impPlantilla();
        app(PublicarPlantillaTicket::class)->ejecutar($plantilla, null, null);
        app(ArchivarPlantillaTicket::class)->ejecutar($plantilla->fresh(), null);
        expect(app(ResolutorPlantilla::class)->vigente(TipoComprobante::Pago, null))->toBeNull();

        expect(fn () => app(PublicarPlantillaTicket::class)->ejecutar($plantilla->fresh(), null, null))->toThrow(ErrorImpresion::class);
        expect(fn () => app(EditarPlantillaTicket::class)->ejecutar($plantilla->fresh(), 'x', null, null))->toThrow(ErrorImpresion::class);

        app(RestaurarVersionPlantilla::class)->ejecutar($plantilla->fresh(), 1, null);
        expect($plantilla->fresh()->estado)->toBe(EstadoPlantilla::Publicada)->and($plantilla->fresh()->version)->toBe(2);
    });
});

describe('una vigente por tipo y sucursal', function () {
    it('publicar otra plantilla del mismo tipo y ámbito archiva la anterior', function () {
        $a = impPlantilla(nombre: 'A');
        $b = impPlantilla(nombre: 'B');
        app(PublicarPlantillaTicket::class)->ejecutar($a, null, null);
        app(PublicarPlantillaTicket::class)->ejecutar($b, null, null);

        expect($a->fresh()->estado)->toBe(EstadoPlantilla::Archivada)
            ->and($b->fresh()->estado)->toBe(EstadoPlantilla::Publicada)
            ->and(PlantillaTicket::query()->where('estado', 'publicada')->count())->toBe(1);
    });

    it('no permite reemplazar con vigencia futura (dejaría el tipo sin plantilla)', function () {
        $a = impPlantilla(nombre: 'A');
        $b = impPlantilla(nombre: 'B');
        app(PublicarPlantillaTicket::class)->ejecutar($a, null, null);

        expect(fn () => app(PublicarPlantillaTicket::class)->ejecutar($b, CarbonImmutable::now()->addDay(), null))
            ->toThrow(fn (ErrorImpresion $e) => expect($e->codigo)->toBe('vigencia_no_inmediata'));
        expect($a->fresh()->estado)->toBe(EstadoPlantilla::Publicada);
    });

    it('el índice único parcial impide dos publicadas aunque se salte el servicio', function () {
        $a = impPlantilla(nombre: 'A');
        $b = impPlantilla(nombre: 'B');
        app(PublicarPlantillaTicket::class)->ejecutar($a, null, null);

        expect(fn () => DB::table('plantillas_ticket')->where('id', $b->id)->update(['estado' => 'publicada', 'version' => 1, 'vigente_desde' => now()]))
            ->toThrow(QueryException::class);
    });

    it('tipos distintos y sucursales distintas conviven publicadas', function () {
        app(PublicarPlantillaTicket::class)->ejecutar(impPlantilla(TipoComprobante::Pago), null, null);
        app(PublicarPlantillaTicket::class)->ejecutar(impPlantilla(TipoComprobante::Desembolso), null, null);
        app(PublicarPlantillaTicket::class)->ejecutar(impPlantilla(TipoComprobante::Pago, $this->sucursal), null, null);
        app(PublicarPlantillaTicket::class)->ejecutar(impPlantilla(TipoComprobante::Pago, $this->otraSucursal), null, null);

        expect(PlantillaTicket::query()->where('estado', 'publicada')->count())->toBe(4);
    });
});

describe('resolución con variante por sucursal', function () {
    it('usa la variante de la sucursal y si no la de la empresa', function () {
        $general = impPlantilla(nombre: 'General');
        $orizaba = impPlantilla(TipoComprobante::Pago, $this->sucursal, nombre: 'Orizaba');
        app(PublicarPlantillaTicket::class)->ejecutar($general, null, null);
        app(PublicarPlantillaTicket::class)->ejecutar($orizaba, null, null);
        $resolutor = app(ResolutorPlantilla::class);

        expect($resolutor->vigente(TipoComprobante::Pago, $this->sucursal->id)?->plantilla->uuid)->toBe($orizaba->uuid)
            ->and($resolutor->vigente(TipoComprobante::Pago, $this->otraSucursal->id)?->plantilla->uuid)->toBe($general->uuid)
            ->and($resolutor->vigente(TipoComprobante::Pago, null)?->plantilla->uuid)->toBe($general->uuid)
            ->and($resolutor->vigente(TipoComprobante::Visita, $this->sucursal->id))->toBeNull();

        app(ArchivarPlantillaTicket::class)->ejecutar($orizaba->fresh(), null);
        expect($resolutor->vigente(TipoComprobante::Pago, $this->sucursal->id)?->plantilla->uuid)->toBe($general->uuid);
    });
});

describe('aislamiento por empresa', function () {
    it('no ve ni resuelve plantillas de otra empresa y falla cerrado sin contexto', function () {
        $plantilla = impPlantilla();
        app(PublicarPlantillaTicket::class)->ejecutar($plantilla, null, null);

        $otra = Empresa::factory()->create();
        enEmpresa($otra, function () use ($plantilla) {
            expect(PlantillaTicket::query()->where('uuid', $plantilla->uuid)->exists())->toBeFalse()
                ->and(VersionPlantillaTicket::query()->count())->toBe(0)
                ->and(app(ResolutorPlantilla::class)->vigente(TipoComprobante::Pago, null))->toBeNull();
        });

        app(ContextoEmpresa::class)->limpiar();
        expect(fn () => PlantillaTicket::query()->count())->toThrow(SinContextoEmpresa::class);
    });

    it('la API devuelve 404 al pedir una plantilla de otra empresa', function () {
        $plantilla = impPlantilla();
        $otra = Empresa::factory()->create();
        $usuario = usuarioConPermisos($otra, impPermisos());

        $this->withHeaders(encabezadosApi($usuario, $otra))->getJson('/api/v1/impresion/plantillas/'.$plantilla->uuid)->assertNotFound();
    });
});

describe('API', function () {
    beforeEach(function () {
        $this->admin = usuarioConPermisos($this->empresa, impPermisos());
    });

    it('expone el catálogo de variables con descripción y ejemplo', function () {
        $r = $this->withHeaders(encabezadosApi($this->admin, $this->empresa))->getJson('/api/v1/impresion/variables')->assertOk();
        $variables = collect($r->json('data.variables'))->keyBy('nombre');

        expect($variables->keys()->all())->toContain('saldo.antes', 'saldo.despues', 'saldo.provisional', 'pago.monto', 'cuenta_deposito.clabe_enmascarada', 'qr.url_validacion')
            ->not->toContain('cliente.curp', 'cliente.rfc')
            ->and($variables['pago.monto']['tipo'])->toBe('dinero')
            ->and($r->json('data.colecciones.desglose.campos'))->toHaveKeys(['concepto', 'monto'])
            ->and($r->json('data.anchos_px'))->toBe(['58' => 384, '80' => 576]);
    });

    it('crea, edita, publica, lista versiones, restaura y consulta la bitácora', function () {
        $h = encabezadosApi($this->admin, $this->empresa);
        $creada = $this->withHeaders($h)->postJson('/api/v1/impresion/plantillas', [
            'tipo_comprobante' => 'pago', 'sucursal' => $this->sucursal->uuid, 'nombre' => 'Pago Orizaba', 'ancho_papel' => 58, 'diseno' => impDiseno(),
        ])->assertCreated()->assertJsonPath('data.estado', 'borrador')->assertJsonPath('data.sucursal.uuid', $this->sucursal->uuid);
        $uuid = $creada->json('data.uuid');
        expect($creada->json('data'))->not->toHaveKey('id');

        $this->withHeaders($h)->postJson("/api/v1/impresion/plantillas/$uuid/publicar")->assertCreated()->assertJsonPath('data.version', 1);
        $this->withHeaders($h)->putJson("/api/v1/impresion/plantillas/$uuid", ['diseno' => impDiseno(58, [['id' => 't', 'tipo' => 'texto', 'contenido' => 'v2']])])
            ->assertOk()->assertJsonPath('data.cambios_sin_publicar', true);
        $this->withHeaders($h)->postJson("/api/v1/impresion/plantillas/$uuid/publicar")->assertCreated()->assertJsonPath('data.version', 2);
        $this->withHeaders($h)->getJson("/api/v1/impresion/plantillas/$uuid/versiones")->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.version', 2);
        $this->withHeaders($h)->postJson("/api/v1/impresion/plantillas/$uuid/restaurar", ['version' => 1])->assertCreated()->assertJsonPath('data.restaurada_de', 1);

        $this->withHeaders($h)->getJson('/api/v1/impresion/resolver?tipo_comprobante=pago&sucursal='.$this->otraSucursal->uuid)->assertOk()->assertJsonPath('data', null);
        $this->withHeaders($h)->getJson('/api/v1/impresion/resolver?tipo_comprobante=pago&sucursal='.$this->sucursal->uuid)->assertOk()
            ->assertJsonPath('data.plantilla', $uuid)->assertJsonPath('data.version.version', 3);

        $acciones = collect($this->withHeaders($h)->getJson("/api/v1/impresion/plantillas/$uuid/bitacora")->assertOk()->json('data'))->pluck('accion');
        expect($acciones->all())->toContain('impresion.plantilla.creada', 'impresion.plantilla.publicada', 'impresion.plantilla.editada', 'impresion.plantilla.restaurada');
    });

    it('responde 422 con la lista de errores ante un diseño inválido', function () {
        $diseno = impDiseno(58, [['id' => 'x', 'tipo' => 'campo', 'etiqueta' => 'RFC', 'valor' => '{{cliente.rfc}}']]);
        $this->withHeaders(encabezadosApi($this->admin, $this->empresa))->postJson('/api/v1/impresion/plantillas', [
            'tipo_comprobante' => 'pago', 'nombre' => 'X', 'ancho_papel' => 58, 'diseno' => $diseno,
        ])->assertStatus(422)->assertJsonPath('error.codigo', 'diseno_invalido')->assertJsonPath('error.detalles.errores.0.ruta', 'bloques[0].valor');
    });

    it('la vista previa devuelve diseño validado, datos de ejemplo con la empresa real y escenario', function () {
        $plantilla = impPlantilla(TipoComprobante::Pago, $this->sucursal);
        $r = $this->withHeaders(encabezadosApi($this->admin, $this->empresa))
            ->postJson("/api/v1/impresion/plantillas/{$plantilla->uuid}/vista-previa", ['escenario' => 'reimpresion'])
            ->assertOk();

        expect($r->json('data.ancho_px'))->toBe(384)
            ->and($r->json('data.diseno.bloques.0.id'))->toBe('empresa')
            ->and($r->json('data.datos.empresa.nombre'))->toBe('Financiera Lana')
            ->and($r->json('data.datos.sucursal.nombre'))->toBe('Orizaba')
            ->and($r->json('data.datos.pago.monto'))->toBe('1250.00')
            ->and($r->json('data.datos.reimpresion.numero'))->toBe(2)
            ->and($r->json('data.escenarios'))->toHaveKey('pago_con_excedente');

        // Un diseño enviado con variables no permitidas se rechaza también en la vista previa.
        $this->withHeaders(encabezadosApi($this->admin, $this->empresa))
            ->postJson('/api/v1/impresion/vista-previa', ['diseno' => impDiseno(58, [['id' => 'x', 'tipo' => 'texto', 'contenido' => '{{usuario.password}}']])])
            ->assertStatus(422);
        $this->withHeaders(encabezadosApi($this->admin, $this->empresa))
            ->postJson('/api/v1/impresion/vista-previa', ['diseno' => impDiseno(80), 'escenario' => 'inexistente'])
            ->assertStatus(422);
    });
});

describe('permisos', function () {
    it('cada acción exige su permiso', function () {
        $plantilla = impPlantilla();
        $sinPermisos = usuarioConPermisos($this->empresa, ['impresion.bitacora.ver']);
        $h = encabezadosApi($sinPermisos, $this->empresa);
        $u = $plantilla->uuid;

        $this->withHeaders($h)->getJson('/api/v1/impresion/variables')->assertForbidden();
        $this->withHeaders($h)->getJson('/api/v1/impresion/plantillas')->assertForbidden();
        $this->withHeaders($h)->postJson('/api/v1/impresion/plantillas', ['tipo_comprobante' => 'pago', 'nombre' => 'x', 'ancho_papel' => 58, 'diseno' => impDiseno()])->assertForbidden();
        $this->withHeaders($h)->putJson("/api/v1/impresion/plantillas/$u", ['nombre' => 'x'])->assertForbidden();
        $this->withHeaders($h)->postJson("/api/v1/impresion/plantillas/$u/publicar")->assertForbidden();
        $this->withHeaders($h)->postJson("/api/v1/impresion/plantillas/$u/restaurar", ['version' => 1])->assertForbidden();
        $this->withHeaders($h)->postJson("/api/v1/impresion/plantillas/$u/archivar")->assertForbidden();
        $this->withHeaders($h)->postJson("/api/v1/impresion/plantillas/$u/vista-previa")->assertForbidden();
        $this->withHeaders($h)->postJson('/api/v1/impresion/recursos', [])->assertForbidden();
        $this->withHeaders($h)->getJson("/api/v1/impresion/plantillas/$u/bitacora")->assertOk();
        expect($plantilla->fresh()->estado)->toBe(EstadoPlantilla::Borrador);
    });

    it('un usuario con ámbito de otra sucursal no edita la variante de esta sucursal', function () {
        $plantilla = impPlantilla(TipoComprobante::Pago, $this->sucursal);
        $gerenteOtra = usuarioConPermisos($this->empresa, impPermisos(), $this->otraSucursal);
        $gerente = usuarioConPermisos($this->empresa, impPermisos(), $this->sucursal);

        $this->withHeaders(encabezadosApi($gerenteOtra, $this->empresa))->postJson("/api/v1/impresion/plantillas/{$plantilla->uuid}/publicar")->assertForbidden();
        olvidarAutenticacion();
        $this->withHeaders(encabezadosApi($gerente, $this->empresa))->postJson("/api/v1/impresion/plantillas/{$plantilla->uuid}/publicar")->assertCreated();
    });

    it('el catálogo de permisos del dominio está completo', function () {
        expect(impPermisos())->toEqualCanonicalizing([
            'impresion.plantilla.ver', 'impresion.plantilla.crear', 'impresion.plantilla.editar', 'impresion.plantilla.publicar',
            'impresion.plantilla.archivar', 'impresion.plantilla.restaurar', 'impresion.recurso.subir', 'impresion.recurso.eliminar',
            'impresion.vista_previa.ver', 'impresion.bitacora.ver',
        ]);
    });
});

describe('paquete offline', function () {
    it('incluye la vigente por tipo para la sucursal del usuario, sus recursos y una huella estable', function () {
        $gestor = usuarioConPermisos($this->empresa, ['sincronizacion.paquete.descargar'], $this->sucursal);
        app(PublicarPlantillaTicket::class)->ejecutar(impPlantilla(TipoComprobante::Pago), null, null);
        $orizaba = impPlantilla(TipoComprobante::Desembolso, $this->sucursal, ancho: 80, diseno: impDiseno(80));
        app(PublicarPlantillaTicket::class)->ejecutar($orizaba, null, null);
        impPlantilla(TipoComprobante::Visita); // borrador: no viaja

        $proveedor = app(ProveedorPaqueteImpresion::class);
        $paquete = $proveedor->construir($gestor->id);

        expect($paquete['version_contrato'])->toBe(1)
            ->and($paquete['sucursal'])->toBe($this->sucursal->uuid)
            ->and(array_column($paquete['plantillas'], 'tipo_comprobante'))->toBe(['pago', 'desembolso'])
            ->and($paquete['plantillas'][1]['de_sucursal'])->toBeTrue()
            ->and($paquete['plantillas'][1]['ancho_papel'])->toBe(80)
            ->and($paquete['plantillas'][0]['diseno']['bloques'][0]['id'])->toBe('empresa')
            ->and($proveedor->construir($gestor->id)['huella'])->toBe($paquete['huella']);

        app(EditarPlantillaTicket::class)->ejecutar($orizaba->fresh(), null, impDiseno(80, [['id' => 'n', 'tipo' => 'texto', 'contenido' => 'otro']]), null);
        expect($proveedor->construir($gestor->id)['huella'])->toBe($paquete['huella']); // borrador no cambia el paquete
        app(PublicarPlantillaTicket::class)->ejecutar($orizaba->fresh(), null, null);
        expect($proveedor->construir($gestor->id)['huella'])->not->toBe($paquete['huella']);
    });
});
