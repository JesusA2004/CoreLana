<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { Building2, Loader2, UserRound } from '@lucide/vue';
import CampoMonto from '@/components/nucleo/CampoMonto.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import Campo from '@/components/seguridad/Campo.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { ErrorApi } from '@/lib/api';
import { personasApi } from '@/lib/api/personas';
import type { Persona, TipoPersona } from '@/lib/api/personas';
import { hoyIso } from '@/lib/formato';
import {
    cuerpoPersona,
    formularioDesdePersona,
    formularioVacio,
    validarPersona,
} from './validacionPersona';
import type { FormularioPersona } from './validacionPersona';

/**
 * Alta o edición manual de una persona en un panel lateral. La CURP/RFC llegan enmascaradas:
 * en edición se capturan solo si se quieren cambiar.
 */
const props = defineProps<{ abierto: boolean; persona?: Persona | null }>();
const emit = defineEmits<{
    'update:abierto': [v: boolean];
    guardada: [persona: Persona];
}>();

const creando = computed(() => !props.persona);
const f = ref<FormularioPersona>(formularioVacio());
const errores = ref<Record<string, string>>({});
const errorGeneral = ref<unknown>(null);
const guardando = ref(false);

watch(
    () => props.abierto,
    (v) => {
        if (v) {
            f.value = props.persona
                ? formularioDesdePersona(props.persona)
                : formularioVacio();
            errores.value = {};
            errorGeneral.value = null;
        }
    },
    { immediate: true },
);

function elegirTipo(t: TipoPersona): void {
    if (creando.value) {
        f.value.tipo = t;
        errores.value = {};
    }
}

async function guardar(): Promise<void> {
    if (guardando.value) {
        return;
    }

    errores.value = validarPersona(f.value, hoyIso());
    errorGeneral.value = null;

    if (Object.keys(errores.value).length > 0) {
        return;
    }

    guardando.value = true;

    try {
        const cuerpo = cuerpoPersona(f.value, creando.value);
        const r = creando.value
            ? await personasApi.crear(cuerpo)
            : await personasApi.editar(props.persona!.uuid, cuerpo);
        toast.success(
            creando.value ? 'Persona registrada' : 'Datos actualizados',
        );
        emit('guardada', r.data);
        emit('update:abierto', false);
    } catch (e) {
        if (e instanceof ErrorApi && Object.keys(e.campos).length > 0) {
            errores.value = e.campos;
        } else {
            errorGeneral.value = e;
        }
    } finally {
        guardando.value = false;
    }
}

const claseSelect =
    'h-9 w-full rounded-md border border-input bg-card px-2 text-sm';
</script>

<template>
    <PanelDetalle
        :abierto="abierto"
        :titulo="creando ? 'Nueva persona' : 'Editar datos'"
        :descripcion="persona?.nombre_completo"
        @update:abierto="(v) => emit('update:abierto', v)"
    >
        <form
            id="form-persona"
            class="space-y-5"
            novalidate
            @submit.prevent="guardar"
        >
            <div
                v-if="creando"
                class="grid grid-cols-2 gap-2"
                role="radiogroup"
                aria-label="Tipo de persona"
            >
                <button
                    v-for="t in [
                        {
                            valor: 'fisica',
                            etiqueta: 'Persona física',
                            icono: UserRound,
                        },
                        {
                            valor: 'moral',
                            etiqueta: 'Persona moral',
                            icono: Building2,
                        },
                    ] as const"
                    :key="t.valor"
                    type="button"
                    role="radio"
                    :aria-checked="f.tipo === t.valor"
                    :class="[
                        'flex items-center gap-2 rounded-lg border px-3 py-3 text-left text-sm transition-[border-color,background-color,transform] duration-(--dur-rapida) active:scale-[0.98]',
                        f.tipo === t.valor
                            ? 'border-primary bg-primary/5 font-medium text-foreground'
                            : 'text-muted-foreground hover:bg-muted/60',
                    ]"
                    @click="elegirTipo(t.valor)"
                >
                    <component
                        :is="t.icono"
                        class="size-4"
                        aria-hidden="true"
                    />
                    {{ t.etiqueta }}
                </button>
            </div>

            <Transition name="desvanecer" mode="out-in">
                <div
                    v-if="f.tipo === 'fisica'"
                    key="fisica"
                    class="grid gap-4 sm:grid-cols-2"
                >
                    <Campo
                        id="p-nombres"
                        etiqueta="Nombre(s)"
                        :error="errores.nombres"
                        class="sm:col-span-2"
                    >
                        <Input
                            id="p-nombres"
                            v-model="f.nombres"
                            autocomplete="off"
                            :aria-invalid="!!errores.nombres"
                        />
                    </Campo>
                    <Campo
                        id="p-ap1"
                        etiqueta="Primer apellido"
                        :error="errores.primer_apellido"
                    >
                        <Input
                            id="p-ap1"
                            v-model="f.primer_apellido"
                            autocomplete="off"
                            :aria-invalid="!!errores.primer_apellido"
                        />
                    </Campo>
                    <Campo
                        id="p-ap2"
                        etiqueta="Segundo apellido"
                        opcional
                        :error="errores.segundo_apellido"
                    >
                        <Input
                            id="p-ap2"
                            v-model="f.segundo_apellido"
                            autocomplete="off"
                        />
                    </Campo>
                    <Campo
                        id="p-nac"
                        etiqueta="Fecha de nacimiento"
                        opcional
                        :error="errores.fecha_nacimiento"
                    >
                        <Input
                            id="p-nac"
                            v-model="f.fecha_nacimiento"
                            type="date"
                            :max="hoyIso()"
                            :aria-invalid="!!errores.fecha_nacimiento"
                        />
                    </Campo>
                    <Campo
                        id="p-sexo"
                        etiqueta="Sexo"
                        opcional
                        :error="errores.sexo"
                    >
                        <select
                            id="p-sexo"
                            v-model="f.sexo"
                            :class="claseSelect"
                        >
                            <option value="">Sin especificar</option>
                            <option value="H">Hombre</option>
                            <option value="M">Mujer</option>
                            <option value="X">No binario</option>
                        </select>
                    </Campo>
                    <Campo
                        id="p-curp"
                        etiqueta="CURP"
                        opcional
                        :error="errores.curp"
                    >
                        <Input
                            id="p-curp"
                            v-model="f.curp"
                            class="clave uppercase"
                            maxlength="18"
                            autocomplete="off"
                            :placeholder="persona?.fisica?.curp ?? ''"
                            :aria-invalid="!!errores.curp"
                        />
                    </Campo>
                    <Campo
                        id="p-rfc"
                        etiqueta="RFC"
                        opcional
                        :error="errores.rfc"
                    >
                        <Input
                            id="p-rfc"
                            v-model="f.rfc"
                            class="clave uppercase"
                            maxlength="13"
                            autocomplete="off"
                            :placeholder="persona?.fisica?.rfc ?? ''"
                            :aria-invalid="!!errores.rfc"
                        />
                    </Campo>
                    <Campo
                        id="p-nacionalidad"
                        etiqueta="Nacionalidad"
                        opcional
                        :error="errores.nacionalidad"
                    >
                        <Input
                            id="p-nacionalidad"
                            v-model="f.nacionalidad"
                            class="uppercase"
                            maxlength="2"
                        />
                    </Campo>
                    <Campo
                        id="p-civil"
                        etiqueta="Estado civil"
                        opcional
                        :error="errores.estado_civil"
                    >
                        <select
                            id="p-civil"
                            v-model="f.estado_civil"
                            :class="claseSelect"
                        >
                            <option value="">Sin especificar</option>
                            <option value="soltero">Soltero(a)</option>
                            <option value="casado">Casado(a)</option>
                            <option value="union_libre">Unión libre</option>
                            <option value="divorciado">Divorciado(a)</option>
                            <option value="viudo">Viudo(a)</option>
                        </select>
                    </Campo>
                    <Campo
                        id="p-ocupacion"
                        etiqueta="Ocupación"
                        opcional
                        :error="errores.ocupacion"
                    >
                        <Input id="p-ocupacion" v-model="f.ocupacion" />
                    </Campo>
                    <Campo
                        id="p-actividad"
                        etiqueta="Actividad económica"
                        opcional
                        :error="errores.actividad_economica"
                    >
                        <Input
                            id="p-actividad"
                            v-model="f.actividad_economica"
                        />
                    </Campo>
                    <Campo
                        id="p-ingresos"
                        etiqueta="Ingresos mensuales"
                        opcional
                        :error="errores.ingresos_mensuales"
                    >
                        <CampoMonto
                            id="p-ingresos"
                            v-model="f.ingresos_mensuales"
                            :invalido="!!errores.ingresos_mensuales"
                        />
                    </Campo>
                    <Campo
                        id="p-egresos"
                        etiqueta="Egresos mensuales"
                        opcional
                        :error="errores.egresos_mensuales"
                    >
                        <CampoMonto
                            id="p-egresos"
                            v-model="f.egresos_mensuales"
                            :invalido="!!errores.egresos_mensuales"
                        />
                    </Campo>
                </div>
                <div v-else key="moral" class="grid gap-4 sm:grid-cols-2">
                    <Campo
                        id="p-razon"
                        etiqueta="Razón social"
                        :error="errores.razon_social"
                        class="sm:col-span-2"
                    >
                        <Input
                            id="p-razon"
                            v-model="f.razon_social"
                            :aria-invalid="!!errores.razon_social"
                        />
                    </Campo>
                    <Campo
                        id="p-comercial"
                        etiqueta="Nombre comercial"
                        opcional
                        :error="errores.nombre_comercial"
                        class="sm:col-span-2"
                    >
                        <Input id="p-comercial" v-model="f.nombre_comercial" />
                    </Campo>
                    <Campo
                        id="p-rfc-m"
                        etiqueta="RFC"
                        opcional
                        :error="errores.rfc"
                    >
                        <Input
                            id="p-rfc-m"
                            v-model="f.rfc"
                            class="clave uppercase"
                            maxlength="12"
                            :placeholder="persona?.moral?.rfc ?? ''"
                            :aria-invalid="!!errores.rfc"
                        />
                    </Campo>
                    <Campo
                        id="p-constitucion"
                        etiqueta="Fecha de constitución"
                        opcional
                        :error="errores.fecha_constitucion"
                    >
                        <Input
                            id="p-constitucion"
                            v-model="f.fecha_constitucion"
                            type="date"
                            :max="hoyIso()"
                        />
                    </Campo>
                </div>
            </Transition>

            <EstadoError v-if="errorGeneral" :error="errorGeneral" compacto />
        </form>

        <template #acciones>
            <Button
                variant="outline"
                :disabled="guardando"
                @click="emit('update:abierto', false)"
                >Cancelar</Button
            >
            <Button
                type="submit"
                form="form-persona"
                class="min-w-32"
                :disabled="guardando"
                :aria-busy="guardando"
            >
                <Loader2
                    v-if="guardando"
                    class="size-4 animate-spin"
                    aria-hidden="true"
                />
                {{
                    guardando
                        ? 'Guardando…'
                        : creando
                          ? 'Registrar persona'
                          : 'Guardar cambios'
                }}
            </Button>
        </template>
    </PanelDetalle>
</template>
