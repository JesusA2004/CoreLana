<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Servicios;

use App\Dominios\Impresion\Excepciones\DisenoInvalido;
use App\Dominios\Impresion\Modelos\RecursoTicket;

/**
 * Validador estricto de la especificación de diseño de ticket, versión 1 (esquema
 * equivalente a resources/js/lib/ticket/tipos.ts). Rechaza claves desconocidas, bloques
 * fuera de la lista, variables fuera del catálogo, condiciones fuera del conjunto cerrado,
 * valores fuera de rango y recursos inexistentes o más anchos que el papel.
 */
final class ValidadorDiseno
{
    public const VERSION = 1;

    public const MAX_BYTES = 65536;

    public const MAX_BLOQUES = 100;

    public const MAX_PROFUNDIDAD_CONDICION = 4;

    /** Capacidad en bytes del QR versión 10-M (límite del motor). */
    public const MAX_BYTES_QR = 213;

    /** @var array<int, int> */
    public const ANCHO_PX = [58 => 384, 80 => 576];

    private const PATRON_MARCADOR = '/\{\{\s*([a-z_]+(?:\.[a-z_]+)*)\s*\}\}/';

    private const CLAVES_COMUNES = ['id', 'tipo', 'estilo', 'visible_si'];

    /** @var array<string, list<string>> */
    private const CLAVES_BLOQUE = [
        'texto' => ['contenido'],
        'legal' => ['contenido'],
        'campo' => ['etiqueta', 'valor', 'valor_negrita'],
        'imagen' => ['recurso'],
        'separador' => ['linea'],
        'tabla' => ['origen', 'encabezado', 'columnas'],
        'qr' => ['contenido', 'modulo'],
        'codigo_barras' => ['contenido', 'alto', 'modulo', 'mostrar_texto'],
        'espacio' => ['alto'],
        'firma' => ['leyenda'],
    ];

    /** @var list<array{ruta: string, mensaje: string}> */
    private array $errores = [];

    /** @var array<string, string> ruta → uuid */
    private array $recursos = [];

    /**
     * Valida y devuelve el diseño. Lanza DisenoInvalido con la lista de errores.
     *
     * @param  bool  $permitirRecursosEliminados  true al restaurar versiones antiguas (sus archivos se conservan)
     * @return array<string, mixed>
     */
    public function validar(mixed $diseno, ?int $anchoPapel = null, bool $permitirRecursosEliminados = false): array
    {
        $this->errores = [];
        $this->recursos = [];

        if (! is_array($diseno) || array_is_list($diseno)) {
            throw new DisenoInvalido([['ruta' => '$', 'mensaje' => 'El diseño debe ser un objeto.']]);
        }
        $bytes = strlen((string) json_encode($diseno));
        if ($bytes > self::MAX_BYTES) {
            throw new DisenoInvalido([['ruta' => '$', 'mensaje' => 'El diseño excede '.self::MAX_BYTES.' bytes.']]);
        }

        $this->claves($diseno, ['version', 'ancho_papel', 'margen', 'fondo', 'bloques'], '$');
        if (($diseno['version'] ?? null) !== self::VERSION) {
            $this->error('version', 'Versión de especificación no soportada (se espera 1).');
        }
        $ancho = $diseno['ancho_papel'] ?? null;
        if (! in_array($ancho, [58, 80], true)) {
            $this->error('ancho_papel', 'El ancho de papel debe ser 58 u 80.');
            $ancho = 58;
        } elseif ($anchoPapel !== null && $ancho !== $anchoPapel) {
            $this->error('ancho_papel', 'El ancho del diseño no coincide con el de la plantilla.');
        }
        $anchoPx = self::ANCHO_PX[(int) $ancho];

        $margenTotal = 0;
        if (array_key_exists('margen', $diseno)) {
            $margen = $diseno['margen'];
            if ($this->objeto($margen, 'margen')) {
                /** @var array<string, mixed> $margen */
                $this->claves($margen, ['izquierdo', 'derecho'], 'margen');
                foreach (['izquierdo', 'derecho'] as $lado) {
                    if (array_key_exists($lado, $margen)) {
                        $this->entero($margen[$lado], 0, 64, "margen.$lado");
                        $margenTotal += is_int($margen[$lado]) ? $margen[$lado] : 0;
                    }
                }
            }
        }

        if (array_key_exists('fondo', $diseno)) {
            $fondo = $diseno['fondo'];
            if ($this->objeto($fondo, 'fondo')) {
                /** @var array<string, mixed> $fondo */
                $this->claves($fondo, ['recurso', 'posicion'], 'fondo');
                $this->uuidRecurso($fondo['recurso'] ?? null, 'fondo.recurso');
                if (array_key_exists('posicion', $fondo)) {
                    $this->enumeracion($fondo['posicion'], ['arriba', 'centro', 'mosaico'], 'fondo.posicion');
                }
            }
        }

        $bloques = $diseno['bloques'] ?? null;
        if (! is_array($bloques) || ! array_is_list($bloques)) {
            $this->error('bloques', 'Se requiere la lista de bloques.');
        } elseif (count($bloques) > self::MAX_BLOQUES) {
            $this->error('bloques', 'Máximo '.self::MAX_BLOQUES.' bloques.');
        } else {
            $ids = [];
            foreach ($bloques as $i => $bloque) {
                $id = $this->bloque($bloque, "bloques[$i]");
                if ($id !== null) {
                    if (isset($ids[$id])) {
                        $this->error("bloques[$i].id", 'Identificador de bloque duplicado.');
                    }
                    $ids[$id] = true;
                }
            }
        }

        if ($this->errores === []) {
            $this->verificarRecursos($anchoPx - $margenTotal, $permitirRecursosEliminados);
        }

        if ($this->errores !== []) {
            throw new DisenoInvalido($this->errores);
        }

        return $diseno;
    }

    /**
     * uuid de los recursos referenciados (fondo + bloques imagen), sin repetir.
     *
     * @param  array<string, mixed>  $diseno
     * @return list<string>
     */
    public static function recursosReferenciados(array $diseno): array
    {
        $uuids = [];
        if (is_array($diseno['fondo'] ?? null) && is_string($diseno['fondo']['recurso'] ?? null)) {
            $uuids[] = $diseno['fondo']['recurso'];
        }
        foreach (is_array($diseno['bloques'] ?? null) ? $diseno['bloques'] : [] as $bloque) {
            if (is_array($bloque) && ($bloque['tipo'] ?? null) === 'imagen' && is_string($bloque['recurso'] ?? null)) {
                $uuids[] = $bloque['recurso'];
            }
        }

        return array_values(array_unique($uuids));
    }

    /**
     * SHA-256 del diseño en forma canónica (claves ordenadas).
     *
     * @param  array<string, mixed>  $diseno
     */
    public static function hash(array $diseno): string
    {
        return hash('sha256', (string) json_encode(self::canonico($diseno), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Variables y colecciones referenciadas por el diseño (para auditoría y pruebas).
     *
     * @param  array<string, mixed>  $diseno
     * @return list<string>
     */
    public static function variablesReferenciadas(array $diseno): array
    {
        $encontradas = [];
        array_walk_recursive($diseno, function (mixed $valor) use (&$encontradas): void {
            if (is_string($valor) && preg_match_all(self::PATRON_MARCADOR, $valor, $m) > 0) {
                array_push($encontradas, ...$m[1]);
            }
        });

        return array_values(array_unique($encontradas));
    }

    private static function canonico(mixed $valor): mixed
    {
        if (! is_array($valor)) {
            return $valor;
        }
        if (! array_is_list($valor)) {
            ksort($valor);
        }

        return array_map(self::canonico(...), $valor);
    }

    private function bloque(mixed $bloque, string $ruta): ?string
    {
        if (! $this->objeto($bloque, $ruta)) {
            return null;
        }
        /** @var array<string, mixed> $bloque */
        $tipo = $bloque['tipo'] ?? null;
        if (! is_string($tipo) || ! array_key_exists($tipo, self::CLAVES_BLOQUE)) {
            $this->error("$ruta.tipo", 'Tipo de bloque no permitido.');

            return null;
        }
        $this->claves($bloque, [...self::CLAVES_COMUNES, ...self::CLAVES_BLOQUE[$tipo]], $ruta);

        $id = $bloque['id'] ?? null;
        if (! is_string($id) || preg_match('/^[A-Za-z0-9_-]{1,40}$/', $id) !== 1) {
            $this->error("$ruta.id", 'Identificador de bloque inválido (1–40: letras, dígitos, _ o -).');
            $id = null;
        }
        if (array_key_exists('estilo', $bloque)) {
            $this->estilo($bloque['estilo'], "$ruta.estilo");
        }
        if (array_key_exists('visible_si', $bloque)) {
            $this->condicion($bloque['visible_si'], "$ruta.visible_si", 0);
        }

        switch ($tipo) {
            case 'texto':
                $this->textoConVariables($bloque['contenido'] ?? null, 1000, "$ruta.contenido", true);
                break;
            case 'legal':
                $this->textoConVariables($bloque['contenido'] ?? null, 2000, "$ruta.contenido", true);
                break;
            case 'campo':
                $this->campo($bloque, $ruta);
                break;
            case 'imagen':
                $this->uuidRecurso($bloque['recurso'] ?? null, "$ruta.recurso");
                break;
            case 'separador':
                if (array_key_exists('linea', $bloque)) {
                    $this->enumeracion($bloque['linea'], ['solida', 'punteada', 'guiones', 'doble'], "$ruta.linea");
                }
                break;
            case 'tabla':
                $this->tabla($bloque, $ruta);
                break;
            case 'qr':
                $this->qr($bloque, $ruta);
                break;
            case 'codigo_barras':
                $this->codigoBarras($bloque, $ruta);
                break;
            case 'espacio':
                $this->entero($bloque['alto'] ?? null, 1, 400, "$ruta.alto");
                break;
            case 'firma':
                if (array_key_exists('leyenda', $bloque)) {
                    $this->textoConVariables($bloque['leyenda'], 120, "$ruta.leyenda", false);
                }
                break;
        }

        return $id;
    }

    private function estilo(mixed $estilo, string $ruta): void
    {
        if (! $this->objeto($estilo, $ruta)) {
            return;
        }
        /** @var array<string, mixed> $estilo */
        $this->claves($estilo, ['alineacion', 'negrita', 'tamano', 'invertido', 'margen_superior', 'margen_inferior'], $ruta);
        if (array_key_exists('alineacion', $estilo)) {
            $this->enumeracion($estilo['alineacion'], ['izquierda', 'centro', 'derecha'], "$ruta.alineacion");
        }
        if (array_key_exists('tamano', $estilo)) {
            $this->enumeracion($estilo['tamano'], ['normal', 'doble_alto', 'doble_ancho', 'doble'], "$ruta.tamano");
        }
        foreach (['negrita', 'invertido'] as $bandera) {
            if (array_key_exists($bandera, $estilo)) {
                $this->booleano($estilo[$bandera], "$ruta.$bandera");
            }
        }
        foreach (['margen_superior', 'margen_inferior'] as $margen) {
            if (array_key_exists($margen, $estilo)) {
                $this->entero($estilo[$margen], 0, 120, "$ruta.$margen");
            }
        }
    }

    private function condicion(mixed $condicion, string $ruta, int $profundidad): void
    {
        if ($profundidad > self::MAX_PROFUNDIDAD_CONDICION) {
            $this->error($ruta, 'Condición demasiado anidada.');

            return;
        }
        if (! $this->objeto($condicion, $ruta)) {
            return;
        }
        /** @var array<string, mixed> $condicion */
        $op = $condicion['op'] ?? null;
        switch ($op) {
            case 'existe':
            case 'verdadero':
                $this->claves($condicion, ['op', 'var'], $ruta);
                $this->variableCondicion($condicion['var'] ?? null, "$ruta.var");
                break;
            case 'igual':
            case 'distinto':
                $this->claves($condicion, ['op', 'var', 'valor'], $ruta);
                $this->variableCondicion($condicion['var'] ?? null, "$ruta.var");
                $valor = $condicion['valor'] ?? null;
                if (! (is_string($valor) && mb_strlen($valor) <= 100) && ! is_int($valor) && ! is_float($valor) && ! is_bool($valor)) {
                    $this->error("$ruta.valor", 'Valor de comparación inválido (texto ≤ 100, número o booleano).');
                }
                break;
            case 'mayor_que':
                $this->claves($condicion, ['op', 'var', 'valor'], $ruta);
                $this->variableCondicion($condicion['var'] ?? null, "$ruta.var");
                $valor = $condicion['valor'] ?? null;
                if (! is_int($valor) && ! (is_string($valor) && preg_match('/^-?\d{1,20}(\.\d{1,12})?$/', $valor) === 1)) {
                    $this->error("$ruta.valor", 'mayor_que requiere un decimal (texto) o un entero.');
                }
                break;
            case 'es_reimpresion':
                $this->claves($condicion, ['op'], $ruta);
                break;
            case 'no':
                $this->claves($condicion, ['op', 'condicion'], $ruta);
                $this->condicion($condicion['condicion'] ?? null, "$ruta.condicion", $profundidad + 1);
                break;
            case 'y':
            case 'o':
                $this->claves($condicion, ['op', 'condiciones'], $ruta);
                $lista = $condicion['condiciones'] ?? null;
                if (! is_array($lista) || ! array_is_list($lista) || $lista === [] || count($lista) > 8) {
                    $this->error("$ruta.condiciones", 'Se requieren de 1 a 8 condiciones.');
                    break;
                }
                foreach ($lista as $i => $sub) {
                    $this->condicion($sub, "$ruta.condiciones[$i]", $profundidad + 1);
                }
                break;
            default:
                $this->error("$ruta.op", 'Operador de condición no permitido.');
        }
    }

    private function variableCondicion(mixed $nombre, string $ruta): void
    {
        if (! is_string($nombre) || (! CatalogoVariablesTicket::variablePermitida($nombre) && ! CatalogoVariablesTicket::coleccionPermitida($nombre))) {
            $this->error($ruta, 'Variable no permitida: '.(is_string($nombre) ? $nombre : '?'));
        }
    }

    /**
     * @param  array<string, mixed>  $bloque
     */
    private function campo(array $bloque, string $ruta): void
    {
        $this->textoConVariables($bloque['etiqueta'] ?? null, 80, "$ruta.etiqueta", false, true);
        $this->textoConVariables($bloque['valor'] ?? null, 300, "$ruta.valor", false, true);
        if (array_key_exists('valor_negrita', $bloque)) {
            $this->booleano($bloque['valor_negrita'], "$ruta.valor_negrita");
        }
    }

    /**
     * @param  array<string, mixed>  $bloque
     */
    private function tabla(array $bloque, string $ruta): void
    {
        $origen = $bloque['origen'] ?? null;
        if (! is_string($origen) || ! CatalogoVariablesTicket::coleccionPermitida($origen)) {
            $this->error("$ruta.origen", 'Colección no permitida.');
            $origen = null;
        }
        if (array_key_exists('encabezado', $bloque)) {
            $this->booleano($bloque['encabezado'], "$ruta.encabezado");
        }
        $columnas = $bloque['columnas'] ?? null;
        if (! is_array($columnas) || ! array_is_list($columnas) || $columnas === [] || count($columnas) > 4) {
            $this->error("$ruta.columnas", 'La tabla requiere de 1 a 4 columnas.');

            return;
        }
        foreach ($columnas as $i => $columna) {
            $r = "$ruta.columnas[$i]";
            if (! $this->objeto($columna, $r)) {
                continue;
            }
            /** @var array<string, mixed> $columna */
            $this->claves($columna, ['campo', 'titulo', 'peso', 'alineacion'], $r);
            $campo = $columna['campo'] ?? null;
            if (! is_string($campo) || ($origen !== null && ! CatalogoVariablesTicket::campoColeccionPermitido($origen, $campo))) {
                $this->error("$r.campo", 'Campo de la colección no permitido.');
            }
            $this->textoPlano($columna['titulo'] ?? null, 40, "$r.titulo", true);
            $this->entero($columna['peso'] ?? null, 1, 10, "$r.peso");
            if (array_key_exists('alineacion', $columna)) {
                $this->enumeracion($columna['alineacion'], ['izquierda', 'centro', 'derecha'], "$r.alineacion");
            }
        }
    }

    /**
     * @param  array<string, mixed>  $bloque
     */
    private function qr(array $bloque, string $ruta): void
    {
        $contenido = $bloque['contenido'] ?? null;
        $this->textoConVariables($contenido, 300, "$ruta.contenido", false);
        if (is_string($contenido) && preg_match(self::PATRON_MARCADOR, $contenido) !== 1 && strlen($contenido) > self::MAX_BYTES_QR) {
            $this->error("$ruta.contenido", 'El contenido del QR excede '.self::MAX_BYTES_QR.' bytes.');
        }
        if (array_key_exists('modulo', $bloque)) {
            $this->entero($bloque['modulo'], 1, 10, "$ruta.modulo");
        }
    }

    /**
     * @param  array<string, mixed>  $bloque
     */
    private function codigoBarras(array $bloque, string $ruta): void
    {
        $contenido = $bloque['contenido'] ?? null;
        $this->textoConVariables($contenido, 80, "$ruta.contenido", false);
        if (is_string($contenido) && preg_match(self::PATRON_MARCADOR, $contenido) !== 1 && preg_match('/^[\x20-\x7E]+$/', $contenido) !== 1) {
            $this->error("$ruta.contenido", 'El código de barras solo admite ASCII imprimible.');
        }
        if (array_key_exists('alto', $bloque)) {
            $this->entero($bloque['alto'], 16, 240, "$ruta.alto");
        }
        if (array_key_exists('modulo', $bloque)) {
            $this->entero($bloque['modulo'], 1, 4, "$ruta.modulo");
        }
        if (array_key_exists('mostrar_texto', $bloque)) {
            $this->booleano($bloque['mostrar_texto'], "$ruta.mostrar_texto");
        }
    }

    private function textoConVariables(mixed $texto, int $maximo, string $ruta, bool $multilinea, bool $vacioPermitido = false): void
    {
        if (! $this->textoPlano($texto, $maximo, $ruta, ! $vacioPermitido, $multilinea)) {
            return;
        }
        /** @var string $texto */
        if (preg_match_all(self::PATRON_MARCADOR, $texto, $m) > 0) {
            foreach ($m[1] as $variable) {
                if (! CatalogoVariablesTicket::variablePermitida($variable)) {
                    $this->error($ruta, "Variable no permitida: $variable");
                }
            }
        }
        $resto = (string) preg_replace(self::PATRON_MARCADOR, '', $texto);
        if (str_contains($resto, '{{') || str_contains($resto, '}}') || str_contains($resto, '{%') || str_contains($resto, '<?')) {
            $this->error($ruta, 'Marcador mal formado o sintaxis no permitida.');
        }
    }

    private function textoPlano(mixed $texto, int $maximo, string $ruta, bool $requerido, bool $multilinea = false): bool
    {
        if (! is_string($texto)) {
            $this->error($ruta, 'Se requiere texto.');

            return false;
        }
        if ($requerido && trim($texto) === '') {
            $this->error($ruta, 'El texto no puede estar vacío.');

            return false;
        }
        if (mb_strlen($texto) > $maximo) {
            $this->error($ruta, "Máximo $maximo caracteres.");

            return false;
        }
        $control = $multilinea ? '/[\x00-\x09\x0B-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/';
        if (preg_match($control, $texto) === 1 || ! mb_check_encoding($texto, 'UTF-8')) {
            $this->error($ruta, 'Caracteres de control no permitidos.');

            return false;
        }

        return true;
    }

    private function uuidRecurso(mixed $uuid, string $ruta): void
    {
        if (! is_string($uuid) || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid) !== 1) {
            $this->error($ruta, 'Recurso inválido (uuid).');

            return;
        }
        $this->recursos[$ruta] = $uuid;
    }

    private function verificarRecursos(int $anchoMaximo, bool $permitirEliminados): void
    {
        if ($this->recursos === []) {
            return;
        }
        $encontrados = RecursoTicket::query()
            ->whereIn('uuid', array_values(array_unique($this->recursos)))
            ->get(['uuid', 'ancho_px', 'eliminado_en'])
            ->keyBy('uuid');

        foreach ($this->recursos as $ruta => $uuid) {
            /** @var RecursoTicket|null $recurso */
            $recurso = $encontrados->get($uuid);
            if ($recurso === null || (! $permitirEliminados && $recurso->eliminado_en !== null)) {
                $this->error($ruta, 'El recurso no existe o fue dado de baja.');
            } elseif ($recurso->ancho_px > $anchoMaximo) {
                $this->error($ruta, "La imagen mide {$recurso->ancho_px} px y el área imprimible {$anchoMaximo} px.");
            }
        }
    }

    private function objeto(mixed $valor, string $ruta): bool
    {
        if (! is_array($valor) || ($valor !== [] && array_is_list($valor))) {
            $this->error($ruta, 'Se requiere un objeto.');

            return false;
        }

        return true;
    }

    /**
     * @param  array<array-key, mixed>  $objeto
     * @param  list<string>  $permitidas
     */
    private function claves(array $objeto, array $permitidas, string $ruta): void
    {
        foreach (array_keys($objeto) as $clave) {
            $clave = (string) $clave;
            if (! in_array($clave, $permitidas, true)) {
                $this->error($ruta === '$' ? $clave : "$ruta.$clave", 'Propiedad no permitida.');
            }
        }
    }

    private function entero(mixed $valor, int $min, int $max, string $ruta): void
    {
        if (! is_int($valor) || $valor < $min || $valor > $max) {
            $this->error($ruta, "Se requiere un entero entre $min y $max.");
        }
    }

    private function booleano(mixed $valor, string $ruta): void
    {
        if (! is_bool($valor)) {
            $this->error($ruta, 'Se requiere verdadero o falso.');
        }
    }

    /**
     * @param  list<string>  $opciones
     */
    private function enumeracion(mixed $valor, array $opciones, string $ruta): void
    {
        if (! is_string($valor) || ! in_array($valor, $opciones, true)) {
            $this->error($ruta, 'Valor no permitido; opciones: '.implode(', ', $opciones).'.');
        }
    }

    private function error(string $ruta, string $mensaje): void
    {
        if (count($this->errores) < 50) {
            $this->errores[] = ['ruta' => $ruta, 'mensaje' => $mensaje];
        }
    }
}
