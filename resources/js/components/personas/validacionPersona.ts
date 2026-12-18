import type { DatosPersona, Persona, TipoPersona } from '@/lib/api/personas';

/**
 * Validación de forma del alta/edición de persona ANTES de enviar (misma regla que
 * GuardarPersonaSolicitud), con mensajes que dicen exactamente qué falta o está mal.
 * El backend vuelve a validar y es la autoridad (dedupe por CURP/RFC incluido).
 */
export type FormularioPersona = {
    tipo: TipoPersona;
    nombres: string;
    primer_apellido: string;
    segundo_apellido: string;
    fecha_nacimiento: string;
    sexo: '' | 'H' | 'M' | 'X';
    curp: string;
    rfc: string;
    nacionalidad: string;
    estado_civil: string;
    ocupacion: string;
    actividad_economica: string;
    ingresos_mensuales: string;
    egresos_mensuales: string;
    razon_social: string;
    nombre_comercial: string;
    fecha_constitucion: string;
};

export const PATRON_CURP = /^[A-Za-z]{4}\d{6}[HMXhmx][A-Za-z]{5}[A-Za-z0-9]\d$/;
export const PATRON_RFC = /^[A-Za-zÑñ&]{3,4}\d{6}[A-Za-z0-9]{3}$/;

export function formularioVacio(
    tipo: TipoPersona = 'fisica',
): FormularioPersona {
    return {
        tipo,
        nombres: '',
        primer_apellido: '',
        segundo_apellido: '',
        fecha_nacimiento: '',
        sexo: '',
        curp: '',
        rfc: '',
        nacionalidad: 'MX',
        estado_civil: '',
        ocupacion: '',
        actividad_economica: '',
        ingresos_mensuales: '',
        egresos_mensuales: '',
        razon_social: '',
        nombre_comercial: '',
        fecha_constitucion: '',
    };
}

/** Precarga para editar. CURP y RFC llegan enmascarados: se dejan vacíos (vacío = sin cambio). */
export function formularioDesdePersona(p: Persona): FormularioPersona {
    const f = formularioVacio(p.tipo);

    if (p.fisica) {
        Object.assign(f, {
            nombres: p.fisica.nombres ?? '',
            primer_apellido: p.fisica.primer_apellido ?? '',
            segundo_apellido: p.fisica.segundo_apellido ?? '',
            fecha_nacimiento: p.fisica.fecha_nacimiento ?? '',
            sexo: p.fisica.sexo ?? '',
            nacionalidad: p.fisica.nacionalidad ?? '',
            estado_civil: p.fisica.estado_civil ?? '',
            ocupacion: p.fisica.ocupacion ?? '',
            actividad_economica: p.fisica.actividad_economica ?? '',
            ingresos_mensuales: p.fisica.ingresos_mensuales ?? '',
            egresos_mensuales: p.fisica.egresos_mensuales ?? '',
        });
    }

    if (p.moral) {
        Object.assign(f, {
            razon_social: p.moral.razon_social ?? '',
            nombre_comercial: p.moral.nombre_comercial ?? '',
            fecha_constitucion: p.moral.fecha_constitucion ?? '',
        });
    }

    return f;
}

export function validarPersona(
    f: FormularioPersona,
    hoy: string,
): Record<string, string> {
    const e: Record<string, string> = {};

    if (f.tipo === 'fisica') {
        if (!f.nombres.trim()) {
            e.nombres = 'Falta el nombre.';
        }

        if (!f.primer_apellido.trim()) {
            e.primer_apellido = 'Falta el primer apellido.';
        }

        if (f.fecha_nacimiento && f.fecha_nacimiento >= hoy) {
            e.fecha_nacimiento =
                'La fecha de nacimiento debe ser anterior a hoy.';
        }

        if (f.curp.trim() && !PATRON_CURP.test(f.curp.trim())) {
            e.curp =
                'La CURP debe tener 18 caracteres, por ejemplo GODE561231HDFRRN09.';
        }

        if (f.nacionalidad.trim() && f.nacionalidad.trim().length !== 2) {
            e.nacionalidad =
                'Usa la clave de país de 2 letras, por ejemplo MX.';
        }
    } else {
        if (!f.razon_social.trim()) {
            e.razon_social = 'Falta la razón social.';
        }

        if (f.fecha_constitucion && f.fecha_constitucion > hoy) {
            e.fecha_constitucion =
                'La fecha de constitución no puede ser futura.';
        }
    }

    if (f.rfc.trim() && !PATRON_RFC.test(f.rfc.trim())) {
        e.rfc =
            f.tipo === 'fisica'
                ? 'El RFC debe tener 13 caracteres, por ejemplo GODE561231GR8.'
                : 'El RFC debe tener 12 caracteres, por ejemplo ABC680524P76.';
    }

    return e;
}

/** Cuerpo para la API: solo campos con valor; CURP/RFC en mayúsculas; en edición sin `tipo`. */
export function cuerpoPersona(
    f: FormularioPersona,
    creando: boolean,
): DatosPersona {
    const texto = (v: string): string | undefined =>
        v.trim() === '' ? undefined : v.trim();
    const base: DatosPersona = creando ? { tipo: f.tipo } : {};
    const rfc = texto(f.rfc)?.toUpperCase();

    if (f.tipo === 'fisica') {
        return limpiar({
            ...base,
            nombres: f.nombres.trim(),
            primer_apellido: f.primer_apellido.trim(),
            segundo_apellido: texto(f.segundo_apellido) ?? null,
            fecha_nacimiento: texto(f.fecha_nacimiento) ?? null,
            sexo: f.sexo === '' ? null : f.sexo,
            curp: texto(f.curp)?.toUpperCase(),
            rfc,
            nacionalidad: texto(f.nacionalidad)?.toUpperCase() ?? null,
            estado_civil: texto(f.estado_civil) ?? null,
            ocupacion: texto(f.ocupacion) ?? null,
            actividad_economica: texto(f.actividad_economica) ?? null,
            ingresos_mensuales: texto(f.ingresos_mensuales) ?? null,
            egresos_mensuales: texto(f.egresos_mensuales) ?? null,
        });
    }

    return limpiar({
        ...base,
        razon_social: f.razon_social.trim(),
        nombre_comercial: texto(f.nombre_comercial) ?? null,
        rfc,
        fecha_constitucion: texto(f.fecha_constitucion) ?? null,
    });
}

function limpiar(d: DatosPersona): DatosPersona {
    return Object.fromEntries(
        Object.entries(d).filter(([, v]) => v !== undefined),
    ) as DatosPersona;
}
