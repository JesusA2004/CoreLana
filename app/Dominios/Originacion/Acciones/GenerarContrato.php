<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Originacion\Catalogos;
use App\Dominios\Originacion\Enums\EstadoContrato;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\AvalSolicitud;
use App\Dominios\Originacion\Modelos\CondicionesAprobadas;
use App\Dominios\Originacion\Modelos\Contrato;
use App\Dominios\Originacion\Modelos\PlantillaContrato;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Originacion\Servicios\NumeroContrato;
use App\Dominios\Originacion\Servicios\RegistroCondicionesAprobadas;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Models\User;
use App\Nucleo\Documentos\AlmacenDocumentos;
use App\Nucleo\Documentos\EncabezadoDocumento;
use App\Nucleo\Documentos\OpcionesPdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * aprobada → contrato_generado. Elige la plantilla activa del producto (o la general de la
 * empresa; si no hay ninguna registra la de EJEMPLO), arma los datos desde el snapshot de
 * condiciones aprobadas, genera el PDF (GeneradorPdf vía AlmacenDocumentos), lo guarda en
 * empresas/{uuid}/contratos/{solicitud}/{contrato}.pdf y registra su SHA-256.
 * Con plantilla de ejemplo el PDF muestra "Plantilla de ejemplo — requiere revisión legal"
 * en el cuerpo y en el pie de cada página.
 */
final class GenerarContrato
{
    public function __construct(
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly AlmacenDocumentos $almacen,
        private readonly NumeroContrato $numeros,
    ) {}

    public function ejecutar(SolicitudCredito $s, User $usuario, ?string $numeroReca = null): Contrato
    {
        $contrato = null;
        $this->maquina->ejecutar($s, EstadoSolicitud::ContratoGenerado, $usuario, 'Contrato generado', function (SolicitudCredito $fila) use ($usuario, $numeroReca, &$contrato) {
            /** @var CondicionesAprobadas|null $condiciones */
            $condiciones = CondicionesAprobadas::query()->with(['cuotas', 'conceptos'])->where('solicitud_credito_id', $fila->id)->first();
            if ($condiciones === null) {
                throw ErrorOriginacion::conflicto('La solicitud no tiene condiciones aprobadas.', 'sin_condiciones');
            }
            if (Contrato::query()->where('solicitud_credito_id', $fila->id)->where('estado', '<>', EstadoContrato::Cancelado->value)->exists()) {
                throw ErrorOriginacion::conflicto('La solicitud ya tiene un contrato vigente.', 'contrato_existente');
            }

            $plantilla = $this->plantilla($fila);
            /** @var Sucursal $sucursal */
            $sucursal = Sucursal::query()->findOrFail($fila->sucursal_id);
            $ahora = Carbon::now();
            // Frecuencia de las condiciones aprobadas (puede venir de una contrapropuesta).
            $folio = $this->numeros->siguiente($sucursal, $condiciones->frecuencia, ProductoCrediticio::query()->find($fila->producto_crediticio_id), $ahora);
            $leyenda = $plantilla->es_ejemplo ? Catalogos::LEYENDA_PLANTILLA_EJEMPLO : null;

            $contrato = new Contrato([
                'solicitud_credito_id' => $fila->id,
                'condiciones_aprobadas_id' => $condiciones->id,
                'plantilla_contrato_id' => $plantilla->id,
                'version_plantilla' => $plantilla->version,
                'plantilla_ejemplo' => $plantilla->es_ejemplo,
                'numero_reca' => $numeroReca,
                'estado' => EstadoContrato::Generado,
                'generado_por' => $usuario->id,
                'generado_en' => $ahora,
            ]);
            $contrato->setAttribute('uuid', (string) Str::uuid7());
            $contrato->numero_contrato = $folio;

            $datos = EncabezadoDocumento::datos('Contrato de crédito', $folio, null, $leyenda) + $this->datos($fila, $condiciones, $plantilla, $numeroReca);
            $ruta = AlmacenDocumentos::ruta('contratos', $fila->uuid, $contrato->uuid.'.pdf');
            $documento = $this->almacen->generar('contrato', $plantilla->vista, $datos, OpcionesPdf::carta($leyenda), $ruta, $fila, $usuario->id);

            $contrato->fill([
                'documento_generado_id' => $documento->id,
                'hash_sha256' => $documento->hash_sha256,
                'disco' => $documento->disco,
                'ruta' => $documento->ruta,
            ])->save();

            return ['contrato_uuid' => $contrato->uuid, 'numero_contrato' => $folio, 'hash_sha256' => $documento->hash_sha256, 'plantilla' => $plantilla->codigo.'@'.$plantilla->version];
        });

        /** @var Contrato $contrato */
        return $contrato;
    }

    private function plantilla(SolicitudCredito $s): PlantillaContrato
    {
        /** @var PlantillaContrato|null $p */
        $p = PlantillaContrato::query()->where('activa', true)
            ->where(fn ($q) => $q->where('producto_crediticio_id', $s->producto_crediticio_id)->orWhereNull('producto_crediticio_id'))
            ->orderByRaw('producto_crediticio_id IS NULL')
            ->first();

        return $p ?? PlantillaContrato::create([
            'producto_crediticio_id' => null,
            'codigo' => PlantillaContrato::CODIGO_EJEMPLO,
            'version' => PlantillaContrato::VERSION_EJEMPLO,
            'vista' => PlantillaContrato::VISTA_EJEMPLO,
            'es_ejemplo' => true,
            'activa' => true,
        ]);
    }

    /**
     * Datos de la vista (todo formateado; la vista no calcula).
     *
     * @return array<string, mixed>
     */
    private function datos(SolicitudCredito $s, CondicionesAprobadas $c, PlantillaContrato $p, ?string $numeroReca): array
    {
        $s->loadMissing(['producto', 'sucursal']);
        $avales = AvalSolicitud::query()->with('persona')->where('solicitud_credito_id', $s->id)->where('vigente', true)->get();
        /** @var Persona $titular */
        $titular = Persona::query()->findOrFail($s->persona_id);

        return [
            'contrato' => [
                'plantilla' => $p->codigo,
                'version_plantilla' => $p->version,
                'es_ejemplo' => $p->es_ejemplo,
                'numero_reca' => $numeroReca,
                'solicitud_folio' => $s->folio,
                'producto' => $s->producto->nombre,
                'sucursal' => $s->sucursal->nombre,
                'origen_credito' => $s->origen_credito,
            ],
            'titular' => ['nombre' => $titular->nombre_completo],
            'avales' => $avales->map(fn (AvalSolicitud $a) => ['nombre' => $a->persona->nombre_completo, 'tipo' => $a->tipo])->values()->all(),
            'condiciones' => RegistroCondicionesAprobadas::aArreglo($c),
        ];
    }
}
