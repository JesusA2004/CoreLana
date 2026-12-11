<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\Fondeo\Enums\EstadoFuenteFondeo;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Grupos\Enums\EstadoGrupo;
use App\Dominios\Grupos\Modelos\GrupoSolidario;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Rutas\Enums\EstadoRuta;
use App\Dominios\Rutas\Modelos\Ruta;

/**
 * Valida las referencias comerciales de la solicitud a otros dominios (fuente de fondeo, grupo
 * solidario, ruta). Los modelos usan PerteneceAEmpresa: una referencia de otra empresa no existe
 * (422) y, además, la FK compuesta (empresa_id, ...) de PostgreSQL lo garantiza.
 *
 * - Fuente de fondeo: activa. La elegibilidad fina (límites, concentración, línea vigente) la
 *   evalúa Fondeo (AsignadorFuenteFondeo) y la asignación definitiva la hace Desembolsos al
 *   activar el crédito: si falla queda observación, nunca detiene el desembolso (ADR 0006).
 * - Grupo: en formación o activo y de la misma sucursal.
 * - Ruta: activa y de la misma sucursal.
 */
final class ValidadorReferenciasSolicitud
{
    public function validar(SolicitudCredito $s): void
    {
        $errores = [];

        if ($s->fuente_fondeo_id !== null) {
            /** @var FuenteFondeo|null $fuente */
            $fuente = FuenteFondeo::query()->find($s->fuente_fondeo_id);
            if ($fuente === null) {
                $errores['fuente_fondeo_uuid'] = ['La fuente de fondeo no existe en la empresa.'];
            } elseif ($fuente->estado !== EstadoFuenteFondeo::Activa) {
                $errores['fuente_fondeo_uuid'] = ['La fuente de fondeo no está activa.'];
            }
        }

        if ($s->grupo_id !== null) {
            /** @var GrupoSolidario|null $grupo */
            $grupo = GrupoSolidario::query()->find($s->grupo_id);
            if ($grupo === null) {
                $errores['grupo_uuid'] = ['El grupo no existe en la empresa.'];
            } elseif (! in_array($grupo->estado, [EstadoGrupo::Formacion, EstadoGrupo::Activo], true)) {
                $errores['grupo_uuid'] = ['El grupo no está en formación ni activo.'];
            } elseif ($grupo->sucursal_id !== $s->sucursal_id) {
                $errores['grupo_uuid'] = ['El grupo pertenece a otra sucursal.'];
            }
        }

        if ($s->ruta_id !== null) {
            /** @var Ruta|null $ruta */
            $ruta = Ruta::query()->find($s->ruta_id);
            if ($ruta === null) {
                $errores['ruta_uuid'] = ['La ruta no existe en la empresa.'];
            } elseif ($ruta->estado !== EstadoRuta::Activa) {
                $errores['ruta_uuid'] = ['La ruta no está activa.'];
            } elseif ($ruta->sucursal_id !== $s->sucursal_id) {
                $errores['ruta_uuid'] = ['La ruta pertenece a otra sucursal.'];
            }
        }

        if ($errores !== []) {
            throw ErrorOriginacion::validacion($errores);
        }
    }
}
