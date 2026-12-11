<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\Originacion\Datos\Verificacion;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Enums\MomentoVerificacion;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\AvalSolicitud;
use App\Dominios\Originacion\Modelos\CondicionesAprobadas;
use App\Dominios\Originacion\Modelos\Contrapropuesta;
use App\Dominios\Originacion\Modelos\ExcepcionPolitica;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Personas\Servicios\ConflictosDeInteres;
use App\Dominios\Productos\Datos\SolicitudSimulacion;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Servicios\ConsultaConfiguracionProducto;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Reglas comunes a toda decisión de aprobación (persona facultada, comité, contrapropuesta,
 * excepción de política):
 *
 *  - Segregación: Autorizador::verificarAprobacion(aprobador, capturista, permiso, ámbito, monto)
 *    y además ningún participante (capturista, ejecutivo, gestor, promotor, coordinador, analista)
 *    puede aprobar/votar/exceptuar su propia solicitud.
 *  - Conflicto de interés: el aprobador no puede ser el titular ni un aval (ConflictosDeInteres).
 *  - Condiciones efectivas: las de la solicitud o, tras aceptar una contrapropuesta, las de ésta.
 *  - Verificaciones previas a aprobar: rechazos impiden; observaciones exigen excepción autorizada
 *    en la ronda de aprobación vigente.
 */
final class ControlAprobacion
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ConflictosDeInteres $conflictos,
        private readonly VerificadorSolicitud $verificador,
        private readonly SimuladorOriginacion $simulador,
        private readonly RegistroCondicionesAprobadas $registro,
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly ConsultaConfiguracionProducto $productos,
    ) {}

    /**
     * @throws AuthorizationException
     */
    public function exigirFacultad(User $aprobador, SolicitudCredito $s, string $permiso, ?BigDecimal $monto): void
    {
        if (in_array($aprobador->id, $s->participantes(), true)) {
            throw new AuthorizationException('Segregación de funciones: quien interviene en la originación no puede aprobar ni votar la solicitud.');
        }

        $personas = [$s->persona_id, ...AvalSolicitud::query()->where('solicitud_credito_id', $s->id)->where('vigente', true)->pluck('persona_id')->map(fn ($id) => (int) $id)->all()];
        foreach ($personas as $personaId) {
            if ($this->conflictos->usuarioEsTitular($aprobador, $personaId)) {
                throw new AuthorizationException('Conflicto de interés: el aprobador es titular o aval de la solicitud.');
            }
        }

        $this->autorizador->verificarAprobacion($aprobador, $s->capturado_por, $permiso, AmbitoSolicitud::de($s), $monto);
    }

    public function contrapropuestaVigente(SolicitudCredito $s): ?Contrapropuesta
    {
        if ($s->ronda_aprobacion < 2) {
            return null;
        }

        /** @var Contrapropuesta|null */
        return Contrapropuesta::query()->where('solicitud_credito_id', $s->id)->where('estado', 'aceptada')->latest('id')->first();
    }

    public function datosEfectivos(SolicitudCredito $s): SolicitudSimulacion
    {
        $c = $this->contrapropuestaVigente($s);
        if ($c === null) {
            return $this->verificador->datosSimulacion($s);
        }

        return $this->verificador->datosSimulacion(
            $s,
            $c->monto,
            $c->plazo,
            $c->frecuencia,
            DateTimeImmutable::createFromInterface($c->fecha_desembolso_estimada),
            $c->fecha_primer_pago_estimada === null ? null : DateTimeImmutable::createFromInterface($c->fecha_primer_pago_estimada),
            $c->periodos_gracia,
        );
    }

    /**
     * @return list<Verificacion>
     */
    public function verificaciones(SolicitudCredito $s, ?User $usuario, MomentoVerificacion $momento = MomentoVerificacion::Aprobacion): array
    {
        return $this->verificador->verificar($s, $this->version($s), $momento, $usuario === null ? [] : [$usuario], $this->datosEfectivos($s));
    }

    /**
     * Pre-chequeo fuera de la transacción de la operación: si hay rechazos, deja registrado
     * el resultado (confirmado) y lanza 422.
     */
    public function prevalidar(SolicitudCredito $s, ?User $usuario, MomentoVerificacion $momento = MomentoVerificacion::Aprobacion): void
    {
        $verificaciones = $this->verificaciones($s, $usuario, $momento);
        foreach ($verificaciones as $v) {
            if ($v->rechaza()) {
                $this->verificador->registrar($verificaciones, $s->id, $s->cliente_id, $momento, $usuario?->id);
                VerificadorSolicitud::exigirSinRechazos($verificaciones);
            }
        }
    }

    /**
     * @param  list<Verificacion>  $verificaciones
     */
    public function exigirVerificaciones(SolicitudCredito $s, array $verificaciones): void
    {
        VerificadorSolicitud::exigirSinRechazos($verificaciones);

        $exceptuadas = ExcepcionPolitica::query()->where('solicitud_credito_id', $s->id)->where('ronda_aprobacion', $s->ronda_aprobacion)
            ->pluck('tipo')->map(fn ($t) => $t instanceof \BackedEnum ? $t->value : (string) $t)->all();

        $faltantes = [];
        foreach ($verificaciones as $v) {
            $tipo = $v->tipo->excepcion();
            if ($v->observa() && $tipo !== null && ! in_array($tipo->value, $exceptuadas, true)) {
                $faltantes[$tipo->value] = $v->mensajes;
            }
        }

        if ($faltantes !== []) {
            throw ErrorOriginacion::validacion($faltantes, 'La solicitud incumple políticas que requieren una excepción autorizada antes de aprobar.', 'excepcion_requerida');
        }
    }

    /**
     * Aprobación final: simula con la versión de la solicitud, guarda el snapshot inmutable de
     * condiciones y transita a aprobada. La fila debe estar bloqueada.
     *
     * @param  array<string, mixed>  $metadatos
     */
    public function aprobar(SolicitudCredito $fila, ?User $aprobador, string $instancia, string $motivo, array $metadatos = []): CondicionesAprobadas
    {
        $this->maquina->exigirTransicion($fila, EstadoSolicitud::Aprobada);
        $version = $this->version($fila);
        $datos = $this->datosEfectivos($fila);

        $errores = $this->simulador->errores($version, $datos);
        $rangos = array_filter($errores, fn ($k) => ! str_starts_with((string) $k, 'cliente.'), ARRAY_FILTER_USE_KEY);
        if ($rangos !== []) {
            throw ErrorOriginacion::validacion($rangos, 'Las condiciones no cumplen los rangos de la versión del producto.', 'rangos_producto');
        }

        $simulacion = $this->simulador->simular($version, $datos);
        $condiciones = $this->registro->registrar($fila, $simulacion, $instancia, $aprobador?->id, $this->contrapropuestaVigente($fila));
        $this->maquina->aplicar($fila, EstadoSolicitud::Aprobada, $aprobador, $motivo, $metadatos + ['condiciones_aprobadas_uuid' => $condiciones->uuid, 'instancia' => $instancia]);

        return $condiciones;
    }

    public function version(SolicitudCredito $s): VersionProducto
    {
        return $this->productos->versionCompleta($s->version_producto_id);
    }
}
