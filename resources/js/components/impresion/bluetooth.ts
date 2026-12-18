/**
 * Impresión de prueba por Web Bluetooth (solo navegadores que lo soportan). Envía los bytes
 * ESC/POS del motor en fragmentos de 512 bytes, igual que la app del gestor.
 */
import { trocear } from './estudio';

type Caracteristica = {
    properties: { write: boolean; writeWithoutResponse: boolean };
    writeValueWithResponse?: (datos: BufferSource) => Promise<void>;
    writeValueWithoutResponse?: (datos: BufferSource) => Promise<void>;
    writeValue: (datos: BufferSource) => Promise<void>;
};
type Servicio = { getCharacteristics: () => Promise<Caracteristica[]> };
type Servidor = {
    connect: () => Promise<Servidor>;
    getPrimaryServices: () => Promise<Servicio[]>;
    disconnect: () => void;
};
type Dispositivo = { name?: string; gatt?: Servidor };
type BluetoothNavegador = {
    requestDevice: (o: {
        acceptAllDevices: boolean;
        optionalServices: string[];
    }) => Promise<Dispositivo>;
};

/** Servicios GATT comunes de impresoras térmicas BLE (genéricas 58/80 mm). */
const SERVICIOS = [
    '000018f0-0000-1000-8000-00805f9b34fb',
    'e7810a71-73ae-499d-8c15-faa9aef0c3f2',
    '0000ff00-0000-1000-8000-00805f9b34fb',
    '49535343-fe7d-4ae5-8fa9-9fafd205e455',
];

export function bluetoothDisponible(): boolean {
    return typeof navigator !== 'undefined' && 'bluetooth' in navigator;
}

export async function imprimirPorBluetooth(bytes: Uint8Array): Promise<string> {
    const bt = (navigator as unknown as { bluetooth: BluetoothNavegador })
        .bluetooth;
    const dispositivo = await bt.requestDevice({
        acceptAllDevices: true,
        optionalServices: SERVICIOS,
    });

    if (!dispositivo.gatt) {
        throw new Error(
            'Esta impresora no acepta conexión desde el navegador.',
        );
    }

    const servidor = await dispositivo.gatt.connect();

    try {
        let destino: Caracteristica | null = null;

        for (const s of await servidor.getPrimaryServices()) {
            destino =
                (await s.getCharacteristics()).find(
                    (c) =>
                        c.properties.write || c.properties.writeWithoutResponse,
                ) ?? null;

            if (destino) {
                break;
            }
        }

        if (!destino) {
            throw new Error(
                'No encontramos cómo enviar datos a esta impresora. Prueba con otra.',
            );
        }

        for (const parte of trocear(bytes, 512)) {
            const copia = new Uint8Array(parte);

            if (
                destino.properties.writeWithoutResponse &&
                destino.writeValueWithoutResponse
            ) {
                await destino.writeValueWithoutResponse(copia);
            } else if (destino.writeValueWithResponse) {
                await destino.writeValueWithResponse(copia);
            } else {
                await destino.writeValue(copia);
            }
        }

        return dispositivo.name ?? 'la impresora';
    } finally {
        servidor.disconnect();
    }
}

export function descargarBytes(bytes: Uint8Array, nombre: string): void {
    const url = URL.createObjectURL(
        new Blob([new Uint8Array(bytes)], { type: 'application/octet-stream' }),
    );
    const a = document.createElement('a');
    a.href = url;
    a.download = nombre;
    a.click();
    setTimeout(() => URL.revokeObjectURL(url), 1000);
}

export function descargarCanvas(
    canvas: HTMLCanvasElement,
    nombre: string,
): void {
    canvas.toBlob((blob) => {
        if (!blob) {
            return;
        }

        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = nombre;
        a.click();
        setTimeout(() => URL.revokeObjectURL(url), 1000);
    }, 'image/png');
}
