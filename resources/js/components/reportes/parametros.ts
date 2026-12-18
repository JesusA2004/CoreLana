/**
 * Traduce las reglas de validación que publica GET /reportes/tipos/{tipo} (reglas de Laravel por
 * parámetro) a campos de formulario. El backend vuelve a validar todo; esto solo arma la captura.
 */

export type TipoCampo = 'fecha' | 'corte' | 'calendario' | 'periodo' | 'sucursales' | 'booleano' | 'entero' | 'estados' | 'texto';

export type CampoParametro = {
    clave: string;
    tipo: TipoCampo;
    etiqueta: string;
    obligatorio: boolean;
    /** Obligatorio solo si este otro parámetro está vacío (required_without). */
    salvoSi: string | null;
    minimo?: number;
    maximo?: number;
};

const ETIQUETAS: Record<string, string> = {
    desde: 'Desde',
    hasta: 'Hasta',
    periodo: 'Periodo',
    calendario: 'Calendario',
    sucursales: 'Sucursales',
    corte: 'Corte',
    anio: 'Año',
    solo_opex: 'Solo OPEX',
    solo_aplicados: 'Solo gastos aplicados',
    estados: 'Estados',
    tipo_kpi: 'Tipo de KPI',
};

/** Orden de captura: rango primero, luego filtros. */
const ORDEN = ['corte', 'periodo', 'calendario', 'desde', 'hasta', 'anio', 'sucursales', 'estados', 'tipo_kpi', 'solo_opex', 'solo_aplicados'];

export const ESTADOS_GASTO = ['borrador', 'solicitado', 'autorizado', 'pagado', 'comprobado', 'rechazado', 'cancelado', 'reversado'] as const;

function etiquetaDe(clave: string): string {
    return ETIQUETAS[clave] ?? clave.charAt(0).toUpperCase() + clave.slice(1).replace(/_/g, ' ');
}

function comoLista(reglas: string[] | string): string[] {
    return Array.isArray(reglas) ? reglas.map(String) : String(reglas).split('|');
}

export function campoDeReglas(clave: string, reglasCrudas: string[] | string): CampoParametro {
    const reglas = comoLista(reglasCrudas);
    const tiene = (r: string) => reglas.some((x) => x === r || x.startsWith(`${r}:`));
    const valor = (r: string) => reglas.find((x) => x.startsWith(`${r}:`))?.slice(r.length + 1) ?? null;

    let tipo: TipoCampo = 'texto';

    if (clave === 'corte') {
        tipo = 'corte';
    } else if (clave === 'calendario') {
        tipo = 'calendario';
    } else if (clave === 'periodo') {
        tipo = 'periodo';
    } else if (clave === 'sucursales') {
        tipo = 'sucursales';
    } else if (clave === 'estados') {
        tipo = 'estados';
    } else if (reglas.includes('date_format:Y-m-d') || reglas.includes('date')) {
        tipo = 'fecha';
    } else if (tiene('boolean')) {
        tipo = 'booleano';
    } else if (tiene('integer')) {
        tipo = 'entero';
    }

    const campo: CampoParametro = {
        clave,
        tipo,
        etiqueta: etiquetaDe(clave),
        obligatorio: reglas.includes('required'),
        salvoSi: valor('required_without'),
    };

    const entre = valor('between');

    if (entre) {
        const [a, b] = entre.split(',').map(Number);
        campo.minimo = a;
        campo.maximo = b;
    }

    return campo;
}

export function camposDeParametros(parametros: Record<string, string[] | string> | null | undefined): CampoParametro[] {
    return Object.entries(parametros ?? {})
        .filter(([clave]) => !clave.includes('.'))
        .map(([clave, reglas]) => campoDeReglas(clave, reglas))
        .sort((a, b) => {
            const ia = ORDEN.indexOf(a.clave);
            const ib = ORDEN.indexOf(b.clave);

            return (ia === -1 ? 99 : ia) - (ib === -1 ? 99 : ib);
        });
}

export type ValoresParametros = Record<string, string | boolean | string[]>;

function vacio(v: unknown): boolean {
    return v === undefined || v === null || v === '' || (Array.isArray(v) && v.length === 0) || v === false;
}

/**
 * Valida lo mínimo para responder rápido (lo obligatorio y el orden de fechas) con mensajes que dicen
 * qué falta. El backend es la autoridad.
 */
export function faltantes(campos: CampoParametro[], valores: ValoresParametros): Record<string, string> {
    const errores: Record<string, string> = {};

    for (const c of campos) {
        if (c.tipo === 'booleano') {
            continue;
        }

        const v = valores[c.clave];
        const requerido = c.obligatorio || (c.salvoSi !== null && vacio(valores[c.salvoSi]));

        if (requerido && vacio(v)) {
            errores[c.clave] =
                c.salvoSi !== null ? `Falta la fecha "${c.etiqueta.toLowerCase()}" o elige un periodo.` : `Falta ${articulo(c)} ${c.etiqueta.toLowerCase()}.`;
        }

        if (c.tipo === 'entero' && !vacio(v)) {
            const n = Number(v);

            if (!Number.isInteger(n) || (c.minimo !== undefined && n < c.minimo) || (c.maximo !== undefined && n > c.maximo)) {
                errores[c.clave] = `El ${c.etiqueta.toLowerCase()} debe estar entre ${c.minimo} y ${c.maximo}.`;
            }
        }
    }

    const desde = valores.desde;
    const hasta = valores.hasta;

    if (typeof desde === 'string' && typeof hasta === 'string' && desde && hasta && hasta < desde) {
        errores.hasta = 'La fecha "hasta" no puede ser anterior a "desde".';
    }

    return errores;
}

function articulo(c: CampoParametro): string {
    return ['fecha', 'sucursales'].includes(c.tipo) || c.clave === 'hasta' || c.clave === 'desde' ? 'la' : 'el';
}

/** Arma el cuerpo `parametros` sin vacíos (el backend no recibe claves sin valor). */
export function limpiarParametros(campos: CampoParametro[], valores: ValoresParametros): Record<string, unknown> {
    const salida: Record<string, unknown> = {};

    for (const c of campos) {
        const v = valores[c.clave];

        if (c.tipo === 'booleano') {
            if (v === true) {
                salida[c.clave] = true;
            }

            continue;
        }

        if (vacio(v)) {
            continue;
        }

        salida[c.clave] = c.tipo === 'entero' ? Number(v) : v;
    }

    return salida;
}

/** Valores iniciales sensatos: mes en curso para rangos y año actual. */
export function valoresIniciales(campos: CampoParametro[], hoy: Date = new Date(), previos: ValoresParametros = {}): ValoresParametros {
    const y = hoy.getFullYear();
    const m = String(hoy.getMonth() + 1).padStart(2, '0');
    const d = String(hoy.getDate()).padStart(2, '0');
    const valores: ValoresParametros = {};

    for (const c of campos) {
        if (previos[c.clave] !== undefined) {
            valores[c.clave] = previos[c.clave]!;
        } else if (c.clave === 'desde') {
            valores[c.clave] = `${y}-${m}-01`;
        } else if (c.clave === 'hasta') {
            valores[c.clave] = `${y}-${m}-${d}`;
        } else if (c.clave === 'anio') {
            valores[c.clave] = String(y);
        } else if (c.tipo === 'sucursales' || c.tipo === 'estados') {
            valores[c.clave] = [];
        } else if (c.tipo === 'booleano') {
            valores[c.clave] = false;
        } else {
            valores[c.clave] = '';
        }
    }

    return valores;
}

/** Grupo visual del catálogo. */
export function familiaReporte(clave: string): 'lendus' | 'gastos' | 'cartera' | 'otros' {
    if (clave.endsWith('_lendus')) {
        return 'lendus';
    }

    if (clave.startsWith('gastos') || clave.startsWith('costo') || clave.startsWith('opex')) {
        return 'gastos';
    }

    if (clave.startsWith('cartera')) {
        return 'cartera';
    }

    return 'otros';
}
