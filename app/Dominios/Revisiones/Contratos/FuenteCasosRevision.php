<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Contratos;

use App\Dominios\Revisiones\Datos\AccionCaso;
use App\Dominios\Revisiones\Datos\CasoFuente;
use App\Dominios\Revisiones\Datos\FiltroCasosFuente;
use App\Dominios\Revisiones\Datos\ResultadoResolucion;
use App\Models\User;
use App\Nucleo\Outbox\EventoOutbox;

/**
 * Fuente de casos de la bandeja de revisiones. La implementa el DOMINIO DUEÑO del pendiente, en
 * app/Dominios/<Dueño>/Revisiones/, y se registra con la etiqueta ETIQUETA en AppServiceProvider.
 *
 * Reglas:
 *  - La verdad está en la tabla del dueño: la bandeja solo indexa (casos_revision) lo que caso()/pendientes()
 *    reportan y vuelve a leer caso() tras cada acción para saber si el pendiente quedó atendido.
 *  - resolver() DELEGA en los servicios existentes del dueño y verifica el permiso del dueño (además del
 *    permiso revisiones.caso.resolver que ya verificó la bandeja). Nunca reimplementa la lógica del dueño.
 *  - Todo con la empresa en contexto (los modelos del dueño fallan cerrado sin ella).
 *  - Sin PII en resumen/motivo/referencias (solo códigos, folios y uuids).
 */
interface FuenteCasosRevision
{
    public const ETIQUETA = 'revisiones.fuentes';

    /** Tipo de caso, estable y único: <dominio>.<pendiente> (p. ej. pagos.pago_en_revision). */
    public function tipo(): string;

    public function descripcion(): string;

    /** SLA (horas) si la empresa no configuró una política para el tipo. */
    public function slaHorasPorOmision(): int;

    /**
     * Eventos outbox del dueño que crean, actualizan o cierran casos de esta fuente.
     *
     * @return list<string>
     */
    public function eventos(): array;

    /** uuid de la fuente a partir de un evento de eventos() (null = el evento no corresponde a esta fuente). */
    public function fuenteDesdeEvento(EventoOutbox $evento): ?string;

    /**
     * Pendientes actuales (cursor: debe iterar perezosamente, p. ej. lazyById()).
     *
     * @return iterable<CasoFuente>
     */
    public function pendientes(FiltroCasosFuente $filtro): iterable;

    /** Estado actual de un registro (pendiente o no). null si no existe en la empresa en contexto. */
    public function caso(string $fuenteUuid): ?CasoFuente;

    /**
     * Detalle para la mesa de control: datos del registro y enlaces por uuid (nunca ids internos ni PII completa).
     *
     * @return array<string, mixed>
     */
    public function detalle(string $fuenteUuid): array;

    /**
     * Acciones disponibles para el caso en su estado actual.
     *
     * @return list<AccionCaso>
     */
    public function acciones(CasoFuente $caso): array;

    /**
     * Ejecuta la acción delegando en el dominio dueño. Lanza las excepciones del dueño (ExcepcionApi,
     * AuthorizationException) si no procede; la bandeja no cierra el caso en ese supuesto.
     *
     * @param  array<string, mixed>  $datos  ya validados con AccionCaso::$reglas
     */
    public function resolver(CasoFuente $caso, string $accion, array $datos, User $usuario): ResultadoResolucion;
}
