<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Servicios;

use App\Dominios\Personas\Servicios\HasherPii;
use App\Dominios\Riesgos\Enums\TipoListaControl;
use App\Dominios\Riesgos\Excepciones\ErrorRiesgos;
use App\Dominios\Riesgos\Modelos\ListaControl;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use SplFileObject;

/**
 * Importa una lista de control desde CSV (encabezado obligatorio; separador "," o ";"; UTF-8 o
 * Latin-1). Columnas: nombre (obligatoria), fecha_nacimiento (AAAA-MM-DD o DD/MM/AAAA), curp, rfc,
 * alias, referencia, pais, programa. CURP/RFC se guardan SOLO como HMAC por empresa (mismo esquema
 * que personas_fisicas, para cruzar sin descifrar). Lectura en streaming e inserción por lotes.
 * Al terminar criba a todas las personas de la empresa contra la lista (coincidencias pendientes).
 */
final class ImportadorListaControl
{
    private const LOTE = 500;

    private const MAX_ERRORES_REPORTADOS = 20;

    public function __construct(
        private readonly HasherPii $hasher,
        private readonly CribadoListas $cribado,
        private readonly Auditoria $auditoria,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @return array{lista: ListaControl, errores: list<array{linea: int, motivo: string}>, coincidencias: int}
     */
    public function importar(string $rutaArchivo, string $nombreArchivo, TipoListaControl $tipo, string $nombre, ?string $fuente, int $usuarioId): array
    {
        $empresaId = $this->contexto->idRequerido();
        $sha = (string) hash_file('sha256', $rutaArchivo);

        return DB::transaction(function () use ($rutaArchivo, $nombreArchivo, $tipo, $nombre, $fuente, $usuarioId, $empresaId, $sha) {
            $lista = ListaControl::create([
                'tipo' => $tipo, 'nombre' => $nombre, 'fuente' => $fuente, 'archivo_nombre' => mb_substr($nombreArchivo, 0, 255),
                'archivo_sha256' => $sha, 'activa' => true, 'importada_por' => $usuarioId, 'importada_en' => CarbonImmutable::now(),
            ]);

            $archivo = new SplFileObject($rutaArchivo, 'r');
            $primera = (string) $archivo->fgets();
            $primera = (string) preg_replace('/^\xEF\xBB\xBF/', '', $primera);
            $separador = substr_count($primera, ';') > substr_count($primera, ',') ? ';' : ',';
            $encabezado = array_map(fn ($c) => strtolower(trim((string) $c)), str_getcsv($this->utf8($primera), $separador, '"', ''));
            if (! in_array('nombre', $encabezado, true)) {
                throw new ErrorRiesgos('csv_invalido', 'El archivo debe tener encabezado con la columna "nombre".');
            }

            $lote = [];
            $total = 0;
            $rechazados = 0;
            $errores = [];
            $linea = 1;
            $ahora = CarbonImmutable::now();
            while (! $archivo->eof()) {
                $texto = $archivo->fgets();
                $linea++;
                if (trim($texto) === '') {
                    continue;
                }
                $celdas = str_getcsv($this->utf8($texto), $separador, '"', '');
                $fila = [];
                foreach ($encabezado as $i => $col) {
                    $fila[$col] = isset($celdas[$i]) ? trim((string) $celdas[$i]) : '';
                }

                $registro = $this->registro($fila, $empresaId, $lista->id, $ahora);
                if (is_string($registro)) {
                    $rechazados++;
                    if (count($errores) < self::MAX_ERRORES_REPORTADOS) {
                        $errores[] = ['linea' => $linea, 'motivo' => $registro];
                    }

                    continue;
                }
                $lote[] = $registro;
                $total++;
                if (count($lote) >= self::LOTE) {
                    DB::table('registros_lista_control')->insert($lote);
                    $lote = [];
                }
            }
            if ($lote !== []) {
                DB::table('registros_lista_control')->insert($lote);
            }
            if ($total === 0) {
                throw new ErrorRiesgos('csv_sin_registros', 'El archivo no contiene registros válidos.', ['errores' => $errores]);
            }

            $lista->forceFill(['total_registros' => $total, 'registros_rechazados' => $rechazados])->save();
            $coincidencias = $this->cribado->cribar($lista->id, null);

            $this->auditoria->registrar('riesgos.lista.importada', $lista, null, [
                'tipo' => $tipo->value, 'nombre' => $nombre, 'archivo_sha256' => $sha,
                'total_registros' => $total, 'registros_rechazados' => $rechazados, 'coincidencias' => $coincidencias,
            ]);

            return ['lista' => $lista, 'errores' => $errores, 'coincidencias' => $coincidencias];
        });
    }

    /**
     * @param  array<string, string>  $f
     * @return array<string, mixed>|string Registro a insertar o motivo de rechazo (sin PII)
     */
    private function registro(array $f, int $empresaId, int $listaId, CarbonImmutable $ahora): array|string
    {
        $nombre = trim((string) preg_replace('/\s+/', ' ', str_replace(',', ' ', $f['nombre'] ?? '')));
        if ($nombre === '' || mb_strlen($nombre) > 400) {
            return 'nombre vacío o demasiado largo';
        }
        $fecha = null;
        $textoFecha = $f['fecha_nacimiento'] ?? '';
        if ($textoFecha !== '') {
            $fecha = self::fecha($textoFecha);
            if ($fecha === null) {
                return 'fecha_nacimiento inválida';
            }
        }
        $curp = HasherPii::normalizar($f['curp'] ?? '');
        $rfc = HasherPii::normalizar($f['rfc'] ?? '');
        if ($curp !== '' && ! preg_match('/^[A-Z]{4}\d{6}[HMX][A-Z]{5}[A-Z0-9]\d$/', $curp)) {
            return 'curp con formato inválido';
        }

        $datos = array_filter([
            'alias' => $f['alias'] ?? null, 'pais' => $f['pais'] ?? null, 'programa' => $f['programa'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');

        return [
            'empresa_id' => $empresaId,
            'lista_control_id' => $listaId,
            'nombre' => $nombre,
            'nombre_normalizado' => HasherPii::nombreBusqueda($nombre),
            'fecha_nacimiento' => $fecha,
            'curp_hash' => $curp !== '' ? $this->hasher->hash('curp', $curp, $empresaId) : null,
            'rfc_hash' => $rfc !== '' ? $this->hasher->hash('rfc', $rfc, $empresaId) : null,
            'referencia_externa' => ($f['referencia'] ?? '') !== '' ? mb_substr($f['referencia'], 0, 120) : null,
            'datos' => $datos === [] ? null : json_encode($datos, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'created_at' => $ahora,
        ];
    }

    private static function fecha(string $texto): ?string
    {
        foreach (['Y-m-d', 'd/m/Y'] as $formato) {
            $d = \DateTimeImmutable::createFromFormat('!'.$formato, $texto);
            if ($d !== false && $d->format($formato) === $texto) {
                return $d->format('Y-m-d');
            }
        }

        return null;
    }

    private function utf8(string $texto): string
    {
        return mb_check_encoding($texto, 'UTF-8') ? $texto : mb_convert_encoding($texto, 'UTF-8', 'ISO-8859-1');
    }
}
