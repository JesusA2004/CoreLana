/** Error del motor de tickets con código estable (lo muestran el estudio y la app). */
export class ErrorTicket extends Error {
    readonly codigo: string;

    constructor(codigo: string, mensaje: string) {
        super(mensaje);
        this.name = 'ErrorTicket';
        this.codigo = codigo;
    }
}
