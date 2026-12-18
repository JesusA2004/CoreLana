<?php

declare(strict_types=1);

namespace App\Nucleo\Api\OpenApi;

use App\Nucleo\Seguridad\CatalogoPermisos;
use BackedEnum;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum as ReglaEnum;
use Illuminate\Validation\Rules\In as ReglaIn;
use PhpParser\Node;
use PhpParser\Node\Expr;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use Throwable;
use UnitEnum;

/**
 * Análisis estático (nikic/php-parser) de acciones de controlador para el generador OpenAPI.
 *
 * Convenciones de CoreLana que reconoce (ver docs/api/README.md):
 *  - Reglas: `$request->validate([...])`, `Validator::make($x, [...])`, `$this->validar*(..., [...])`,
 *    una variable `$reglas = [...]` pasada a esas llamadas, o un parámetro FormRequest (rules()).
 *  - Permisos: cualquier `Permisos::CONSTANTE` de una clase que implementa CatalogoPermisos, o un
 *    literal que coincide con un permiso declarado en algún catálogo de dominio.
 *  - Idempotencia: llamadas a `idempotente()` / `claveIdempotencia()`, un parámetro Idempotencia
 *    o la cadena literal 'Idempotency-Key'.
 * Si la acción no muestra nada de esto, se analiza un nivel de los `$this->ayudante()` que invoca.
 *
 * Nunca ejecuta la acción. Solo evalúa expresiones constantes (literales, constantes de clase,
 * enums, `Rule::in/enum` y métodos estáticos sin efectos como `self::reglaMonto()`).
 */
final class AnalizadorControlador
{
    private const DESCONOCIDO = "\0desconocido";

    private Parser $parser;

    private NodeFinder $buscador;

    /** @var array<string, array<Node>> */
    private array $archivos = [];

    /** @var array<string, AnalisisMetodo> */
    private array $cache = [];

    /** @var array<string, true>|null permisos declarados en los catálogos app/Dominios/<D>/Permisos.php */
    private ?array $catalogo = null;

    public function __construct()
    {
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
        $this->buscador = new NodeFinder;
    }

    public function analizar(string $clase, string $metodo): AnalisisMetodo
    {
        $llave = $clase.'@'.$metodo;
        if (isset($this->cache[$llave])) {
            return $this->cache[$llave];
        }

        try {
            $resultado = $this->analizarMetodo(new ReflectionMethod($clase, $metodo), true);
        } catch (Throwable) {
            $resultado = new AnalisisMetodo;
        }

        return $this->cache[$llave] = $resultado;
    }

    private function analizarMetodo(ReflectionMethod $reflexion, bool $seguirAyudantes): AnalisisMetodo
    {
        $nodo = $this->nodoMetodo($reflexion);
        if ($nodo === null) {
            return new AnalisisMetodo;
        }
        $claseContexto = $reflexion->getDeclaringClass()->getName();

        $reglas = $this->reglasDeFormRequest($reflexion) + $this->reglasEnCuerpo($nodo, $claseContexto);
        $permisos = $this->permisosEnCuerpo($nodo);
        $idempotente = $this->esIdempotente($nodo);

        if ($seguirAyudantes && ($reglas === [] || $permisos === [] || ! $idempotente)) {
            foreach ($this->ayudantesInvocados($nodo, $reflexion->getDeclaringClass()) as $ayudante) {
                $sub = $this->analizarMetodo($ayudante, false);
                if ($reglas === []) {
                    $reglas = $sub->reglas;
                }
                if ($permisos === []) {
                    $permisos = $sub->permisos;
                }
                $idempotente = $idempotente || $sub->idempotente;
            }
        }

        return new AnalisisMetodo($reglas, array_values(array_unique($permisos)), $idempotente);
    }

    // ------------------------------------------------------------------ AST

    private function nodoMetodo(ReflectionMethod $reflexion): ?ClassMethod
    {
        $archivo = $reflexion->getFileName();
        if ($archivo === false) {
            return null;
        }
        if (! isset($this->archivos[$archivo])) {
            $codigo = (string) file_get_contents($archivo);
            $ast = $this->parser->parse($codigo) ?? [];
            $recorrido = new NodeTraverser(new NameResolver);
            $this->archivos[$archivo] = $recorrido->traverse($ast);
        }

        $linea = $reflexion->getStartLine();
        $nombre = $reflexion->getName();
        $encontrado = $this->buscador->findFirst(
            $this->archivos[$archivo],
            fn (Node $n) => $n instanceof ClassMethod && $n->name->toString() === $nombre && $n->getStartLine() === $linea,
        );

        return $encontrado instanceof ClassMethod ? $encontrado : null;
    }

    /**
     * @param  ReflectionClass<object>  $clase
     * @return list<ReflectionMethod>
     */
    private function ayudantesInvocados(ClassMethod $nodo, ReflectionClass $clase): array
    {
        $ayudantes = [];
        foreach ($this->buscador->findInstanceOf((array) $nodo->stmts, Expr\MethodCall::class) as $llamada) {
            if (! $llamada->var instanceof Expr\Variable || $llamada->var->name !== 'this' || ! $llamada->name instanceof Node\Identifier) {
                continue;
            }
            $nombre = $llamada->name->toString();
            if (isset($ayudantes[$nombre]) || ! $clase->hasMethod($nombre)) {
                continue;
            }
            $ayudantes[$nombre] = $clase->getMethod($nombre);
        }

        return array_values($ayudantes);
    }

    // ------------------------------------------------------------------ reglas

    /**
     * @return array<string, list<string|array{enum: list<string|int>}>>
     */
    private function reglasDeFormRequest(ReflectionMethod $reflexion): array
    {
        foreach ($reflexion->getParameters() as $parametro) {
            $tipo = $parametro->getType();
            if (! $tipo instanceof ReflectionNamedType || $tipo->isBuiltin()) {
                continue;
            }
            $clase = $tipo->getName();
            if (! is_subclass_of($clase, FormRequest::class)) {
                continue;
            }
            try {
                /** @var FormRequest $solicitud */
                $solicitud = new $clase;
                $reglas = method_exists($solicitud, 'rules') ? $solicitud->rules() : [];

                return $this->normalizarReglas(is_array($reglas) ? $reglas : []);
            } catch (Throwable) {
                // rules() depende de la ruta/usuario: se documenta sin cuerpo.
                return [];
            }
        }

        return [];
    }

    /**
     * @return array<string, list<string|array{enum: list<string|int>}>>
     */
    private function reglasEnCuerpo(ClassMethod $nodo, string $claseContexto): array
    {
        $cuerpo = (array) $nodo->stmts;
        $reglas = [];

        $llamadas = $this->buscador->find($cuerpo, function (Node $n) {
            $nombre = match (true) {
                $n instanceof Expr\MethodCall, $n instanceof Expr\StaticCall => $n->name instanceof Node\Identifier ? $n->name->toString() : '',
                default => '',
            };

            return $nombre !== '' && (str_contains(strtolower($nombre), 'valid') || $nombre === 'make');
        });

        foreach ($llamadas as $llamada) {
            if (! $llamada instanceof Expr\MethodCall && ! $llamada instanceof Expr\StaticCall) {
                continue;
            }
            foreach ($llamada->getArgs() as $argumento) {
                $arreglo = $this->arregloDeReglas($argumento->value, $cuerpo);
                if ($arreglo === null) {
                    continue;
                }
                $valor = $this->evaluar($arreglo, $claseContexto, true);
                if (is_array($valor) && $this->pareceReglas($valor)) {
                    $reglas += $this->normalizarReglas($valor);
                }
            }
        }

        return $reglas;
    }

    /**
     * @param  array<Node>  $cuerpo
     */
    private function arregloDeReglas(Expr $expresion, array $cuerpo): ?Expr\Array_
    {
        if ($expresion instanceof Expr\Array_) {
            return $expresion;
        }
        if ($expresion instanceof Expr\Variable && is_string($expresion->name)) {
            $variable = $expresion->name;
            $asignacion = $this->buscador->findFirst($cuerpo, fn (Node $n) => $n instanceof Expr\Assign
                && $n->var instanceof Expr\Variable && $n->var->name === $variable && $n->expr instanceof Expr\Array_);

            return $asignacion instanceof Expr\Assign && $asignacion->expr instanceof Expr\Array_ ? $asignacion->expr : null;
        }

        return null;
    }

    /**
     * @param  array<mixed>  $valor
     */
    private function pareceReglas(array $valor): bool
    {
        if ($valor === []) {
            return false;
        }
        foreach (array_keys($valor) as $llave) {
            if (! is_string($llave)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  array<mixed>  $reglas
     * @return array<string, list<string|array{enum: list<string|int>}>>
     */
    private function normalizarReglas(array $reglas): array
    {
        $salida = [];
        foreach ($reglas as $campo => $definicion) {
            if (! is_string($campo)) {
                continue;
            }
            $lista = is_string($definicion) ? explode('|', $definicion) : (is_array($definicion) ? $definicion : [$definicion]);
            $tokens = [];
            foreach ($lista as $regla) {
                $token = $this->normalizarRegla($regla);
                if ($token !== null) {
                    $tokens[] = $token;
                }
            }
            $salida[$campo] = $tokens;
        }

        return $salida;
    }

    /**
     * @return string|array{enum: list<string|int>}|null
     */
    private function normalizarRegla(mixed $regla): string|array|null
    {
        if (is_string($regla)) {
            return $regla === self::DESCONOCIDO || $regla === '' ? null : $regla;
        }
        if (is_array($regla) && isset($regla['enum']) && is_array($regla['enum'])) {
            return ['enum' => array_values(array_filter($regla['enum'], fn ($v) => is_string($v) || is_int($v)))];
        }
        if ($regla instanceof ReglaIn) {
            return ['enum' => $this->valoresDeIn((string) $regla)];
        }
        if ($regla instanceof ReglaEnum) {
            try {
                $tipo = (new \ReflectionProperty($regla, 'type'))->getValue($regla);

                return is_string($tipo) ? ['enum' => $this->valoresEnum($tipo)] : null;
            } catch (Throwable) {
                return null;
            }
        }

        return null;
    }

    /**
     * @return list<string|int>
     */
    private function valoresDeIn(string $regla): array
    {
        $cuerpo = str_starts_with($regla, 'in:') ? substr($regla, 3) : $regla;

        return array_map(fn ($v) => (string) $v, str_getcsv($cuerpo, ',', '"', '\\'));
    }

    /**
     * @return list<string|int>
     */
    private function valoresEnum(string $clase): array
    {
        if (! enum_exists($clase)) {
            return [];
        }

        /** @var class-string<UnitEnum> $clase */
        return array_map(
            fn (UnitEnum $caso) => $caso instanceof BackedEnum ? $caso->value : $caso->name,
            $clase::cases(),
        );
    }

    // ------------------------------------------------------------------ evaluador

    /**
     * Evalúa una expresión constante. En una lista de reglas ($enReglas) una expresión no
     * evaluable que mencione `X::cases()` se interpreta como enum de X.
     */
    private function evaluar(Expr $e, string $clase, bool $enReglas = false): mixed
    {
        try {
            return $this->evaluarNodo($e, $clase, $enReglas);
        } catch (Throwable) {
            return self::DESCONOCIDO;
        }
    }

    private function evaluarNodo(Expr $e, string $clase, bool $enReglas): mixed
    {
        switch (true) {
            case $e instanceof Node\Scalar\String_:
                return $e->value;
            case $e instanceof Node\Scalar\Int_:
            case $e instanceof Node\Scalar\Float_:
                return $e->value;
            case $e instanceof Expr\ConstFetch:
                return match (strtolower($e->name->toString())) {
                    'true' => true, 'false' => false, 'null' => null, default => self::DESCONOCIDO,
                };
            case $e instanceof Expr\Array_:
                $salida = [];
                foreach ($e->items as $item) {
                    try {
                        $valor = $this->evaluarNodo($item->value, $clase, $enReglas);
                    } catch (Throwable) {
                        $valor = self::DESCONOCIDO;
                    }
                    // [...self::REGLA_MONTO, 'max:10'] => se expande.
                    if ($item->unpack) {
                        if (is_array($valor)) {
                            foreach ($valor as $v) {
                                $salida[] = $v;
                            }
                        }

                        continue;
                    }
                    if ($valor === self::DESCONOCIDO) {
                        if ($item->key !== null) {
                            $llave = $this->evaluarNodo($item->key, $clase, false);
                            if (is_string($llave)) {
                                $salida[$llave] = [];
                            }
                        }

                        continue;
                    }
                    if ($item->key === null) {
                        $salida[] = $valor;
                    } else {
                        $llave = $this->evaluarNodo($item->key, $clase, false);
                        if (is_string($llave) || is_int($llave)) {
                            $salida[$llave] = $valor;
                        }
                    }
                }

                return $salida;
            case $e instanceof Expr\BinaryOp\Concat:
                $izq = $this->evaluarNodo($e->left, $clase, false);
                $der = $this->evaluarNodo($e->right, $clase, false);
                if (is_scalar($izq) && is_scalar($der) && $izq !== self::DESCONOCIDO && $der !== self::DESCONOCIDO) {
                    return $izq.$der;
                }
                break;
            case $e instanceof Expr\ClassConstFetch:
                $nombreClase = $this->nombreClase($e->class, $clase);
                if ($nombreClase !== null && $e->name instanceof Node\Identifier) {
                    $constante = $e->name->toString();
                    if ($constante === 'class') {
                        return $nombreClase;
                    }
                    $valor = constant($nombreClase.'::'.$constante);

                    return $valor instanceof BackedEnum ? $valor->value : $valor;
                }
                break;
            case $e instanceof Expr\StaticCall:
                $resultado = $this->evaluarLlamadaEstatica($e, $clase, $enReglas);
                if ($resultado !== self::DESCONOCIDO) {
                    return $resultado;
                }
                break;
            case $e instanceof Expr\New_:
                $nombreClase = $e->class instanceof Node\Name ? $this->nombreClase($e->class, $clase) : null;
                if ($nombreClase !== null && is_a($nombreClase, ReglaEnum::class, true)) {
                    $argumentos = $e->getArgs();
                    $tipo = isset($argumentos[0]) ? $this->evaluarNodo($argumentos[0]->value, $clase, false) : null;

                    return is_string($tipo) ? ['enum' => $this->valoresEnum($tipo)] : self::DESCONOCIDO;
                }
                break;
        }

        if ($enReglas) {
            $enum = $this->enumMencionado($e, $clase);
            if ($enum !== null) {
                return ['enum' => $this->valoresEnum($enum)];
            }
        }

        return self::DESCONOCIDO;
    }

    private function evaluarLlamadaEstatica(Expr\StaticCall $e, string $clase, bool $enReglas): mixed
    {
        if (! $e->name instanceof Node\Identifier || ! $e->class instanceof Node\Name) {
            return self::DESCONOCIDO;
        }
        $nombreClase = $this->nombreClase($e->class, $clase);
        $metodo = $e->name->toString();
        $argumentos = [];
        foreach ($e->getArgs() as $argumento) {
            $argumentos[] = $this->evaluarNodo($argumento->value, $clase, $enReglas);
        }

        if ($nombreClase === Rule::class) {
            if ($metodo === 'in') {
                $valores = $argumentos[0] ?? self::DESCONOCIDO;
                if (is_array($valores) && ! isset($valores['enum'])) {
                    return ['enum' => array_values(array_filter($valores, fn ($v) => is_string($v) || is_int($v)))];
                }
                if (is_array($valores) && isset($valores['enum'])) {
                    return $valores;
                }
                $enum = $this->enumMencionado($e, $clase);

                return $enum !== null ? ['enum' => $this->valoresEnum($enum)] : self::DESCONOCIDO;
            }
            if ($metodo === 'enum' && is_string($argumentos[0] ?? null)) {
                return ['enum' => $this->valoresEnum($argumentos[0])];
            }

            return self::DESCONOCIDO;
        }

        if ($nombreClase !== null && $metodo === 'cases' && enum_exists($nombreClase)) {
            return ['enum' => $this->valoresEnum($nombreClase)];
        }

        // Métodos estáticos puros del propio dominio (p. ej. self::reglaMonto()).
        if ($nombreClase !== null && str_starts_with($nombreClase, 'App\\') && ! in_array(self::DESCONOCIDO, $argumentos, true)) {
            $reflexion = new ReflectionMethod($nombreClase, $metodo);
            if ($reflexion->isStatic()) {
                $valor = $reflexion->invokeArgs(null, $argumentos);
                if (is_array($valor)) {
                    return array_map(fn ($regla) => $this->normalizarRegla($regla) ?? self::DESCONOCIDO, $valor);
                }

                return is_scalar($valor) ? $valor : self::DESCONOCIDO;
            }
        }

        return self::DESCONOCIDO;
    }

    private function enumMencionado(Node $e, string $clase): ?string
    {
        $casos = $this->buscador->findFirst([$e], fn (Node $n) => $n instanceof Expr\StaticCall
            && $n->name instanceof Node\Identifier && $n->name->toString() === 'cases' && $n->class instanceof Node\Name);
        if (! $casos instanceof Expr\StaticCall || ! $casos->class instanceof Node\Name) {
            return null;
        }
        $nombre = $this->nombreClase($casos->class, $clase);

        return $nombre !== null && enum_exists($nombre) ? $nombre : null;
    }

    private function nombreClase(Node $nombre, string $contexto): ?string
    {
        if (! $nombre instanceof Node\Name) {
            return null;
        }
        $texto = $nombre->toString();

        return match (strtolower($texto)) {
            'self', 'static' => $contexto,
            'parent' => get_parent_class($contexto) ?: null,
            default => $texto,
        };
    }

    // ------------------------------------------------------------------ permisos e idempotencia

    /**
     * @return list<string>
     */
    private function permisosEnCuerpo(ClassMethod $nodo): array
    {
        $permisos = [];
        $catalogo = $this->catalogo();
        foreach ($this->buscador->find((array) $nodo->stmts, fn (Node $n) => $n instanceof Node\Scalar\String_ || $n instanceof Expr\ClassConstFetch) as $constante) {
            // Literal con el nombre del permiso: $this->autorizar($request, 'personas.cliente.ver').
            if ($constante instanceof Node\Scalar\String_) {
                if (isset($catalogo[$constante->value])) {
                    $permisos[] = $constante->value;
                }

                continue;
            }
            /** @var Expr\ClassConstFetch $constante */
            if (! $constante->class instanceof Node\Name || ! $constante->name instanceof Node\Identifier) {
                continue;
            }
            $clase = $constante->class->toString();
            if (! class_exists($clase) || ! is_subclass_of($clase, CatalogoPermisos::class)) {
                continue;
            }
            $nombre = $constante->name->toString();
            if (! defined($clase.'::'.$nombre)) {
                continue;
            }
            $valor = constant($clase.'::'.$nombre);
            if (is_string($valor)) {
                $permisos[] = $valor;
            }
        }

        return $permisos;
    }

    /**
     * @return array<string, true>
     */
    private function catalogo(): array
    {
        if ($this->catalogo !== null) {
            return $this->catalogo;
        }
        $this->catalogo = [];
        foreach (glob(app_path('Dominios/*/Permisos.php')) ?: [] as $archivo) {
            $clase = 'App\\Dominios\\'.basename(dirname($archivo)).'\\Permisos';
            if (class_exists($clase) && is_subclass_of($clase, CatalogoPermisos::class)) {
                foreach (array_keys($clase::definiciones()) as $permiso) {
                    $this->catalogo[(string) $permiso] = true;
                }
            }
        }

        return $this->catalogo;
    }

    private function esIdempotente(ClassMethod $nodo): bool
    {
        foreach ($nodo->params as $parametro) {
            if ($parametro->type instanceof Node\Name && str_ends_with($parametro->type->toString(), 'Idempotencia\\Idempotencia')) {
                return true;
            }
        }

        $encontrado = $this->buscador->findFirst((array) $nodo->stmts, function (Node $n) {
            if ($n instanceof Node\Scalar\String_) {
                return strcasecmp($n->value, 'Idempotency-Key') === 0;
            }
            if ($n instanceof Expr\MethodCall && $n->name instanceof Node\Identifier) {
                return in_array($n->name->toString(), ['idempotente', 'claveIdempotencia'], true);
            }

            return false;
        });

        return $encontrado !== null;
    }
}
