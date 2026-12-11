<?php

namespace App\Dominios\Originacion\Modelos;

use App\Dominios\Originacion\Enums\SentidoVoto;
use App\Nucleo\Identificadores\TieneUuidPublico;
use App\Nucleo\Tenancy\PerteneceAEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * Voto inmutable de un miembro sobre un punto de agenda.
 *
 * @property int $id
 * @property string $uuid
 * @property int $empresa_id
 * @property int $solicitud_sesion_comite_id
 * @property int $miembro_comite_id
 * @property int $usuario_id
 * @property SentidoVoto $voto
 * @property string|null $comentario
 * @property CarbonImmutable $votado_en
 */
class VotoComite extends Model
{
    use PerteneceAEmpresa, TieneUuidPublico;

    public $timestamps = false;

    protected $table = 'votos_comite';

    protected $guarded = ['id', 'uuid', 'empresa_id'];

    protected function casts(): array
    {
        return ['voto' => SentidoVoto::class, 'votado_en' => 'datetime'];
    }
}
