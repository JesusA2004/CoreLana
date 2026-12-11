<?php

namespace App\Nucleo\Tenancy;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Contexto de empresa (tenant) de la solicitud, job o comando actual.
 *
 * Registrado como singleton con alcance de solicitud (scoped) para ser seguro
 * con Octane y workers de colas: se reinicia entre solicitudes/jobs.
 *
 * Contrato:
 *  - Los modelos con PerteneceAEmpresa FALLAN CERRADO si no hay empresa en contexto.
 *  - Solo el middleware de contexto, el middleware de jobs y comandos explícitos
 *    pueden fijar la empresa; nunca a partir de datos no validados del cliente.
 *  - El modo "sistema" (sin aislamiento) es solo para procesos de plataforma
 *    auditados (superadministrador, mantenimiento) y debe usarse con ejecutarComoSistema().
 */
final class ContextoEmpresa
{
    private ?int $empresaId = null;

    private bool $modoSistema = false;

    public function establecer(int $empresaId): void
    {
        $this->empresaId = $empresaId;
        $this->sincronizarSesionPostgres();
    }

    public function limpiar(): void
    {
        $this->empresaId = null;
        $this->modoSistema = false;
    }

    public function id(): ?int
    {
        return $this->empresaId;
    }

    public function idRequerido(): int
    {
        if ($this->empresaId === null) {
            throw new SinContextoEmpresa;
        }

        return $this->empresaId;
    }

    public function tiene(): bool
    {
        return $this->empresaId !== null;
    }

    public function esSistema(): bool
    {
        return $this->modoSistema;
    }

    /**
     * Ejecuta un bloque dentro del contexto de otra empresa y restaura el anterior.
     *
     * @template T
     *
     * @param  Closure(): T  $bloque
     * @return T
     */
    public function ejecutarEn(int $empresaId, Closure $bloque): mixed
    {
        $anterior = $this->empresaId;
        $anteriorSistema = $this->modoSistema;
        $this->empresaId = $empresaId;
        $this->modoSistema = false;
        $this->sincronizarSesionPostgres();

        try {
            return $bloque();
        } finally {
            $this->empresaId = $anterior;
            $this->modoSistema = $anteriorSistema;
            $this->sincronizarSesionPostgres();
        }
    }

    /**
     * Ejecuta un bloque sin aislamiento por empresa (solo procesos de plataforma).
     *
     * @template T
     *
     * @param  Closure(): T  $bloque
     * @return T
     */
    public function ejecutarComoSistema(Closure $bloque): mixed
    {
        $anterior = $this->modoSistema;
        $this->modoSistema = true;

        try {
            return $bloque();
        } finally {
            $this->modoSistema = $anterior;
        }
    }

    /**
     * Expone la empresa a PostgreSQL (variable de sesión app.empresa_id) como base
     * para Row Level Security. Ver docs/adr/0003-aislamiento-multiempresa.md.
     * Con PgBouncer en modo transacción la variable debe fijarse por transacción;
     * la autorización de negocio sigue siendo responsabilidad de Laravel.
     */
    private function sincronizarSesionPostgres(): void
    {
        if (! config('corelana.rls_habilitado', false)) {
            return;
        }

        DB::statement("select set_config('app.empresa_id', ?, false)", [(string) ($this->empresaId ?? '')]);
    }
}
