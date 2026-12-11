<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Enums\EstadoCobertura;
use App\Dominios\Rutas\Enums\EstadoRuta;
use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Dominios\Rutas\Modelos\CoberturaRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Contrato de consulta de coberturas (gestor volante) para jornadas, el paquete offline (Sincronización)
 * y Pagos/Cobranza ("quién cobró bajo qué ruta/cobertura").
 *
 * Vigente = autorizada + estado programada|activa + instante ∈ [desde, hasta).
 */
final class ResolutorCoberturaRuta
{
    public function coberturaVigente(Ruta|int $ruta, DateTimeInterface $instante): ?CoberturaRuta
    {
        /** @var CoberturaRuta|null $cobertura */
        $cobertura = $this->vigentes($instante, $instante)
            ->where('ruta_id', $ruta instanceof Ruta ? $ruta->id : $ruta)
            ->orderByDesc('desde')
            ->first();

        return $cobertura;
    }

    /**
     * ¿El usuario es el volante de una cobertura vigente de la ruta en ese instante?
     */
    public function coberturaDeVolante(Ruta $ruta, int $usuarioId, DateTimeInterface $instante): ?CoberturaRuta
    {
        $cobertura = $this->coberturaVigente($ruta, $instante);

        return $cobertura !== null && $cobertura->gestor_volante_id === $usuarioId ? $cobertura : null;
    }

    /**
     * El gestor fijo (titular/suplente) está suspendido en la ruta si hay una cobertura vigente cuyo
     * motivo implica ausencia y él es el gestor ausente.
     */
    public function gestorSuspendido(Ruta $ruta, int $usuarioId, DateTimeInterface $instante): bool
    {
        $cobertura = $this->coberturaVigente($ruta, $instante);

        return $cobertura !== null && $cobertura->motivo->implicaAusencia()
            && ($cobertura->gestor_titular_id === $usuarioId || ($cobertura->gestor_titular_id === null && $ruta->gestor_titular_id === $usuarioId));
    }

    /**
     * Gestor que OPERA la ruta en un instante: el volante si hay cobertura vigente; si no, el titular
     * vigente del historial. ("Quién cobró" se resuelve con jornada.usuario_id/cobertura_id.)
     */
    public function gestorOperativo(Ruta $ruta, DateTimeInterface $instante): ?int
    {
        $cobertura = $this->coberturaVigente($ruta, $instante);

        if ($cobertura !== null) {
            return $cobertura->gestor_volante_id;
        }

        return app(ServicioRutas::class)->gestorVigente($ruta, $instante, RolAsignacionRuta::Titular);
    }

    /**
     * Rutas que el usuario puede operar en el día (zona horaria de la empresa): las propias (titular o
     * suplente) que no estén suspendidas por su ausencia + las que cubre como volante.
     *
     * @return list<array{ruta: Ruta, rol: RolAsignacionRuta, cobertura: CoberturaRuta|null}>
     */
    public function rutasQueOperaHoy(User $usuario, ?DateTimeInterface $instante = null): array
    {
        $ahora = CarbonImmutable::instance($instante ?? CarbonImmutable::now());
        $zona = (string) (DB::table('empresas')->where('id', app(ContextoEmpresa::class)->idRequerido())->value('zona_horaria') ?: 'UTC');
        $inicioDia = $ahora->setTimezone($zona)->startOfDay();
        $finDia = $inicioDia->addDay();
        $resultado = [];

        $coberturasDelDia = $this->vigentes($inicioDia, $finDia)->get();

        $propias = Ruta::query()->where('estado', EstadoRuta::Activa->value)
            ->where(fn ($q) => $q->where('gestor_titular_id', $usuario->id)->orWhere('gestor_suplente_id', $usuario->id))
            ->orderBy('clave')->get();

        foreach ($propias as $ruta) {
            $ausencia = $coberturasDelDia->first(fn (CoberturaRuta $c) => $c->ruta_id === $ruta->id && $c->motivo->implicaAusencia()
                && ($c->gestor_titular_id ?? $ruta->gestor_titular_id) === $usuario->id
                && $c->desde->lessThanOrEqualTo($inicioDia) && ($c->hasta === null || $c->hasta->greaterThanOrEqualTo($finDia)));

            if ($ausencia === null) {
                $resultado[] = ['ruta' => $ruta, 'rol' => $ruta->gestor_titular_id === $usuario->id ? RolAsignacionRuta::Titular : RolAsignacionRuta::Suplente, 'cobertura' => null];
            }
        }

        foreach ($coberturasDelDia->where('gestor_volante_id', $usuario->id) as $cobertura) {
            $ruta = Ruta::query()->whereKey($cobertura->ruta_id)->where('estado', EstadoRuta::Activa->value)->first();

            if ($ruta !== null) {
                $resultado[] = ['ruta' => $ruta, 'rol' => RolAsignacionRuta::Volante, 'cobertura' => $cobertura];
            }
        }

        return $resultado;
    }

    /**
     * Coberturas autorizadas programadas/activas que se traslapan con [desde, hasta].
     *
     * @return Builder<CoberturaRuta>
     */
    private function vigentes(DateTimeInterface $desde, DateTimeInterface $hasta): Builder
    {
        return CoberturaRuta::query()
            ->whereNotNull('autorizada_por')
            ->whereIn('estado', [EstadoCobertura::Programada->value, EstadoCobertura::Activa->value])
            ->where('desde', '<=', $hasta)
            ->where(fn ($q) => $q->whereNull('hasta')->orWhere('hasta', '>', $desde));
    }
}
