/**
 * Especificación declarativa del diseño de ticket, versión 1.
 * La misma forma la valida el backend (App\Dominios\Impresion\Servicios\ValidadorDiseno);
 * cualquier cambio aquí exige el cambio equivalente allá y en docs/impresion.md.
 */

export type AnchoPapel = 58 | 80;
export type Alineacion = 'izquierda' | 'centro' | 'derecha';
export type Tamano = 'normal' | 'doble_alto' | 'doble_ancho' | 'doble';
export type ValorCondicion = string | number | boolean;

export interface EstiloBloque {
    alineacion?: Alineacion;
    negrita?: boolean;
    tamano?: Tamano;
    invertido?: boolean;
    margen_superior?: number;
    margen_inferior?: number;
}

export type Condicion =
    | { op: 'existe'; var: string }
    | { op: 'verdadero'; var: string }
    | { op: 'igual'; var: string; valor: ValorCondicion }
    | { op: 'distinto'; var: string; valor: ValorCondicion }
    | { op: 'mayor_que'; var: string; valor: string | number }
    | { op: 'es_reimpresion' }
    | { op: 'no'; condicion: Condicion }
    | { op: 'y'; condiciones: Condicion[] }
    | { op: 'o'; condiciones: Condicion[] };

interface BloqueBase {
    id: string;
    estilo?: EstiloBloque;
    visible_si?: Condicion;
}

export interface BloqueTexto extends BloqueBase {
    tipo: 'texto';
    contenido: string;
}

export interface BloqueLegal extends BloqueBase {
    tipo: 'legal';
    contenido: string;
}

export interface BloqueCampo extends BloqueBase {
    tipo: 'campo';
    etiqueta: string;
    valor: string;
    valor_negrita?: boolean;
}

export interface BloqueImagen extends BloqueBase {
    tipo: 'imagen';
    recurso: string;
}

export interface BloqueSeparador extends BloqueBase {
    tipo: 'separador';
    linea?: 'solida' | 'punteada' | 'guiones' | 'doble';
}

export interface ColumnaTabla {
    campo: 'concepto' | 'monto';
    titulo: string;
    peso: number;
    alineacion?: Alineacion;
}

export interface BloqueTabla extends BloqueBase {
    tipo: 'tabla';
    origen: 'desglose';
    encabezado?: boolean;
    columnas: ColumnaTabla[];
}

export interface BloqueQr extends BloqueBase {
    tipo: 'qr';
    contenido: string;
    modulo?: number;
}

export interface BloqueCodigoBarras extends BloqueBase {
    tipo: 'codigo_barras';
    contenido: string;
    alto?: number;
    modulo?: number;
    mostrar_texto?: boolean;
}

export interface BloqueEspacio extends BloqueBase {
    tipo: 'espacio';
    alto: number;
}

export interface BloqueFirma extends BloqueBase {
    tipo: 'firma';
    leyenda?: string;
}

export type Bloque =
    | BloqueTexto
    | BloqueLegal
    | BloqueCampo
    | BloqueImagen
    | BloqueSeparador
    | BloqueTabla
    | BloqueQr
    | BloqueCodigoBarras
    | BloqueEspacio
    | BloqueFirma;

export type TipoBloque = Bloque['tipo'];

export interface FondoDiseno {
    recurso: string;
    posicion?: 'arriba' | 'centro' | 'mosaico';
}

export interface DisenoTicket {
    version: 1;
    ancho_papel: AnchoPapel;
    margen?: { izquierdo?: number; derecho?: number };
    fondo?: FondoDiseno;
    bloques: Bloque[];
}

/** Datos anidados por grupo: { pago: { monto: '1250.00' }, desglose: [...] }. */
export type DatosTicket = Record<string, unknown>;

/**
 * Mapa de bits monocromo empaquetado: filas de ceil(ancho/8) bytes, bit 7 = píxel
 * izquierdo, 1 = negro. Es exactamente el formato de GS v 0 y de PBM (P4).
 */
export interface MapaBits {
    ancho: number;
    alto: number;
    datos: Uint8Array;
}

export interface OpcionesRender {
    /** Ancho del lienzo; por omisión 384 (58 mm) o 576 (80 mm) según el diseño. */
    anchoPx?: number;
    /** Recursos rasterizados por el backend (uuid → mapa de bits). */
    recursos?: Readonly<Record<string, MapaBits>>;
    /** Salida ESC/POS: 'raster' (por omisión, idéntico píxel a píxel) o 'texto'. */
    modoEscpos?: 'raster' | 'texto';
    /** Líneas de avance al final (ESC d n). Por omisión 4. */
    avanceFinal?: number;
    /** Agregar corte de papel (GS V). Por omisión false (las portátiles no cortan). */
    cortar?: boolean;
    /** Filas por comando GS v 0 (búfer de la impresora). Por omisión 128. */
    altoBanda?: number;
}

export interface LineaTexto {
    texto: string;
    x: number;
    y: number;
    alineacion: Alineacion;
    negrita: boolean;
    tamano: Tamano;
    invertido: boolean;
}

/** Operación intermedia: un bloque ya maquetado en el lienzo. */
export interface OperacionTicket {
    bloque: string;
    tipo: TipoBloque;
    y: number;
    alto: number;
    /** Solo bloques de texto (texto, legal, campo, tabla, firma): líneas maquetadas. */
    lineas: LineaTexto[];
    /** true si la operación contiene gráficos (imagen, QR, barras, líneas). */
    grafico: boolean;
}

export interface ResultadoRender {
    operaciones: OperacionTicket[];
    mapaBits: MapaBits;
    escpos: Uint8Array;
}
