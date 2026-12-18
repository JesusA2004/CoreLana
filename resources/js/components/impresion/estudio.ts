/**
 * Lógica pura del estudio de tickets (sin DOM): bloques nuevos con valores por omisión,
 * reordenar / duplicar / eliminar, historial deshacer-rehacer y ubicación de los errores de
 * validación del backend (`bloques[3].valor`) en su bloque. El render es siempre el del motor.
 */
import type {
    AnchoPapel,
    Bloque,
    Condicion,
    DisenoTicket,
    TipoBloque,
} from '@/lib/ticket';

export type DescripcionBloque = {
    tipo: TipoBloque;
    nombre: string;
    descripcion: string;
};

export const BLOQUES: DescripcionBloque[] = [
    {
        tipo: 'texto',
        nombre: 'Texto',
        descripcion: 'Título o leyenda con variables',
    },
    {
        tipo: 'campo',
        nombre: 'Campo',
        descripcion: 'Etiqueta y valor en dos columnas',
    },
    { tipo: 'imagen', nombre: 'Imagen', descripcion: 'Logotipo de la empresa' },
    { tipo: 'separador', nombre: 'Separador', descripcion: 'Línea divisoria' },
    {
        tipo: 'tabla',
        nombre: 'Desglose',
        descripcion: 'Conceptos y montos aplicados',
    },
    { tipo: 'qr', nombre: 'Código QR', descripcion: 'Validación o enlace' },
    {
        tipo: 'codigo_barras',
        nombre: 'Código de barras',
        descripcion: 'Code 128',
    },
    { tipo: 'espacio', nombre: 'Espacio', descripcion: 'Aire entre bloques' },
    {
        tipo: 'legal',
        nombre: 'Leyenda legal',
        descripcion: 'Texto largo en letra normal',
    },
    { tipo: 'firma', nombre: 'Firma', descripcion: 'Línea para firmar' },
];

export function nombreBloque(tipo: string): string {
    return BLOQUES.find((b) => b.tipo === tipo)?.nombre ?? tipo;
}

export function idUnico(base: string, existentes: Iterable<string>): string {
    const usados = new Set(existentes);
    const raiz = base.replace(/[^A-Za-z0-9_-]/g, '_').slice(0, 30) || 'bloque';

    if (!usados.has(raiz)) {
        return raiz;
    }

    for (let n = 2; n < 10000; n++) {
        const candidato = `${raiz}_${n}`;

        if (!usados.has(candidato)) {
            return candidato;
        }
    }

    return `${raiz}_${Date.now().toString(36)}`.slice(0, 40);
}

export function nuevoBloque(
    tipo: TipoBloque,
    existentes: Iterable<string>,
    recurso?: string,
): Bloque {
    const id = idUnico(tipo, existentes);

    switch (tipo) {
        case 'texto':
            return {
                id,
                tipo,
                contenido: '{{empresa.nombre}}',
                estilo: { alineacion: 'centro', negrita: true },
            };
        case 'legal':
            return { id, tipo, contenido: 'Conserve este comprobante.' };
        case 'campo':
            return {
                id,
                tipo,
                etiqueta: 'Recibido',
                valor: '{{pago.monto}}',
                valor_negrita: true,
            };
        case 'imagen':
            return {
                id,
                tipo,
                recurso: recurso ?? '',
                estilo: { alineacion: 'centro' },
            };
        case 'separador':
            return { id, tipo, linea: 'guiones' };
        case 'tabla':
            return {
                id,
                tipo,
                origen: 'desglose',
                encabezado: true,
                columnas: [
                    { campo: 'concepto', titulo: 'Concepto', peso: 3 },
                    {
                        campo: 'monto',
                        titulo: 'Monto',
                        peso: 2,
                        alineacion: 'derecha',
                    },
                ],
            };
        case 'qr':
            return {
                id,
                tipo,
                contenido: '{{qr.url_validacion}}',
                modulo: 4,
                estilo: { alineacion: 'centro' },
            };
        case 'codigo_barras':
            return {
                id,
                tipo,
                contenido: '{{folio}}',
                alto: 64,
                modulo: 2,
                mostrar_texto: true,
                estilo: { alineacion: 'centro' },
            };
        case 'espacio':
            return { id, tipo, alto: 16 };
        case 'firma':
            return { id, tipo, leyenda: 'Firma del cliente' };
    }
}

export function disenoInicial(ancho: AnchoPapel): DisenoTicket {
    const bloques: Bloque[] = [];
    const ids = (): string[] => bloques.map((b) => b.id);
    bloques.push({
        id: 'empresa',
        tipo: 'texto',
        contenido: '{{empresa.nombre}}',
        estilo: { alineacion: 'centro', negrita: true, tamano: 'doble_alto' },
    });
    bloques.push({
        id: 'sucursal',
        tipo: 'texto',
        contenido: '{{sucursal.nombre}}',
        estilo: { alineacion: 'centro' },
    });
    bloques.push(nuevoBloque('separador', ids()));
    bloques.push({
        id: 'contrato',
        tipo: 'campo',
        etiqueta: 'Contrato',
        valor: '{{credito.numero_contrato}}',
    });
    bloques.push({
        id: 'monto',
        tipo: 'campo',
        etiqueta: 'Recibido',
        valor: '{{pago.monto}}',
        valor_negrita: true,
    });
    bloques.push({
        id: 'folio',
        tipo: 'campo',
        etiqueta: 'Folio',
        valor: '{{folio}}',
    });
    bloques.push({
        id: 'fecha',
        tipo: 'campo',
        etiqueta: 'Fecha',
        valor: '{{fecha_hora}}',
    });

    return {
        version: 1,
        ancho_papel: ancho,
        margen: { izquierdo: 8, derecho: 8 },
        bloques,
    };
}

export function clonar<T>(valor: T): T {
    return JSON.parse(JSON.stringify(valor)) as T;
}

/** Mueve el bloque `desde` a la posición `hasta` (índices sobre la lista resultante). */
export function moverA<T>(
    lista: readonly T[],
    desde: number,
    hasta: number,
): T[] {
    const copia = [...lista];

    if (desde < 0 || desde >= copia.length) {
        return copia;
    }

    const destino = Math.max(0, Math.min(copia.length - 1, hasta));
    const [elemento] = copia.splice(desde, 1);
    copia.splice(destino, 0, elemento as T);

    return copia;
}

export function duplicarBloque(
    bloques: readonly Bloque[],
    indice: number,
): Bloque[] {
    const original = bloques[indice];

    if (!original) {
        return [...bloques];
    }

    const copia = clonar(original);
    copia.id = idUnico(
        original.id,
        bloques.map((b) => b.id),
    );
    const resultado = [...bloques];
    resultado.splice(indice + 1, 0, copia);

    return resultado;
}

export function insertarDespues(
    bloques: readonly Bloque[],
    indice: number | null,
    bloque: Bloque,
): Bloque[] {
    const resultado = [...bloques];
    const posicion =
        indice === null || indice < 0
            ? resultado.length
            : Math.min(resultado.length, indice + 1);
    resultado.splice(posicion, 0, bloque);

    return resultado;
}

/** Recursos (uuid) que cita el diseño: imágenes y fondo. */
export function recursosCitados(diseno: DisenoTicket): string[] {
    const uuids = new Set<string>();

    for (const b of diseno.bloques) {
        if (b.tipo === 'imagen' && b.recurso) {
            uuids.add(b.recurso);
        }
    }

    if (diseno.fondo?.recurso) {
        uuids.add(diseno.fondo.recurso);
    }

    return [...uuids];
}

export type ErrorRuta = { ruta: string; mensaje: string };

/**
 * Agrupa los errores del backend (`bloques[3].valor` o `bloques.3.valor`) por id de bloque.
 * Los que no son de un bloque (margen, fondo, `$`) van en la clave `diseno`.
 */
export function erroresPorBloque(
    errores: readonly ErrorRuta[],
    diseno: DisenoTicket,
): Record<string, string[]> {
    const salida: Record<string, string[]> = {};

    for (const e of errores) {
        const coincidencia = /^bloques(?:\[(\d+)\]|\.(\d+))/.exec(e.ruta);
        const indice = coincidencia
            ? Number(coincidencia[1] ?? coincidencia[2])
            : null;
        const clave =
            indice !== null && diseno.bloques[indice]
                ? diseno.bloques[indice].id
                : 'diseno';
        (salida[clave] ??= []).push(e.mensaje);
    }

    return salida;
}

export function leerErroresDiseno(detalles: unknown): ErrorRuta[] {
    const errores = (detalles as { errores?: unknown } | null)?.errores;

    if (!Array.isArray(errores)) {
        return [];
    }

    return errores.filter(
        (e): e is ErrorRuta =>
            typeof e === 'object' &&
            e !== null &&
            typeof (e as ErrorRuta).ruta === 'string' &&
            typeof (e as ErrorRuta).mensaje === 'string',
    );
}

/** Historial local de diseños (deshacer/rehacer) por instantáneas serializadas. */
export class Historial {
    private pila: string[] = [];
    private posicion = -1;

    constructor(private readonly limite = 100) {}

    registrar(diseno: DisenoTicket): void {
        const instantanea = JSON.stringify(diseno);

        if (this.pila[this.posicion] === instantanea) {
            return;
        }

        this.pila = this.pila.slice(0, this.posicion + 1);
        this.pila.push(instantanea);

        if (this.pila.length > this.limite) {
            this.pila.shift();
        }

        this.posicion = this.pila.length - 1;
    }

    get puedeDeshacer(): boolean {
        return this.posicion > 0;
    }

    get puedeRehacer(): boolean {
        return this.posicion < this.pila.length - 1;
    }

    deshacer(): DisenoTicket | null {
        if (!this.puedeDeshacer) {
            return null;
        }

        this.posicion--;

        return JSON.parse(this.pila[this.posicion] as string) as DisenoTicket;
    }

    rehacer(): DisenoTicket | null {
        if (!this.puedeRehacer) {
            return null;
        }

        this.posicion++;

        return JSON.parse(this.pila[this.posicion] as string) as DisenoTicket;
    }

    reiniciar(diseno: DisenoTicket): void {
        this.pila = [JSON.stringify(diseno)];
        this.posicion = 0;
    }
}

/** Fragmentos de 512 bytes para la característica BLE de la impresora (docs/impresion.md). */
export function trocear(bytes: Uint8Array, tamano = 512): Uint8Array[] {
    const partes: Uint8Array[] = [];

    for (let i = 0; i < bytes.length; i += tamano) {
        partes.push(bytes.subarray(i, Math.min(bytes.length, i + tamano)));
    }

    return partes;
}

// ---- Condiciones de visibilidad -------------------------------------------------------

export type OperadorCondicion = Condicion['op'];

export const OPERADORES: { op: OperadorCondicion; etiqueta: string }[] = [
    { op: 'existe', etiqueta: 'Tiene valor' },
    { op: 'verdadero', etiqueta: 'Es verdadero' },
    { op: 'igual', etiqueta: 'Es igual a' },
    { op: 'distinto', etiqueta: 'Es distinto de' },
    { op: 'mayor_que', etiqueta: 'Es mayor que' },
    { op: 'es_reimpresion', etiqueta: 'Es reimpresión' },
    { op: 'no', etiqueta: 'No se cumple' },
    { op: 'y', etiqueta: 'Se cumplen todas' },
    { op: 'o', etiqueta: 'Se cumple alguna' },
];

/** Cambia el operador conservando lo que se pueda (variable, valor, subcondiciones). */
export function cambiarOperador(
    actual: Condicion,
    op: OperadorCondicion,
    variablePorOmision: string,
): Condicion {
    const variable = 'var' in actual ? actual.var : variablePorOmision;
    const valor = 'valor' in actual ? actual.valor : '0';
    const hijas: Condicion[] =
        'condiciones' in actual
            ? actual.condiciones
            : 'condicion' in actual
              ? [actual.condicion]
              : [{ op: 'existe', var: variable }];

    switch (op) {
        case 'existe':
        case 'verdadero':
            return { op, var: variable };
        case 'igual':
        case 'distinto':
            return { op, var: variable, valor };
        case 'mayor_que':
            return {
                op,
                var: variable,
                valor: typeof valor === 'boolean' ? '0' : valor,
            };
        case 'es_reimpresion':
            return { op };
        case 'no':
            return {
                op,
                condicion: hijas[0] ?? { op: 'existe', var: variable },
            };
        case 'y':
        case 'o':
            return {
                op,
                condiciones: hijas.length
                    ? hijas
                    : [{ op: 'existe', var: variable }],
            };
    }
}
