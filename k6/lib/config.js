// Configuración común: URL base, perfil de carga (ESCENARIO) y umbrales.
//
// Variables de entorno (k6 run -e NOMBRE=valor):
//   BASE_URL   URL del entorno de staging (por defecto http://localhost:8000)
//   ESCENARIO  smoke | load | stress | spike | soak   (por defecto smoke)
//   VUS        usuarios virtuales objetivo (perfiles por VU)          (por defecto 10)
//   TASA       iteraciones/segundo objetivo (perfiles por tasa)       (por defecto 5)
//   DURATION   duración de la meseta (por defecto depende del escenario)
//   MAX_VUS    tope de VUs para ejecutores de tasa (por defecto VUS*4)

const E = __ENV;

export const ESCENARIO = (E.ESCENARIO || 'smoke').toLowerCase();
export const BASE_URL = (E.BASE_URL || 'http://localhost:8000').replace(/\/+$/, '');

const ESCENARIOS_VALIDOS = ['smoke', 'load', 'stress', 'spike', 'soak'];
if (ESCENARIOS_VALIDOS.indexOf(ESCENARIO) === -1) {
    throw new Error(`ESCENARIO inválido "${ESCENARIO}". Use: ${ESCENARIOS_VALIDOS.join(', ')}`);
}

// Protección: nunca contra producción (ver docs/pruebas-carga.md). Solo se aceptan hosts
// cuyo nombre indique un entorno no productivo; cualquier otro exige PERMITIR_HOST=1
// (decisión consciente, p. ej. un VPS de pruebas con IP pública).
const HOST = (BASE_URL.match(/^https?:\/\/([^/:]+)/i) || [])[1] || '';
if (!/(localhost|127\.0\.0\.1|staging|stage|qa|test|carga|perf|\.local$|\.internal$)/i.test(HOST) && E.PERMITIR_HOST !== '1') {
    throw new Error(`BASE_URL ${BASE_URL} no parece un entorno de pruebas. Use staging o defina PERMITIR_HOST=1 si está seguro.`);
}

export const VUS = Math.max(1, parseInt(E.VUS || '10', 10));
export const TASA = Math.max(1, parseFloat(E.TASA || '5'));
const MAX_VUS = parseInt(E.MAX_VUS || String(VUS * 4), 10);

const DURACION_POR_DEFECTO = { smoke: '1m', load: '10m', stress: '5m', spike: '3m', soak: '2h' };
export const DURACION = E.DURATION || DURACION_POR_DEFECTO[ESCENARIO];

// Umbrales globales por escenario (ms y tasa de error).
export const UMBRALES_GLOBALES = {
    smoke: { p95: 500, p99: 1000, error: 0.01 },
    load: { p95: 500, p99: 1200, error: 0.01 },
    stress: { p95: 1500, p99: 3000, error: 0.05 },
    spike: { p95: 2000, p99: 4000, error: 0.05 },
    soak: { p95: 600, p99: 1500, error: 0.005 },
};

// Umbrales por tipo de operación (etiqueta `tipo`), en condiciones de load/smoke/soak.
// En stress/spike se multiplican por FACTOR_TIPO.
export const UMBRALES_TIPO = {
    lectura: { p95: 300, p99: 800 },
    escritura: { p95: 500, p99: 1200 },
    financiera: { p95: 800, p99: 2000 },
    ubicacion: { p95: 250, p99: 600 },
    sincronizacion: { p95: 1500, p99: 4000 },
    tablero: { p95: 800, p99: 2000 },
    exportacion: { p95: 1000, p99: 2500 }, // solo la SOLICITUD (202); la generación va en cola
    auth: { p95: 600, p99: 1500 }, // bcrypt/argon es caro a propósito
};
const FACTOR_TIPO = { smoke: 1, load: 1, stress: 2.5, spike: 3, soak: 1 };

function etapasVus() {
    const v = VUS;
    switch (ESCENARIO) {
        case 'smoke':
            return null;
        case 'load':
            return [
                { duration: '2m', target: v },
                { duration: DURACION, target: v },
                { duration: '1m', target: 0 },
            ];
        case 'stress':
            return [
                { duration: '2m', target: v },
                { duration: DURACION, target: v },
                { duration: '2m', target: v * 2 },
                { duration: DURACION, target: v * 2 },
                { duration: '2m', target: v * 4 },
                { duration: DURACION, target: v * 4 },
                { duration: '3m', target: 0 },
            ];
        case 'spike': {
            const base = Math.max(1, Math.round(v / 10));
            return [
                { duration: '1m', target: base },
                { duration: '30s', target: v * 5 },
                { duration: DURACION, target: v * 5 },
                { duration: '30s', target: base },
                { duration: '3m', target: base },
                { duration: '30s', target: 0 },
            ];
        }
        case 'soak':
            return [
                { duration: '5m', target: v },
                { duration: DURACION, target: v },
                { duration: '5m', target: 0 },
            ];
    }
    return null;
}

function etapasTasa(tasa) {
    const t = tasa;
    switch (ESCENARIO) {
        case 'smoke':
            return null;
        case 'load':
            return [
                { duration: '2m', target: t },
                { duration: DURACION, target: t },
                { duration: '1m', target: 0 },
            ];
        case 'stress':
            return [
                { duration: '2m', target: t },
                { duration: DURACION, target: t },
                { duration: '2m', target: t * 2 },
                { duration: DURACION, target: t * 2 },
                { duration: '2m', target: t * 4 },
                { duration: DURACION, target: t * 4 },
                { duration: '2m', target: 0 },
            ];
        case 'spike':
            return [
                { duration: '1m', target: Math.max(1, t / 10) },
                { duration: '30s', target: t * 5 },
                { duration: DURACION, target: t * 5 },
                { duration: '30s', target: Math.max(1, t / 10) },
                { duration: '2m', target: Math.max(1, t / 10) },
            ];
        case 'soak':
            return [
                { duration: '5m', target: t },
                { duration: DURACION, target: t },
                { duration: '2m', target: 0 },
            ];
    }
    return null;
}

/**
 * Construye la definición de un escenario k6.
 * @param {object} p
 * @param {'vus'|'tasa'} [p.modo]   'vus' = usuarios concurrentes; 'tasa' = llegadas por segundo
 * @param {number} [p.tasa]         iteraciones/seg objetivo (modo tasa); por defecto TASA
 * @param {string} [p.exec]         función exportada a ejecutar (por defecto 'default')
 */
export function escenario({ modo = 'vus', tasa = TASA, exec = 'default', vus = VUS } = {}) {
    const base = { exec, gracefulStop: '30s' };

    if (modo === 'tasa') {
        if (ESCENARIO === 'smoke') {
            return { ...base, executor: 'constant-arrival-rate', rate: 1, timeUnit: '1s', duration: DURACION, preAllocatedVUs: 2, maxVUs: 5 };
        }
        return {
            ...base,
            executor: 'ramping-arrival-rate',
            startRate: 0,
            timeUnit: '1s',
            preAllocatedVUs: Math.max(2, Math.ceil(tasa)),
            maxVUs: Math.max(MAX_VUS, Math.ceil(tasa * 4)),
            stages: etapasTasa(tasa),
        };
    }

    if (ESCENARIO === 'smoke') {
        return { ...base, executor: 'constant-vus', vus: 1, duration: DURACION };
    }
    const etapas = etapasVus();
    if (vus !== VUS) {
        for (const e of etapas) e.target = Math.round((e.target * vus) / VUS);
    }
    return { ...base, executor: 'ramping-vus', startVUs: 0, gracefulRampDown: '30s', stages: etapas };
}

/** Umbrales: globales + por tipo de operación + métricas personalizadas extra. */
export function umbrales(tipos = [], extra = {}) {
    const g = UMBRALES_GLOBALES[ESCENARIO];
    const f = FACTOR_TIPO[ESCENARIO];
    const u = {
        http_req_failed: [`rate<${g.error}`],
        http_req_duration: [`p(95)<${g.p95}`, `p(99)<${g.p99}`],
        checks: [`rate>${1 - g.error * 2}`],
    };
    for (const t of tipos) {
        const x = UMBRALES_TIPO[t];
        if (!x) throw new Error(`Tipo de umbral desconocido: ${t}`);
        u[`http_req_duration{tipo:${t}}`] = [`p(95)<${Math.round(x.p95 * f)}`, `p(99)<${Math.round(x.p99 * f)}`];
        u[`http_req_failed{tipo:${t}}`] = [`rate<${g.error}`];
    }
    return Object.assign(u, extra);
}

/** Opciones completas para un script de un solo flujo. */
export function opciones({ modo = 'vus', tasa = TASA, tipos = [], extra = {}, vus = VUS } = {}) {
    return {
        scenarios: { [`${ESCENARIO}`]: escenario({ modo, tasa, vus }) },
        thresholds: umbrales(tipos, extra),
        summaryTrendStats: ['avg', 'min', 'med', 'p(90)', 'p(95)', 'p(99)', 'max'],
        // Sin cookies de sesión: la API es stateless con token.
        noCookiesReset: false,
        discardResponseBodies: false,
        userAgent: 'corelana-k6/1.0',
        tags: { escenario: ESCENARIO },
    };
}

/** Pausa de "tiempo de pensamiento" (s); 0 en modo tasa. */
export function pensar(min = 1, max = 3) {
    return min + Math.random() * (max - min);
}
