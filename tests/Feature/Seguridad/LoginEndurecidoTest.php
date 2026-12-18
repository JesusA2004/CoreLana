<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Acciones\BloquearUsuario;
use App\Dominios\Seguridad\Http\ErroresApi;
use App\Dominios\Seguridad\Servicios\GuardiaInicioSesion;
use App\Models\User;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;

/*
| Inicio de sesión endurecido (docs/seguridad.md, "Inicio de sesión"): validación barata antes de
| tocar la base, mensajes en español, campo trampa, límites por correo+IP / IP, bloqueo temporal
| por cuenta con auditoría y alerta, mensaje único sin revelar si la cuenta existe.
*/

beforeEach(function () {
    // La caja de tiempo de Fortify (200 ms por intento fallido) solo alarga las pruebas.
    config(['auth.timebox_duration' => 0]);

    $this->empresa = Empresa::factory()->create();
    $this->usuario = User::factory()->create(['email' => 'ana@ejemplo.mx']);
    usuarioConPermisos($this->empresa, ['organizacion.sucursal.ver'], usuario: $this->usuario);

    $this->dispositivo = ['identificador' => 'android-id-1234567890abcdef', 'plataforma' => 'android'];
    $this->loginApi = fn (array $datos, string $ip = '127.0.0.1') => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/api/v1/autenticacion/token', $datos + ['dispositivo' => $this->dispositivo]);
    $this->loginWeb = fn (array $datos, string $ip = '127.0.0.1') => $this->withServerVariables(['REMOTE_ADDR' => $ip])
        ->postJson('/login', $datos);

    /** Cuenta las consultas que tocan la tabla users mientras corre $bloque. */
    $this->consultasAUsuarios = function (Closure $bloque): int {
        $total = 0;
        DB::listen(function ($consulta) use (&$total): void {
            if (preg_match('/\b(from|into|update)\s+"users"/i', $consulta->sql) === 1) {
                $total++;
            }
        });
        $bloque();

        return $total;
    };
});

it('traduce los mensajes de validación al español', function () {
    expect(__('validation.required', ['attribute' => 'correo electrónico']))->toBe('Falta correo electrónico.')
        ->and(__('auth.failed'))->toBe('Correo o contraseña incorrectos.')
        ->and(app()->getLocale())->toBe('es');
});

it('responde en español qué falta o está mal en el login web', function () {
    ($this->loginWeb)([])->assertStatus(422)
        ->assertJsonPath('errors.email.0', 'Falta el correo electrónico.')
        ->assertJsonPath('errors.password.0', 'Falta la contraseña.');

    ($this->loginWeb)(['email' => 'no-es-correo', 'password' => 'corta'])->assertStatus(422)
        ->assertJsonPath('errors.email.0', 'Revisa el correo electrónico: no parece un correo válido (ejemplo: nombre@empresa.com).')
        ->assertJsonPath('errors.password.0', 'La contraseña debe tener al menos 8 caracteres.');

    ($this->loginWeb)(['email' => ['a@b.mx'], 'password' => ['x']])->assertStatus(422)
        ->assertJsonPath('errors.email.0', 'Revisa el correo electrónico: debe ser texto.')
        ->assertJsonPath('errors.password.0', 'Revisa la contraseña: debe ser texto.');
});

it('rechaza una contraseña demasiado larga sin consultar usuarios ni calcular hashes', function () {
    $consultas = ($this->consultasAUsuarios)(function () {
        ($this->loginWeb)(['email' => 'ana@ejemplo.mx', 'password' => str_repeat('x', 129)])->assertStatus(422)
            ->assertJsonPath('errors.password.0', 'La contraseña puede tener como máximo 128 caracteres.');
        ($this->loginApi)(['correo' => 'ana@ejemplo.mx', 'contrasena' => str_repeat('x', 5000)])->assertStatus(422)
            ->assertJsonPath('error.codigo', 'validacion')
            ->assertJsonPath('error.errores.contrasena.0', 'La contraseña puede tener como máximo 128 caracteres.');
    });

    expect($consultas)->toBe(0);
});

it('normaliza el correo y entra sin el campo trampa', function () {
    ($this->loginWeb)(['email' => '  ANA@Ejemplo.MX ', 'password' => 'password'])->assertSuccessful();
    $this->assertAuthenticatedAs($this->usuario);
});

it('el campo trampa lleno responde el mensaje genérico sin tocar la base de usuarios', function () {
    $consultas = ($this->consultasAUsuarios)(function () {
        ($this->loginWeb)(['email' => 'ana@ejemplo.mx', 'password' => 'password', GuardiaInicioSesion::CAMPO_TRAMPA => 'https://spam.example'])
            ->assertStatus(422)->assertJsonPath('errors.email.0', 'Correo o contraseña incorrectos.');
    });

    expect($consultas)->toBe(0);
    $this->assertGuest();
});

it('da exactamente la misma respuesta para correo inexistente y contraseña equivocada', function () {
    $desconocido = ($this->loginWeb)(['email' => 'nadie@ejemplo.mx', 'password' => 'Incorrecta-1']);
    $equivocada = ($this->loginWeb)(['email' => 'ana@ejemplo.mx', 'password' => 'Incorrecta-1']);

    expect($desconocido->status())->toBe(422)->and($equivocada->status())->toBe(422)
        ->and($desconocido->json())->toBe($equivocada->json())
        ->and($desconocido->json('errors.email.0'))->toBe('Correo o contraseña incorrectos.');

    $apiDesconocido = ($this->loginApi)(['correo' => 'nadie@ejemplo.mx', 'contrasena' => 'Incorrecta-1']);
    $apiEquivocada = ($this->loginApi)(['correo' => 'ana@ejemplo.mx', 'contrasena' => 'Incorrecta-1']);
    $sinCorrelacion = fn ($r) => collect($r->json('error'))->except('id_correlacion')->all();

    expect($apiDesconocido->status())->toBe(401)->and($apiEquivocada->status())->toBe(401)
        ->and($sinCorrelacion($apiDesconocido))->toBe($sinCorrelacion($apiEquivocada))
        ->and($apiDesconocido->json('error.mensaje'))->toBe('Correo o contraseña incorrectos.');
});

it('una cuenta bloqueada recibe el mismo mensaje genérico aunque la contraseña sea correcta', function () {
    app(BloquearUsuario::class)->ejecutar($this->usuario, 'Prueba');
    olvidarAutenticacion();

    ($this->loginWeb)(['email' => 'ana@ejemplo.mx', 'password' => 'password'])->assertStatus(422)
        ->assertJsonPath('errors.email.0', 'Correo o contraseña incorrectos.');
    ($this->loginApi)(['correo' => 'ana@ejemplo.mx', 'contrasena' => 'password'])->assertUnauthorized()
        ->assertJsonPath('error.codigo', 'credenciales_invalidas')->assertJsonPath('error.mensaje', 'Correo o contraseña incorrectos.');

    expect(DB::table('bitacoras_auditoria')->where('accion', 'seguridad.autenticacion.denegada')->count())->toBe(2);
    $this->assertGuest();
});

it('limita a 5 intentos por minuto por correo e IP con Retry-After', function () {
    for ($i = 0; $i < 5; $i++) {
        ($this->loginWeb)(['email' => 'ana@ejemplo.mx', 'password' => 'Incorrecta-1'])->assertStatus(422);
    }

    $r = ($this->loginWeb)(['email' => 'ana@ejemplo.mx', 'password' => 'password'])->assertTooManyRequests()->assertHeader('Retry-After');
    expect($r->json('errors.email.0'))->toStartWith('Hiciste demasiados intentos. Espera');

    // Otra IP para la misma cuenta sigue pudiendo entrar (el bloqueo por cuenta llega a los 10 fallos).
    ($this->loginWeb)(['email' => 'ana@ejemplo.mx', 'password' => 'password'], '10.0.0.2')->assertSuccessful();

    // API: mismo límite y sobre estándar.
    for ($i = 0; $i < 5; $i++) {
        ($this->loginApi)(['correo' => 'luis@ejemplo.mx', 'contrasena' => 'Incorrecta-1'])->assertUnauthorized();
    }
    ($this->loginApi)(['correo' => 'luis@ejemplo.mx', 'contrasena' => 'Incorrecta-1'])->assertTooManyRequests()
        ->assertHeader('Retry-After')->assertJsonPath('error.codigo', 'demasiados_intentos')
        ->assertJsonStructure(['error' => ['codigo', 'mensaje', 'detalles' => ['reintentar_en_segundos'], 'id_correlacion']]);
});

it('limita a 20 intentos por minuto por IP aunque cambie el correo', function () {
    for ($i = 0; $i < 20; $i++) {
        ($this->loginWeb)(['email' => "bot{$i}@ejemplo.mx", 'password' => 'Incorrecta-1'], '10.9.9.9')->assertStatus(422);
    }

    ($this->loginWeb)(['email' => 'otro@ejemplo.mx', 'password' => 'Incorrecta-1'], '10.9.9.9')->assertTooManyRequests()->assertHeader('Retry-After');
    ($this->loginWeb)(['email' => 'otro@ejemplo.mx', 'password' => 'Incorrecta-1'], '10.9.9.10')->assertStatus(422);
});

it('bloquea la cuenta 15 minutos tras 10 fallos, lo audita sin datos sensibles y avisa a los administradores', function () {
    $admin = User::factory()->create();
    asignarAmbito($admin, $this->empresa, null, crearRolConPermisos($this->empresa, [], 'administrador_empresa'));

    for ($i = 0; $i < 10; $i++) {
        ($this->loginWeb)(['email' => 'ana@ejemplo.mx', 'password' => 'Incorrecta-'.$i], "10.1.0.{$i}")->assertStatus(422);
    }

    // Aun con la contraseña correcta y desde otra IP: espera, sin consultar usuarios.
    $consultas = ($this->consultasAUsuarios)(function () {
        $r = ($this->loginWeb)(['email' => 'ana@ejemplo.mx', 'password' => 'password'], '10.2.0.1')
            ->assertTooManyRequests()->assertHeader('Retry-After', '900');
        expect($r->json('errors.email.0'))->toBe('Hiciste demasiados intentos. Espera 15 minutos y vuelve a intentarlo.');
    });
    expect($consultas)->toBe(0);

    ($this->loginApi)(['correo' => 'ana@ejemplo.mx', 'contrasena' => 'password'], '10.2.0.2')->assertTooManyRequests()
        ->assertJsonPath('error.codigo', 'demasiados_intentos')->assertHeader('Retry-After');

    $bitacora = DB::table('bitacoras_auditoria')->where('accion', 'seguridad.autenticacion.cuenta_bloqueada_temporalmente')->get();
    expect($bitacora)->toHaveCount(1)
        ->and(json_decode($bitacora[0]->metadatos, true))->toMatchArray(['segundos' => 900, 'nivel' => 1, 'cuenta_existe' => true])
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'seguridad.autenticacion.fallida')->count())->toBe(10);

    $todo = DB::table('bitacoras_auditoria')->get()->toJson();
    expect($todo)->not->toContain('Incorrecta-')->not->toContain('ana@ejemplo.mx');

    expect(DB::table('notificaciones')->where('usuario_id', $admin->id)->where('categoria', 'seguridad')->count())->toBe(1);

    // Pasado el bloqueo vuelve a entrar.
    $this->travel(16)->minutes();
    ($this->loginWeb)(['email' => 'ana@ejemplo.mx', 'password' => 'password'], '10.3.0.1')->assertSuccessful();
});

it('cada bloqueo seguido duplica la espera', function () {
    $fallar = function (int $ronda): void {
        for ($i = 0; $i < 10; $i++) {
            ($this->loginApi)(['correo' => 'nadie@ejemplo.mx', 'contrasena' => 'Incorrecta-1'], "10.{$ronda}.0.{$i}")->assertUnauthorized();
        }
    };

    $fallar(1);
    expect(app(GuardiaInicioSesion::class)->segundosDeBloqueo('nadie@ejemplo.mx'))->toBe(900);

    $this->travel(16)->minutes();
    $fallar(2);
    expect(app(GuardiaInicioSesion::class)->segundosDeBloqueo('nadie@ejemplo.mx'))->toBe(1800);
});

it('aplica a la API las mismas reglas de forma', function () {
    ($this->loginApi)(['correo' => 'ANA@ejemplo.mx ', 'contrasena' => 'corta'])->assertStatus(422)
        ->assertJsonPath('error.errores.contrasena.0', 'La contraseña debe tener al menos 8 caracteres.');
    ($this->loginApi)(['correo' => 'sin-arroba', 'contrasena' => 'password'])->assertStatus(422)
        ->assertJsonPath('error.errores.correo.0', 'Revisa el correo electrónico: no parece un correo válido (ejemplo: nombre@empresa.com).');
    ($this->loginApi)(['correo' => ' ANA@Ejemplo.mx ', 'contrasena' => 'password'])->assertCreated();
});

it('la recuperación de contraseña responde igual exista o no el correo, y se limita', function () {
    Notification::fake();

    $existe = $this->postJson('/forgot-password', ['email' => 'ana@ejemplo.mx'])->assertOk();
    $noExiste = $this->postJson('/forgot-password', ['email' => 'nadie@ejemplo.mx'])->assertOk();
    // Segunda solicitud inmediata (el broker la limita): misma respuesta.
    $repetida = $this->postJson('/forgot-password', ['email' => 'ana@ejemplo.mx'])->assertOk();
    $trampa = $this->postJson('/forgot-password', ['email' => 'ana@ejemplo.mx', 'sitio_web' => 'x'])->assertOk();

    expect($existe->json())->toBe($noExiste->json())->toBe($repetida->json())->toBe($trampa->json())
        ->and($existe->json('message'))->toStartWith('Si el correo está registrado');
    Notification::assertSentToTimes($this->usuario, ResetPassword::class, 1);

    // 5 por minuto por correo+IP (el envío con trampa también cuenta).
    $this->postJson('/forgot-password', ['email' => 'ana@ejemplo.mx'])->assertOk();
    $this->postJson('/forgot-password', ['email' => 'ana@ejemplo.mx'])->assertOk();
    $this->postJson('/forgot-password', ['email' => 'ana@ejemplo.mx'])->assertTooManyRequests()->assertHeader('Retry-After');

    $this->postJson('/forgot-password', ['email' => 'no es correo'], ['REMOTE_ADDR' => '10.5.5.5'])->assertStatus(422);
});

it('los errores de la API llevan código, mensaje amable, errores por campo y folio en el 500', function () {
    config(['app.debug' => false]);
    Route::middleware('api')->get('/api/v1/prueba-error-interno', fn () => throw new RuntimeException('detalle técnico secreto'));

    $r = $this->getJson('/api/v1/prueba-error-interno')->assertStatus(500)
        ->assertJsonPath('error.codigo', 'error_interno')
        ->assertJsonPath('error.mensaje', ErroresApi::MENSAJE_INTERNO);
    expect($r->json('error.folio'))->toBeString()->not->toBe('')
        ->and($r->json('error.folio'))->toBe($r->json('error.id_correlacion'))
        ->and($r->getContent())->not->toContain('secreto')->not->toContain('RuntimeException');

    $this->getJson('/api/v1/no-existe-esta-ruta')->assertNotFound()
        ->assertJsonPath('error.codigo', 'no_encontrado')
        ->assertJsonPath('error.mensaje', 'No encontramos lo que buscas. Puede que se haya borrado o que el enlace esté mal.');

    $this->getJson('/api/v1/yo')->assertUnauthorized()
        ->assertJsonPath('error.codigo', 'no_autenticado')
        ->assertJsonPath('error.mensaje', 'Tu sesión terminó. Inicia sesión de nuevo.');

    $validacion = $this->postJson('/api/v1/autenticacion/token', [])->assertStatus(422)
        ->assertJsonPath('error.codigo', 'validacion')
        ->assertJsonPath('error.errores.correo.0', 'Falta el correo electrónico.')
        ->assertJsonPath('error.errores.contrasena.0', 'Falta la contraseña.')
        ->assertJsonPath('errors.correo.0', 'Falta el correo electrónico.');
    expect($validacion->json('error.mensaje'))->toMatch('/^Falta el correo electrónico\. \(y \d+ datos más por revisar\)$/');
});
