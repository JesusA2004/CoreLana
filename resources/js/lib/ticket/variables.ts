/**
 * Variables del ticket: lista blanca (catalogo-variables.json, compartido con el backend),
 * resolución, formato determinista (sin Intl ni zona horaria del dispositivo) y
 * evaluación de condiciones de visibilidad.
 */

import catalogo from './catalogo-variables.json';
import { ErrorTicket } from './errores';
import type { Condicion, DatosTicket } from './tipos';

export type TipoVariable = 'texto' | 'dinero' | 'fecha' | 'fecha_hora' | 'entero' | 'booleano';

interface DefinicionVariable {
    tipo: TipoVariable;
    descripcion: string;
}

const VARIABLES = catalogo.variables as Readonly<Record<string, DefinicionVariable>>;
const COLECCIONES = catalogo.colecciones as Readonly<Record<string, { campos: Record<string, DefinicionVariable> }>>;

/** Patrón de un marcador {{grupo.campo}}. */
export const PATRON_MARCADOR = /\{\{\s*([a-z_]+(?:\.[a-z_]+)*)\s*\}\}/g;

export function esVariablePermitida(nombre: string): boolean {
    return Object.prototype.hasOwnProperty.call(VARIABLES, nombre);
}

export function esColeccionPermitida(nombre: string): boolean {
    return Object.prototype.hasOwnProperty.call(COLECCIONES, nombre);
}

export function tipoVariable(nombre: string): TipoVariable {
    const def = esVariablePermitida(nombre) ? VARIABLES[nombre] : undefined;
    if (def === undefined) {
        throw new ErrorTicket('variable_desconocida', `Variable no permitida: ${nombre}`);
    }

    return def.tipo;
}

export function tipoCampoColeccion(coleccion: string, campo: string): TipoVariable {
    const campos = esColeccionPermitida(coleccion) ? COLECCIONES[coleccion]?.campos : undefined;
    const def = campos !== undefined && Object.prototype.hasOwnProperty.call(campos, campo) ? campos[campo] : undefined;
    if (def === undefined) {
        throw new ErrorTicket('variable_desconocida', `Campo no permitido: ${coleccion}.${campo}`);
    }

    return def.tipo;
}

/** Valor crudo de una variable en los datos (undefined si no viene). */
export function valorCrudo(datos: DatosTicket, nombre: string): unknown {
    let actual: unknown = datos;
    for (const parte of nombre.split('.')) {
        if (actual === null || typeof actual !== 'object' || Array.isArray(actual)) {
            return undefined;
        }
        if (!Object.prototype.hasOwnProperty.call(actual, parte)) {
            return undefined;
        }
        actual = (actual as Record<string, unknown>)[parte];
    }

    return actual;
}

function existe(valor: unknown): boolean {
    if (valor === undefined || valor === null || valor === '') {
        return false;
    }

    return !Array.isArray(valor) || valor.length > 0;
}

interface DecimalNormalizado {
    negativo: boolean;
    entero: string;
    fraccion: string;
}

function normalizarDecimal(valor: unknown): DecimalNormalizado | null {
    const texto = typeof valor === 'number' ? String(valor) : typeof valor === 'string' ? valor.trim() : '';
    const m = /^([+-])?(\d+)(?:\.(\d+))?$/.exec(texto);
    if (m === null) {
        return null;
    }
    const entero = (m[2] ?? '0').replace(/^0+(?=\d)/, '');
    const fraccion = (m[3] ?? '').replace(/0+$/, '');
    const cero = /^0*$/.test(entero) && fraccion === '';

    return { negativo: m[1] === '-' && !cero, entero, fraccion };
}

/** Compara dos decimales en texto sin pasar por float: −1, 0 o 1 (null si no son decimales). */
export function compararDecimales(a: unknown, b: unknown): number | null {
    const x = normalizarDecimal(a);
    const y = normalizarDecimal(b);
    if (x === null || y === null) {
        return null;
    }
    if (x.negativo !== y.negativo) {
        return x.negativo ? -1 : 1;
    }
    const signo = x.negativo ? -1 : 1;
    if (x.entero.length !== y.entero.length) {
        return (x.entero.length > y.entero.length ? 1 : -1) * signo;
    }
    const largo = Math.max(x.fraccion.length, y.fraccion.length);
    const ax = x.entero + x.fraccion.padEnd(largo, '0');
    const ay = y.entero + y.fraccion.padEnd(largo, '0');
    if (ax === ay) {
        return 0;
    }

    return (ax > ay ? 1 : -1) * signo;
}

function sumarUnoEnTexto(digitos: string): string {
    const arreglo = Array.from(digitos);
    for (let i = arreglo.length - 1; i >= 0; i--) {
        if (arreglo[i] === '9') {
            arreglo[i] = '0';
        } else {
            arreglo[i] = String(Number(arreglo[i]) + 1);

            return arreglo.join('');
        }
    }

    return '1' + arreglo.join('');
}

/** "1250.5" → "$1,250.50" (redondeo half-up a 2 decimales, sobre el texto). */
export function formatearDinero(valor: unknown): string {
    const d = normalizarDecimal(valor);
    if (d === null) {
        return typeof valor === 'string' ? valor : '';
    }
    let centavos = d.entero + (d.fraccion + '00').slice(0, 2);
    if (Number(d.fraccion[2] ?? '0') >= 5) {
        centavos = sumarUnoEnTexto(centavos);
    }
    centavos = centavos.replace(/^0+(?=\d{3})/, '').padStart(3, '0');
    const entero = centavos.slice(0, -2);
    const fraccion = centavos.slice(-2);
    const conMiles = entero.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
    const esCero = /^0+$/.test(centavos);

    return (d.negativo && !esCero ? '-' : '') + '$' + conMiles + '.' + fraccion;
}

/** Formato visible de una variable según su tipo del catálogo. */
export function formatearValor(tipo: TipoVariable, valor: unknown): string {
    if (!existe(valor)) {
        return '';
    }
    switch (tipo) {
        case 'dinero':
            return formatearDinero(valor);
        case 'booleano':
            return valor === true || valor === 'true' || valor === 1 ? 'Sí' : 'No';
        case 'fecha': {
            const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(valor));

            return m === null ? String(valor) : `${m[3]}/${m[2]}/${m[1]}`;
        }
        case 'fecha_hora': {
            // Se toma la hora local tal como la envía el backend (zona de la empresa).
            const m = /^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})/.exec(String(valor));

            return m === null ? String(valor) : `${m[3]}/${m[2]}/${m[1]} ${m[4]}:${m[5]}`;
        }
        case 'entero':
            return String(valor);
        default:
            return String(valor);
    }
}

/** Sustituye {{variable}}; rechaza variables fuera de la lista blanca y llaves sueltas. */
export function interpolar(plantilla: string, datos: DatosTicket): string {
    const resultado = plantilla.replace(PATRON_MARCADOR, (_todo, nombre: string) => formatearValor(tipoVariable(nombre), valorCrudo(datos, nombre)));
    if (resultado.includes('{{') || resultado.includes('}}')) {
        // Revisar sobre la plantilla (no sobre los datos, que pueden contener llaves legítimas).
        const sinMarcadores = plantilla.replace(PATRON_MARCADOR, '');
        if (sinMarcadores.includes('{{') || sinMarcadores.includes('}}')) {
            throw new ErrorTicket('marcador_invalido', 'Marcador mal formado en el texto del bloque.');
        }
    }

    return resultado;
}

/** Variables referenciadas en un texto. */
export function variablesEn(texto: string): string[] {
    return [...texto.matchAll(PATRON_MARCADOR)].map((m) => m[1] ?? '');
}

export function esReimpresion(datos: DatosTicket): boolean {
    const n = Number(valorCrudo(datos, 'reimpresion.numero') ?? 0);

    return Number.isFinite(n) && n > 0;
}

function nombreCondicion(nombre: string): void {
    if (!esVariablePermitida(nombre) && !esColeccionPermitida(nombre)) {
        throw new ErrorTicket('variable_desconocida', `Variable no permitida en condición: ${nombre}`);
    }
}

function iguales(valor: unknown, esperado: string | number | boolean): boolean {
    if (typeof esperado === 'boolean') {
        return valor === esperado || String(valor) === String(esperado);
    }
    const comparacion = compararDecimales(valor, esperado);
    if (comparacion !== null) {
        return comparacion === 0;
    }

    return (typeof valor === 'string' || typeof valor === 'number' || typeof valor === 'boolean') && String(valor) === String(esperado);
}

/** Evalúa una condición de visibilidad (conjunto cerrado de operadores, sin eval). */
export function evaluarCondicion(condicion: Condicion | undefined, datos: DatosTicket, profundidad = 0): boolean {
    if (condicion === undefined) {
        return true;
    }
    if (profundidad > 4) {
        throw new ErrorTicket('condicion_invalida', 'Condición demasiado anidada.');
    }
    switch (condicion.op) {
        case 'existe':
            nombreCondicion(condicion.var);

            return existe(valorCrudo(datos, condicion.var));
        case 'verdadero': {
            nombreCondicion(condicion.var);
            const v = valorCrudo(datos, condicion.var);

            return v === true || v === 'true' || v === 1;
        }
        case 'igual':
            nombreCondicion(condicion.var);

            return iguales(valorCrudo(datos, condicion.var), condicion.valor);
        case 'distinto':
            nombreCondicion(condicion.var);

            return !iguales(valorCrudo(datos, condicion.var), condicion.valor);
        case 'mayor_que': {
            nombreCondicion(condicion.var);

            return compararDecimales(valorCrudo(datos, condicion.var), condicion.valor) === 1;
        }
        case 'es_reimpresion':
            return esReimpresion(datos);
        case 'no':
            return !evaluarCondicion(condicion.condicion, datos, profundidad + 1);
        case 'y':
            return condicion.condiciones.every((c) => evaluarCondicion(c, datos, profundidad + 1));
        case 'o':
            return condicion.condiciones.some((c) => evaluarCondicion(c, datos, profundidad + 1));
        default:
            throw new ErrorTicket('condicion_invalida', 'Operador de condición no permitido.');
    }
}

/** Datos de ejemplo del catálogo, con un escenario opcional encima (vista previa sin backend). */
export function datosEjemplo(escenario?: string): DatosTicket {
    const datos: DatosTicket = {};
    for (const [nombre, def] of Object.entries(catalogo.variables)) {
        const ejemplo = (def as { ejemplo: unknown }).ejemplo;
        if (ejemplo === null || ejemplo === undefined) {
            continue;
        }
        const partes = nombre.split('.');
        let nodo = datos;
        partes.slice(0, -1).forEach((p) => {
            const hijo = nodo[p];
            if (hijo === undefined || typeof hijo !== 'object' || hijo === null) {
                nodo[p] = {};
            }
            nodo = nodo[p] as DatosTicket;
        });
        nodo[partes[partes.length - 1] ?? nombre] = ejemplo;
    }
    for (const [nombre, def] of Object.entries(catalogo.colecciones)) {
        datos[nombre] = (def as { ejemplo: unknown[] }).ejemplo.map((fila) => ({ ...(fila as object) }));
    }

    const extra = escenario === undefined ? undefined : (catalogo.escenarios as Record<string, { datos: DatosTicket } | undefined>)[escenario];

    return extra === undefined ? datos : mezclar(datos, extra.datos);
}

function mezclar(base: DatosTicket, encima: DatosTicket): DatosTicket {
    const salida: DatosTicket = { ...base };
    for (const [clave, valor] of Object.entries(encima)) {
        const previo = salida[clave];
        salida[clave] =
            valor !== null && typeof valor === 'object' && !Array.isArray(valor) && previo !== null && typeof previo === 'object' && !Array.isArray(previo)
                ? mezclar(previo as DatosTicket, valor as DatosTicket)
                : valor;
    }

    return salida;
}
