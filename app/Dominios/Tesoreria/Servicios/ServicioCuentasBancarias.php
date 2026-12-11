<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Tesoreria\Enums\EstadoCuentaBancaria;
use App\Dominios\Tesoreria\Enums\TipoCuentaBancaria;
use App\Dominios\Tesoreria\Excepciones\ErrorTesoreria;
use App\Dominios\Tesoreria\Modelos\Banco;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Alta y mantenimiento de cuentas bancarias de la empresa.
 */
final class ServicioCuentasBancarias
{
    /** Claves de credenciales prohibidas: nunca se guardan contraseñas de banca en línea. */
    private const CLAVES_PROHIBIDAS = ['password', 'contrasena', 'contraseña', 'pass', 'pwd', 'usuario_banca', 'nip', 'pin', 'token_fisico'];

    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @param  array<string, mixed>  $datos  (validado por la API)
     */
    public function crear(array $datos, ?int $usuarioId = null): CuentaBancaria
    {
        return DB::transaction(function () use ($datos, $usuarioId) {
            $banco = Banco::query()->where('uuid', $datos['banco'])->first()
                ?? throw new ErrorTesoreria('El banco no existe en la empresa.', 'tesoreria.banco_inexistente');

            $clabe = isset($datos['clabe']) && $datos['clabe'] !== '' ? $this->validarClabe($datos['clabe'], $banco) : null;
            $numero = HasherTesoreria::normalizar($datos['numero_cuenta']);
            if (! preg_match('/^\d{4,20}$/', $numero)) {
                throw new ErrorTesoreria('El número de cuenta debe tener entre 4 y 20 dígitos.', 'tesoreria.numero_cuenta_invalido');
            }

            $cuenta = new CuentaBancaria;
            $cuenta->fill([
                'banco_id' => $banco->id,
                'alias' => $datos['alias'],
                'titular' => $datos['titular'],
                'numero_cuenta_cifrado' => $numero,
                'clabe_cifrada' => $clabe,
                'moneda' => $datos['moneda'] ?? 'MXN',
                'tipo' => TipoCuentaBancaria::from($datos['tipo']),
                'sucursal_id' => $this->sucursalId($datos['sucursal'] ?? null),
                'cuenta_contable_id' => $this->cuentaContableId($datos['cuenta_contable'] ?? null),
                'saldo_apertura' => Decimal::desdeEntrada($datos['saldo_apertura'] ?? '0'),
                'fecha_apertura' => $datos['fecha_apertura'] ?? null,
                'estado' => EstadoCuentaBancaria::Activa,
                'creado_por' => $usuarioId,
            ]);

            try {
                DB::transaction(fn () => $cuenta->save());
            } catch (QueryException $e) {
                if (str_contains($e->getMessage(), 'cuentas_bancarias_clabe_unico') || str_contains($e->getMessage(), 'cuentas_bancarias_numero_unico') || str_contains($e->getMessage(), 'cuentas_bancarias_empresa_id_alias_unique')) {
                    throw new ErrorTesoreria('Ya existe una cuenta con ese número, CLABE o alias.', 'tesoreria.cuenta_duplicada', 409);
                }
                throw $e;
            }

            $this->auditoria->registrar('tesoreria.cuenta_bancaria.creada', $cuenta, null, [
                'alias' => $cuenta->alias,
                'banco' => $banco->clave_banxico,
                'numero_cuenta' => $numero,
                'clabe' => $clabe,
                'tipo' => $cuenta->tipo->value,
            ]);

            return $cuenta;
        });
    }

    /**
     * @param  array<string, mixed>  $datos  alias, titular, tipo, estado, sucursal, cuenta_contable, clabe
     */
    public function actualizar(CuentaBancaria $cuenta, array $datos): CuentaBancaria
    {
        return DB::transaction(function () use ($cuenta, $datos) {
            /** @var CuentaBancaria $cuenta */
            $cuenta = CuentaBancaria::query()->with('banco')->lockForUpdate()->findOrFail($cuenta->id);
            $antes = ['alias' => $cuenta->alias, 'titular' => $cuenta->titular, 'tipo' => $cuenta->tipo->value, 'estado' => $cuenta->estado->value, 'clabe' => $cuenta->clabeEnmascarada()];

            foreach (['alias', 'titular'] as $campo) {
                if (array_key_exists($campo, $datos)) {
                    $cuenta->{$campo} = (string) $datos[$campo];
                }
            }
            if (array_key_exists('tipo', $datos)) {
                $cuenta->tipo = TipoCuentaBancaria::from((string) $datos['tipo']);
            }
            if (array_key_exists('estado', $datos)) {
                $cuenta->estado = EstadoCuentaBancaria::from((string) $datos['estado']);
            }
            if (array_key_exists('sucursal', $datos)) {
                $cuenta->sucursal_id = $this->sucursalId($datos['sucursal']);
            }
            if (array_key_exists('cuenta_contable', $datos)) {
                $cuenta->cuenta_contable_id = $this->cuentaContableId($datos['cuenta_contable']);
            }
            if (array_key_exists('clabe', $datos)) {
                $cuenta->clabe_cifrada = $datos['clabe'] !== null && $datos['clabe'] !== '' ? $this->validarClabe((string) $datos['clabe'], $cuenta->banco) : null;
            }

            $cuenta->save();

            $this->auditoria->registrar('tesoreria.cuenta_bancaria.actualizada', $cuenta, $antes, [
                'alias' => $cuenta->alias, 'titular' => $cuenta->titular, 'tipo' => $cuenta->tipo->value, 'estado' => $cuenta->estado->value, 'clabe' => $cuenta->clabeEnmascarada(),
            ]);

            return $cuenta;
        });
    }

    /**
     * Guarda credenciales de integración bancaria (API keys) cifradas. Nunca contraseñas.
     *
     * @param  array<string, string>  $credenciales
     */
    public function configurarIntegracion(CuentaBancaria $cuenta, array $credenciales): void
    {
        foreach (array_keys($credenciales) as $clave) {
            $normalizada = strtolower((string) $clave);
            foreach (self::CLAVES_PROHIBIDAS as $prohibida) {
                if (str_contains($normalizada, $prohibida)) {
                    throw new ErrorTesoreria('No se almacenan contraseñas ni credenciales de banca en línea; solo API keys de integración.', 'tesoreria.credencial_prohibida');
                }
            }
        }

        DB::transaction(function () use ($cuenta, $credenciales) {
            $cuenta->credenciales_integracion_cifradas = $credenciales === [] ? null : $credenciales;
            $cuenta->save();
            $this->auditoria->registrar('tesoreria.cuenta_bancaria.integracion_configurada', $cuenta, null, ['claves' => array_keys($credenciales)]);
        });
    }

    public function validarClabe(string $clabe, Banco $banco): string
    {
        $clabe = ValidadorClabe::normalizar($clabe);
        if (! ValidadorClabe::esValida($clabe)) {
            throw new ErrorTesoreria('La CLABE no es válida (18 dígitos con dígito de control correcto).', 'tesoreria.clabe_invalida');
        }
        if (ValidadorClabe::claveBanco($clabe) !== $banco->clave_banxico) {
            throw new ErrorTesoreria("La CLABE no corresponde al banco {$banco->nombre} (clave {$banco->clave_banxico}).", 'tesoreria.clabe_banco_distinto');
        }

        return $clabe;
    }

    private function sucursalId(?string $uuid): ?int
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }

        $id = Sucursal::query()->where('uuid', $uuid)->value('id');

        return $id !== null ? (int) $id : throw new ErrorTesoreria('La sucursal no existe en la empresa.', 'tesoreria.sucursal_inexistente');
    }

    private function cuentaContableId(?string $uuid): ?int
    {
        if ($uuid === null || $uuid === '') {
            return null;
        }

        $cuenta = CuentaContable::query()->where('uuid', $uuid)->first()
            ?? throw new ErrorTesoreria('La cuenta contable no existe en la empresa.', 'tesoreria.cuenta_contable_inexistente');
        if (! $cuenta->acepta_movimientos || ! $cuenta->activa) {
            throw new ErrorTesoreria('La cuenta contable debe ser de detalle y estar activa.', 'tesoreria.cuenta_contable_invalida');
        }

        return $cuenta->id;
    }
}
