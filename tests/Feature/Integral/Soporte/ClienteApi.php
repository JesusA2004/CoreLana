<?php

/*
| Pruebas integrales (tests/Feature/Integral): cliente HTTP que se comporta como una app real.
|
| - Inicia sesión con POST /api/v1/autenticacion/token (correo + contraseña + dispositivo) y guarda el token por usuario.
| - Cada solicitud olvida los guards cacheados (Sanctum los conserva entre llamadas dentro de una prueba).
| - Las operaciones POST llevan Idempotency-Key nueva salvo que se indique una (para probar reenvíos).
|
| El ÚNICO aprovisionamiento fuera de la API es el de plataforma: crear la empresa, sincronizar el catálogo de
| permisos + roles base (lo hace `php artisan corelana:permisos:sincronizar --roles-base`) y el primer
| administrador de la empresa. Todo lo demás se hace por /api/v1.
*/

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Acciones\ConfigurarLimiteAutorizacion;
use App\Dominios\Seguridad\Acciones\CrearRolesBaseEmpresa;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Models\User;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

if (! class_exists('ClienteApiIntegral')) {
    final class ClienteApiIntegral
    {
        /** @var array<string, string> token por "usuarioId:empresaId" */
        private array $tokens = [];

        /** @var array<string, string> dispositivo estable por usuario */
        private array $dispositivos = [];

        private ?User $usuario = null;

        /** @var array<int, string> contraseña por usuario (por omisión 'password' de la fábrica) */
        private array $contrasenas = [];

        private ?Empresa $empresa = null;

        public function __construct(private readonly TestCase $prueba) {}

        public function como(User $usuario, Empresa $empresa): self
        {
            $this->usuario = $usuario;
            $this->empresa = $empresa;

            return $this;
        }

        public function contrasena(User $usuario, string $contrasena): self
        {
            $this->contrasenas[$usuario->id] = $contrasena;

            return $this;
        }

        public function token(User $usuario, Empresa $empresa): string
        {
            $llave = $usuario->id.':'.$empresa->id;

            if (! isset($this->tokens[$llave])) {
                $this->dispositivos[$llave] ??= 'integral-'.Str::lower(Str::random(24));
                app('auth')->forgetGuards();
                $r = $this->prueba->postJson('/api/v1/autenticacion/token', [
                    'correo' => $usuario->email,
                    'contrasena' => $this->contrasenas[$usuario->id] ?? 'password',
                    'empresa' => $empresa->uuid,
                    'dispositivo' => ['identificador' => $this->dispositivos[$llave], 'plataforma' => 'android', 'nombre' => 'Equipo integral'],
                ]);
                if ($r->status() !== 201) {
                    throw new RuntimeException('No se pudo iniciar sesión: '.$r->getContent());
                }
                $this->tokens[$llave] = (string) $r->json('data.token');
            }

            return $this->tokens[$llave];
        }

        /** Descarta el token guardado (p. ej. tras una baja) para forzar un nuevo inicio de sesión. */
        public function olvidar(User $usuario, Empresa $empresa): void
        {
            unset($this->tokens[$usuario->id.':'.$empresa->id]);
        }

        /**
         * @param  array<string, mixed>  $datos
         */
        public function post(string $uri, array $datos = [], ?string $idem = null): TestResponse
        {
            return $this->llamar('POST', $uri, $datos, ['Idempotency-Key' => $idem ?? (string) Str::uuid7()]);
        }

        /** POST sin Idempotency-Key. */
        public function postSin(string $uri, array $datos = []): TestResponse
        {
            return $this->llamar('POST', $uri, $datos);
        }

        public function get(string $uri): TestResponse
        {
            return $this->llamar('GET', $uri);
        }

        /** @param array<string, mixed> $datos */
        public function patch(string $uri, array $datos = []): TestResponse
        {
            return $this->llamar('PATCH', $uri, $datos, ['Idempotency-Key' => (string) Str::uuid7()]);
        }

        /** @param array<string, mixed> $datos */
        public function put(string $uri, array $datos = []): TestResponse
        {
            return $this->llamar('PUT', $uri, $datos, ['Idempotency-Key' => (string) Str::uuid7()]);
        }

        public function delete(string $uri): TestResponse
        {
            return $this->llamar('DELETE', $uri);
        }

        /**
         * @param  array<string, mixed>  $datos
         * @param  array<string, string>  $extra
         */
        private function llamar(string $metodo, string $uri, array $datos = [], array $extra = []): TestResponse
        {
            if ($this->usuario === null || $this->empresa === null) {
                throw new LogicException('Use como($usuario, $empresa) antes de llamar la API.');
            }
            $token = $this->token($this->usuario, $this->empresa);
            app('auth')->forgetGuards();

            return $this->prueba->json($metodo, '/api/v1/'.ltrim($uri, '/'), $datos, ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'] + $extra);
        }
    }
}

/**
 * Aprovisionamiento de plataforma: empresa activa, catálogo de permisos + roles base y un administrador
 * (rol base administrador_empresa con asignación de nivel empresa).
 *
 * @return array{empresa: Empresa, admin: User}
 */
function plataformaEmpresa(string $nombre = 'Financiera Integral'): array
{
    $empresa = Empresa::factory()->create(['nombre_comercial' => $nombre.' '.Str::random(4)]);
    Artisan::call('corelana:permisos:sincronizar');
    app(CrearRolesBaseEmpresa::class)->ejecutar($empresa);

    $admin = User::factory()->create(['name' => 'Admin '.$nombre]);
    $rol = enEmpresa($empresa, fn () => Rol::query()->where('name', 'administrador_empresa')->where('empresa_id', $empresa->id)->firstOrFail());
    asignarAmbito($admin, $empresa, null, $rol);

    // Los límites del rol administrador_empresa solo los fija la plataforma (rol protegido).
    enEmpresa($empresa, function () use ($rol): void {
        foreach (DB::table('permissions')->where('por_monto', true)->whereIn('id', DB::table('role_has_permissions')->where('role_id', $rol->id)->select('permission_id'))->pluck('name') as $permiso) {
            app(ConfigurarLimiteAutorizacion::class)->ejecutar((string) $permiso, BigDecimal::of('1000000.00'), $rol);
        }
    });

    return ['empresa' => $empresa, 'admin' => $admin];
}

/** Usuario de plataforma (cuenta de acceso). Su rol y ámbito se asignan por la API de Seguridad. */
function cuentaUsuario(string $nombre): User
{
    return User::factory()->create(['name' => $nombre]);
}

/** Publica los eventos pendientes del outbox (el relevo programado) hasta vaciarlo. */
function relevarOutbox(): int
{
    $total = 0;
    for ($i = 0; $i < 20; $i++) {
        Artisan::call('corelana:outbox:publicar');
        $pendientes = (int) DB::table('eventos_outbox')->whereNull('publicado_en')->where(fn ($q) => $q->whereNull('reintentar_despues_de')->orWhere('reintentar_despues_de', '<=', now()))->count();
        $total++;
        if ($pendientes === 0) {
            break;
        }
    }

    return $total;
}

/** Eventos del outbox que fallaron al consumirse (deben ser cero en un flujo sano). */
function eventosConError(): array
{
    return DB::table('eventos_outbox')->whereNotNull('ultimo_error')->get(['tipo', 'ultimo_error'])
        ->map(fn ($e) => $e->tipo.': '.mb_substr((string) $e->ultimo_error, 0, 300))->all();
}

/**
 * La conexión `reportes` (réplica) es otro PDO y no vería la transacción de RefreshDatabase: en pruebas usa el
 * mismo PDO (en producción apunta a la réplica).
 */
function compartirConexionReportes(): void
{
    $pdo = DB::connection()->getPdo();
    DB::connection('reportes')->setPdo($pdo)->setReadPdo($pdo);
}
