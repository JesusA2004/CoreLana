<script setup lang="ts">
import { computed, ref } from 'vue';
import {
    AlignCenter,
    AlignLeft,
    AlignRight,
    Bold,
    Braces,
    Contrast,
    Eye,
    EyeOff,
    TriangleAlert,
} from '@lucide/vue';
import type {
    Alineacion,
    Bloque,
    Condicion,
    EstiloBloque,
    Tamano,
} from '@/lib/ticket';
import type { RecursoTicket, VariableCatalogo } from '@/lib/api/impresion';
import EditorCondicion from './EditorCondicion.vue';
import { nombreBloque } from './estudio';

/** Inspector del bloque seleccionado: propiedades tipadas, estilo ESC/POS y `visible_si`. */
const props = defineProps<{
    bloque: Bloque;
    variables: VariableCatalogo[];
    logos: RecursoTicket[];
    errores: string[];
    soloLectura?: boolean;
}>();

const emit = defineEmits<{ 'update:bloque': [bloque: Bloque] }>();

const nombresVariables = computed(() => props.variables.map((v) => v.nombre));
const campoActivo = ref<{
    clave: string;
    el: HTMLInputElement | HTMLTextAreaElement;
} | null>(null);
const menuVariables = ref(false);

function actualizar(parcial: Record<string, unknown>): void {
    emit('update:bloque', { ...props.bloque, ...parcial } as Bloque);
}

function estilo(parcial: Partial<EstiloBloque>): void {
    const nuevo: EstiloBloque = { ...props.bloque.estilo, ...parcial };

    for (const [k, v] of Object.entries(nuevo)) {
        if (
            v === undefined ||
            v === false ||
            v === 0 ||
            (k === 'tamano' && v === 'normal') ||
            (k === 'alineacion' && v === 'izquierda')
        ) {
            delete (nuevo as Record<string, unknown>)[k];
        }
    }

    actualizar({ estilo: Object.keys(nuevo).length ? nuevo : undefined });
}

function enfocar(clave: string, evento: FocusEvent): void {
    campoActivo.value = {
        clave,
        el: evento.target as HTMLInputElement | HTMLTextAreaElement,
    };
}

function insertarVariable(nombre: string): void {
    menuVariables.value = false;
    const activo = campoActivo.value;
    const clave = activo?.clave ?? camposTexto.value[0]?.clave;

    if (!clave) {
        return;
    }

    const actual = String(
        (props.bloque as unknown as Record<string, unknown>)[clave] ?? '',
    );
    const marcador = `{{${nombre}}}`;
    const inicio = activo?.el.selectionStart ?? actual.length;
    const fin = activo?.el.selectionEnd ?? actual.length;
    actualizar({
        [clave]: actual.slice(0, inicio) + marcador + actual.slice(fin),
    });
    requestAnimationFrame(() => {
        activo?.el.focus();
        activo?.el.setSelectionRange(
            inicio + marcador.length,
            inicio + marcador.length,
        );
    });
}

const camposTexto = computed<
    { clave: string; etiqueta: string; largo: number; multilinea: boolean }[]
>(() => {
    switch (props.bloque.tipo) {
        case 'texto':
            return [
                {
                    clave: 'contenido',
                    etiqueta: 'Contenido',
                    largo: 1000,
                    multilinea: true,
                },
            ];
        case 'legal':
            return [
                {
                    clave: 'contenido',
                    etiqueta: 'Contenido',
                    largo: 2000,
                    multilinea: true,
                },
            ];
        case 'campo':
            return [
                {
                    clave: 'etiqueta',
                    etiqueta: 'Etiqueta',
                    largo: 80,
                    multilinea: false,
                },
                {
                    clave: 'valor',
                    etiqueta: 'Valor',
                    largo: 300,
                    multilinea: false,
                },
            ];
        case 'qr':
            return [
                {
                    clave: 'contenido',
                    etiqueta: 'Contenido',
                    largo: 300,
                    multilinea: false,
                },
            ];
        case 'codigo_barras':
            return [
                {
                    clave: 'contenido',
                    etiqueta: 'Contenido',
                    largo: 80,
                    multilinea: false,
                },
            ];
        case 'firma':
            return [
                {
                    clave: 'leyenda',
                    etiqueta: 'Leyenda',
                    largo: 120,
                    multilinea: false,
                },
            ];
        default:
            return [];
    }
});

const ALINEACIONES: {
    valor: Alineacion;
    icono: typeof AlignLeft;
    etiqueta: string;
}[] = [
    { valor: 'izquierda', icono: AlignLeft, etiqueta: 'Izquierda' },
    { valor: 'centro', icono: AlignCenter, etiqueta: 'Centro' },
    { valor: 'derecha', icono: AlignRight, etiqueta: 'Derecha' },
];
const TAMANOS: { valor: Tamano; etiqueta: string }[] = [
    { valor: 'normal', etiqueta: 'Normal' },
    { valor: 'doble_alto', etiqueta: 'Doble alto' },
    { valor: 'doble_ancho', etiqueta: 'Doble ancho' },
    { valor: 'doble', etiqueta: 'Doble' },
];

const conEstiloTexto = computed(() =>
    ['texto', 'legal', 'campo', 'firma', 'tabla'].includes(props.bloque.tipo),
);

function condicion(c: Condicion | undefined): void {
    actualizar({ visible_si: c });
}

function numero(texto: string, minimo: number, maximo: number): number {
    const n = Math.round(Number(texto));

    return Number.isFinite(n) ? Math.max(minimo, Math.min(maximo, n)) : minimo;
}

const control =
    'h-8 w-full rounded-md border border-input bg-card px-2.5 text-sm focus-visible:outline-2 focus-visible:outline-ring disabled:opacity-60';
</script>

<template>
    <fieldset :disabled="soloLectura" class="space-y-5">
        <header class="flex items-center justify-between gap-2">
            <div>
                <p class="text-meta text-muted-foreground">
                    {{ nombreBloque(bloque.tipo) }}
                </p>
                <p class="clave text-xs text-muted-foreground">
                    {{ bloque.id }}
                </p>
            </div>
            <div v-if="camposTexto.length" class="relative">
                <button
                    type="button"
                    class="inline-flex h-8 items-center gap-1.5 rounded-md border bg-card px-2.5 text-sm hover:bg-muted"
                    :aria-expanded="menuVariables"
                    @click="menuVariables = !menuVariables"
                >
                    <Braces class="size-4 text-primary" aria-hidden="true" />
                    Variable
                </button>
                <Transition name="desvanecer">
                    <ul
                        v-if="menuVariables"
                        class="absolute right-0 z-20 mt-1 max-h-72 w-72 overflow-y-auto rounded-md border bg-popover p-1 shadow-e2"
                        role="listbox"
                        aria-label="Variables"
                    >
                        <li v-for="v in variables" :key="v.nombre">
                            <button
                                type="button"
                                role="option"
                                class="flex w-full flex-col items-start rounded-sm px-2 py-1.5 text-left hover:bg-muted"
                                @mousedown.prevent
                                @click="insertarVariable(v.nombre)"
                            >
                                <span class="clave text-xs text-primary">{{
                                    v.nombre
                                }}</span>
                                <span class="text-xs text-muted-foreground">{{
                                    v.descripcion
                                }}</span>
                            </button>
                        </li>
                    </ul>
                </Transition>
            </div>
        </header>

        <ul
            v-if="errores.length"
            class="space-y-1 rounded-md border border-negativo/30 bg-negativo-tenue px-3 py-2 text-sm"
            role="alert"
        >
            <li v-for="(e, i) in errores" :key="i" class="flex gap-2">
                <TriangleAlert
                    class="mt-0.5 size-4 shrink-0 text-negativo"
                    aria-hidden="true"
                />{{ e }}
            </li>
        </ul>

        <div v-for="c in camposTexto" :key="c.clave" class="space-y-1.5">
            <label :for="`campo-${c.clave}`" class="text-sm font-medium">{{
                c.etiqueta
            }}</label>
            <textarea
                v-if="c.multilinea"
                :id="`campo-${c.clave}`"
                :value="
                    String(
                        (bloque as unknown as Record<string, unknown>)[
                            c.clave
                        ] ?? '',
                    )
                "
                :maxlength="c.largo"
                rows="3"
                class="w-full rounded-md border border-input bg-card px-2.5 py-2 clave text-sm focus-visible:outline-2 focus-visible:outline-ring"
                @focus="enfocar(c.clave, $event)"
                @input="
                    actualizar({
                        [c.clave]: ($event.target as HTMLTextAreaElement).value,
                    })
                "
            />
            <input
                v-else
                :id="`campo-${c.clave}`"
                :value="
                    String(
                        (bloque as unknown as Record<string, unknown>)[
                            c.clave
                        ] ?? '',
                    )
                "
                :maxlength="c.largo"
                :class="[control, 'clave']"
                @focus="enfocar(c.clave, $event)"
                @input="
                    actualizar({
                        [c.clave]: ($event.target as HTMLInputElement).value,
                    })
                "
            />
        </div>

        <label
            v-if="bloque.tipo === 'campo'"
            class="flex items-center gap-2 text-sm"
        >
            <input
                type="checkbox"
                class="size-4 accent-(--primary)"
                :checked="bloque.valor_negrita === true"
                @change="
                    actualizar({
                        valor_negrita:
                            ($event.target as HTMLInputElement).checked ||
                            undefined,
                    })
                "
            />
            Valor en negrita
        </label>

        <div v-if="bloque.tipo === 'imagen'" class="space-y-1.5">
            <label for="campo-recurso" class="text-sm font-medium"
                >Logotipo</label
            >
            <select
                id="campo-recurso"
                :class="control"
                :value="bloque.recurso"
                @change="
                    actualizar({
                        recurso: ($event.target as HTMLSelectElement).value,
                    })
                "
            >
                <option value="" disabled>Elige un logotipo</option>
                <option v-for="r in logos" :key="r.uuid" :value="r.uuid">
                    {{ r.nombre }} · {{ r.raster.ancho }}×{{ r.raster.alto }} px
                </option>
            </select>
        </div>

        <div v-if="bloque.tipo === 'separador'" class="space-y-1.5">
            <span class="text-sm font-medium">Línea</span>
            <div class="grid grid-cols-4 gap-1">
                <button
                    v-for="l in [
                        'solida',
                        'punteada',
                        'guiones',
                        'doble',
                    ] as const"
                    :key="l"
                    type="button"
                    class="h-8 rounded-md border text-xs capitalize transition-colors duration-(--dur-instant)"
                    :class="
                        (bloque.linea ?? 'solida') === l
                            ? 'border-primary bg-primary/10 text-primary'
                            : 'hover:bg-muted'
                    "
                    :aria-pressed="(bloque.linea ?? 'solida') === l"
                    @click="actualizar({ linea: l })"
                >
                    {{ l === 'solida' ? 'Sólida' : l }}
                </button>
            </div>
        </div>

        <div v-if="bloque.tipo === 'espacio'" class="space-y-1.5">
            <label for="campo-alto" class="text-sm font-medium"
                >Alto (px)</label
            >
            <input
                id="campo-alto"
                type="number"
                min="1"
                max="400"
                :class="control"
                :value="bloque.alto"
                @input="
                    actualizar({
                        alto: numero(
                            ($event.target as HTMLInputElement).value,
                            1,
                            400,
                        ),
                    })
                "
            />
        </div>

        <div v-if="bloque.tipo === 'qr'" class="space-y-1.5">
            <label for="campo-modulo" class="text-sm font-medium"
                >Tamaño del módulo: {{ bloque.modulo ?? 4 }} px</label
            >
            <input
                id="campo-modulo"
                type="range"
                min="1"
                max="10"
                class="w-full accent-(--primary)"
                :value="bloque.modulo ?? 4"
                @input="
                    actualizar({
                        modulo: numero(
                            ($event.target as HTMLInputElement).value,
                            1,
                            10,
                        ),
                    })
                "
            />
        </div>

        <template v-if="bloque.tipo === 'codigo_barras'">
            <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1.5">
                    <label for="campo-alto-barras" class="text-sm font-medium"
                        >Alto (px)</label
                    >
                    <input
                        id="campo-alto-barras"
                        type="number"
                        min="16"
                        max="240"
                        :class="control"
                        :value="bloque.alto ?? 64"
                        @input="
                            actualizar({
                                alto: numero(
                                    ($event.target as HTMLInputElement).value,
                                    16,
                                    240,
                                ),
                            })
                        "
                    />
                </div>
                <div class="space-y-1.5">
                    <label for="campo-modulo-barras" class="text-sm font-medium"
                        >Módulo</label
                    >
                    <input
                        id="campo-modulo-barras"
                        type="number"
                        min="1"
                        max="4"
                        :class="control"
                        :value="bloque.modulo ?? 2"
                        @input="
                            actualizar({
                                modulo: numero(
                                    ($event.target as HTMLInputElement).value,
                                    1,
                                    4,
                                ),
                            })
                        "
                    />
                </div>
            </div>
            <label class="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    class="size-4 accent-(--primary)"
                    :checked="bloque.mostrar_texto !== false"
                    @change="
                        actualizar({
                            mostrar_texto: ($event.target as HTMLInputElement)
                                .checked,
                        })
                    "
                />
                Mostrar el texto debajo
            </label>
        </template>

        <template v-if="bloque.tipo === 'tabla'">
            <label class="flex items-center gap-2 text-sm">
                <input
                    type="checkbox"
                    class="size-4 accent-(--primary)"
                    :checked="bloque.encabezado === true"
                    @change="
                        actualizar({
                            encabezado: ($event.target as HTMLInputElement)
                                .checked,
                        })
                    "
                />
                Mostrar encabezado
            </label>
            <div class="space-y-2">
                <span class="text-sm font-medium">Columnas</span>
                <div
                    v-for="(col, i) in bloque.columnas"
                    :key="i"
                    class="grid grid-cols-[1fr_4rem] gap-2"
                >
                    <input
                        :class="control"
                        :value="col.titulo"
                        maxlength="40"
                        :aria-label="`Título de la columna ${col.campo}`"
                        @input="
                            actualizar({
                                columnas: bloque.columnas.map((c, j) =>
                                    j === i
                                        ? {
                                              ...c,
                                              titulo: (
                                                  $event.target as HTMLInputElement
                                              ).value,
                                          }
                                        : c,
                                ),
                            })
                        "
                    />
                    <input
                        type="number"
                        min="1"
                        max="10"
                        :class="control"
                        :value="col.peso"
                        :aria-label="`Ancho relativo de ${col.titulo}`"
                        @input="
                            actualizar({
                                columnas: bloque.columnas.map((c, j) =>
                                    j === i
                                        ? {
                                              ...c,
                                              peso: numero(
                                                  (
                                                      $event.target as HTMLInputElement
                                                  ).value,
                                                  1,
                                                  10,
                                              ),
                                          }
                                        : c,
                                ),
                            })
                        "
                    />
                </div>
            </div>
        </template>

        <section class="space-y-3 border-t pt-4" aria-label="Estilo">
            <p class="text-meta text-muted-foreground">Estilo</p>
            <div class="flex flex-wrap items-center gap-1.5">
                <div
                    class="inline-flex rounded-md border p-0.5"
                    role="group"
                    aria-label="Alineación"
                >
                    <button
                        v-for="a in ALINEACIONES"
                        :key="a.valor"
                        type="button"
                        class="flex size-7 items-center justify-center rounded-sm transition-colors duration-(--dur-instant)"
                        :class="
                            (bloque.estilo?.alineacion ?? 'izquierda') ===
                            a.valor
                                ? 'bg-primary text-primary-foreground'
                                : 'hover:bg-muted'
                        "
                        :aria-pressed="
                            (bloque.estilo?.alineacion ?? 'izquierda') ===
                            a.valor
                        "
                        :aria-label="a.etiqueta"
                        @click="estilo({ alineacion: a.valor })"
                    >
                        <component
                            :is="a.icono"
                            class="size-4"
                            aria-hidden="true"
                        />
                    </button>
                </div>
                <template v-if="conEstiloTexto">
                    <button
                        type="button"
                        class="flex size-8 items-center justify-center rounded-md border transition-colors duration-(--dur-instant)"
                        :class="
                            bloque.estilo?.negrita
                                ? 'border-primary bg-primary/10 text-primary'
                                : 'hover:bg-muted'
                        "
                        :aria-pressed="bloque.estilo?.negrita === true"
                        aria-label="Negrita"
                        @click="estilo({ negrita: !bloque.estilo?.negrita })"
                    >
                        <Bold class="size-4" aria-hidden="true" />
                    </button>
                    <button
                        type="button"
                        class="flex size-8 items-center justify-center rounded-md border transition-colors duration-(--dur-instant)"
                        :class="
                            bloque.estilo?.invertido
                                ? 'border-primary bg-primary/10 text-primary'
                                : 'hover:bg-muted'
                        "
                        :aria-pressed="bloque.estilo?.invertido === true"
                        aria-label="Invertido (blanco sobre negro)"
                        @click="
                            estilo({ invertido: !bloque.estilo?.invertido })
                        "
                    >
                        <Contrast class="size-4" aria-hidden="true" />
                    </button>
                </template>
            </div>
            <div
                v-if="conEstiloTexto"
                class="grid grid-cols-4 gap-1"
                role="group"
                aria-label="Tamaño"
            >
                <button
                    v-for="t in TAMANOS"
                    :key="t.valor"
                    type="button"
                    class="h-8 rounded-md border text-xs transition-colors duration-(--dur-instant)"
                    :class="
                        (bloque.estilo?.tamano ?? 'normal') === t.valor
                            ? 'border-primary bg-primary/10 text-primary'
                            : 'hover:bg-muted'
                    "
                    :aria-pressed="
                        (bloque.estilo?.tamano ?? 'normal') === t.valor
                    "
                    @click="estilo({ tamano: t.valor })"
                >
                    {{ t.etiqueta }}
                </button>
            </div>
            <div class="grid grid-cols-2 gap-3">
                <div class="space-y-1">
                    <label for="m-sup" class="text-xs text-muted-foreground"
                        >Margen arriba (px)</label
                    >
                    <input
                        id="m-sup"
                        type="number"
                        min="0"
                        max="120"
                        :class="control"
                        :value="bloque.estilo?.margen_superior ?? 0"
                        @input="
                            estilo({
                                margen_superior: numero(
                                    ($event.target as HTMLInputElement).value,
                                    0,
                                    120,
                                ),
                            })
                        "
                    />
                </div>
                <div class="space-y-1">
                    <label for="m-inf" class="text-xs text-muted-foreground"
                        >Margen abajo (px)</label
                    >
                    <input
                        id="m-inf"
                        type="number"
                        min="0"
                        max="120"
                        :class="control"
                        :value="bloque.estilo?.margen_inferior ?? 0"
                        @input="
                            estilo({
                                margen_inferior: numero(
                                    ($event.target as HTMLInputElement).value,
                                    0,
                                    120,
                                ),
                            })
                        "
                    />
                </div>
            </div>
        </section>

        <section class="space-y-3 border-t pt-4" aria-label="Visibilidad">
            <div class="flex items-center justify-between gap-2">
                <p
                    class="flex items-center gap-1.5 text-meta text-muted-foreground"
                >
                    <component
                        :is="bloque.visible_si ? EyeOff : Eye"
                        class="size-3.5"
                        aria-hidden="true"
                    />
                    {{
                        bloque.visible_si
                            ? 'Se muestra solo si'
                            : 'Siempre visible'
                    }}
                </p>
                <button
                    type="button"
                    class="rounded-md px-2 py-1 text-xs text-primary hover:bg-primary/10"
                    @click="
                        condicion(
                            bloque.visible_si
                                ? undefined
                                : {
                                      op: 'existe',
                                      var: nombresVariables[0] ?? 'pago.monto',
                                  },
                        )
                    "
                >
                    {{
                        bloque.visible_si
                            ? 'Quitar condición'
                            : 'Agregar condición'
                    }}
                </button>
            </div>
            <EditorCondicion
                v-if="bloque.visible_si"
                :model-value="bloque.visible_si"
                :variables="nombresVariables"
                @update:model-value="condicion"
            />
        </section>
    </fieldset>
</template>
