<?php

use App\Dominios\Gastos\Enums\EstadoGasto;
use App\Dominios\Gastos\Enums\TipoComprobanteGasto;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Modelos\ComprobanteGasto;
use App\Dominios\Gastos\Servicios\ServicioCatalogosGasto;
use App\Dominios\Gastos\Servicios\ServicioComprobantesGasto;
use App\Dominios\Gastos\Servicios\ServicioGastos;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Caja\Soporte\EscenarioCaja as C;
use Tests\Feature\Gastos\Soporte\EscenarioGastos as E;

/*
| Comprobantes: CFDI 4.0 cotejado contra el gasto (total, receptor, emisor, folio fiscal único),
| archivos con sha256 bajo empresas/{uuid}/gastos/..., registros inmutables.
*/

function cfdiGasto(string $total = '1160.00', string $subtotal = '1000.00', string $iva = '160.00', string $uuid = 'a1b2c3d4-0000-4000-8000-00000000abcd', string $emisor = 'AAA010101AAA', string $receptor = 'FEJ200101AB1'): string
{
    return <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<cfdi:Comprobante xmlns:cfdi="http://www.sat.gob.mx/cfd/4" xmlns:tfd="http://www.sat.gob.mx/TimbreFiscalDigital" Version="4.0" Fecha="2026-12-09T10:15:00" SubTotal="{$subtotal}" Total="{$total}" Moneda="MXN" TipoDeComprobante="I" Exportacion="01" LugarExpedicion="64000">
  <cfdi:Emisor Rfc="{$emisor}" Nombre="GASOLINERA DEL NORTE" RegimenFiscal="601"/>
  <cfdi:Receptor Rfc="{$receptor}" Nombre="FINANCIERA EJEMPLO" UsoCFDI="G03" DomicilioFiscalReceptor="64000" RegimenFiscalReceptor="601"/>
  <cfdi:Conceptos>
    <cfdi:Concepto ClaveProdServ="15101514" Cantidad="1" ClaveUnidad="LTR" Descripcion="Magna" ValorUnitario="{$subtotal}" Importe="{$subtotal}" ObjetoImp="02">
      <cfdi:Impuestos><cfdi:Traslados><cfdi:Traslado Base="{$subtotal}" Impuesto="002" TipoFactor="Tasa" TasaOCuota="0.160000" Importe="{$iva}"/></cfdi:Traslados></cfdi:Impuestos>
    </cfdi:Concepto>
  </cfdi:Conceptos>
  <cfdi:Impuestos TotalImpuestosTrasladados="{$iva}">
    <cfdi:Traslados><cfdi:Traslado Base="{$subtotal}" Impuesto="002" TipoFactor="Tasa" TasaOCuota="0.160000" Importe="{$iva}"/></cfdi:Traslados>
  </cfdi:Impuestos>
  <cfdi:Complemento>
    <tfd:TimbreFiscalDigital Version="1.1" UUID="{$uuid}" FechaTimbrado="2026-12-09T10:16:00" RfcProvCertif="SAT970701NN3" SelloCFD="x" NoCertificadoSAT="00001000000500000000" SelloSAT="y"/>
  </cfdi:Complemento>
</cfdi:Comprobante>
XML;
}

beforeEach(function () {
    Storage::fake('local');
    config(['documentos.disco' => 'local']);
    $this->empresa = E::empresa(['rfc' => 'FEJ200101AB1']);
    $this->autorizador = C::autorizador();
    $this->sucursal = E::sucursal();
    $this->solicitante = User::factory()->create();
    $this->servicio = app(ServicioComprobantesGasto::class);
    $this->proveedor = app(ServicioCatalogosGasto::class)->crearProveedor(['nombre' => 'Gasolinera del Norte', 'rfc' => 'AAA010101AAA'], $this->solicitante);
    $this->gasto = E::gasto($this->solicitante, $this->sucursal, '1000.00', '160.00', extra: ['proveedor' => $this->proveedor->id]);
});

it('lee el CFDI 4.0, guarda el archivo con sha256 en la ruta de la empresa y registra el folio fiscal', function () {
    $xml = cfdiGasto();
    $c = $this->servicio->subir($this->gasto, $xml, TipoComprobanteGasto::CfdiXml, 'factura.xml', 'text/xml', $this->solicitante);

    expect($c->uuid_fiscal)->toBe('a1b2c3d4-0000-4000-8000-00000000abcd')
        ->and((string) $c->total_cfdi)->toBe('1160.00')
        ->and((string) $c->iva_cfdi)->toBe('160.00')
        ->and($c->hash_sha256)->toBe(hash('sha256', $xml))
        ->and($c->ruta)->toBe("empresas/{$this->empresa->uuid}/gastos/{$this->gasto->uuid}/comprobantes/".hash('sha256', $xml).'.xml');
    Storage::disk('local')->assertExists($c->ruta);

    expect(E::errorBd(fn () => DB::update("UPDATE comprobantes_gasto SET ruta = 'x' WHERE id = ?", [$c->id])))->toContain('inmutable');
});

it('rechaza un CFDI cuyo total no coincide con el gasto', function () {
    expect(fn () => $this->servicio->subir($this->gasto, cfdiGasto('1200.00', '1034.48', '165.52'), TipoComprobanteGasto::CfdiXml, 'f.xml', 'text/xml', $this->solicitante))
        ->toThrow(ErrorGasto::class, 'total');

    expect(ComprobanteGasto::query()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});

it('rechaza CFDI emitido a otro RFC, de otro proveedor, sin timbre, con DOCTYPE o con folio fiscal ya usado', function () {
    $subir = fn (string $xml, $gasto = null) => $this->servicio->subir($gasto ?? $this->gasto, $xml, TipoComprobanteGasto::CfdiXml, 'f.xml', 'text/xml', $this->solicitante);

    expect(fn () => $subir(cfdiGasto(receptor: 'XEXX010101000')))->toThrow(ErrorGasto::class, 'receptor');
    expect(fn () => $subir(cfdiGasto(emisor: 'BBB010101BBB')))->toThrow(ErrorGasto::class);
    expect(fn () => $subir(str_replace('<tfd:TimbreFiscalDigital', '<tfd:Otro', cfdiGasto())))->toThrow(ErrorGasto::class, 'timbrado');
    expect(fn () => $subir('<?xml version="1.0"?><!DOCTYPE x [<!ENTITY e SYSTEM "file:///etc/passwd">]><x>&e;</x>'))->toThrow(ErrorGasto::class, 'DOCTYPE');

    $subir(cfdiGasto());
    $otro = E::gasto($this->solicitante, $this->sucursal, '1000.00', '160.00', extra: ['proveedor' => $this->proveedor->id]);
    try {
        $subir(cfdiGasto().' ', $otro);
        $this->fail('Debió rechazar el folio fiscal repetido');
    } catch (ErrorGasto $e) {
        expect($e->estado)->toBe(409);
    }
});

it('acepta PDF/imagen sin cotejo, rechaza extensiones no permitidas y duplicados por hash', function () {
    $c = $this->servicio->subir($this->gasto, '%PDF-1.7 ticket', TipoComprobanteGasto::Ticket, 'ticket.pdf', 'application/pdf', $this->solicitante);
    expect($c->uuid_fiscal)->toBeNull();

    expect(fn () => $this->servicio->subir($this->gasto, 'MZ...', TipoComprobanteGasto::Ticket, 'virus.exe', null, $this->solicitante))->toThrow(ErrorGasto::class, 'Extensión');
    expect(fn () => $this->servicio->subir($this->gasto, '%PDF-1.7 ticket', TipoComprobanteGasto::Ticket, 'otra.pdf', 'application/pdf', $this->solicitante))->toThrow(ErrorGasto::class, 'ya está adjunto');
});

it('no admite comprobantes en gastos cancelados', function () {
    app(ServicioGastos::class)->cancelar($this->gasto, $this->solicitante, 'Error de captura');
    expect($this->gasto->fresh()->estado)->toBe(EstadoGasto::Cancelado);

    expect(fn () => $this->servicio->subir($this->gasto->fresh(), cfdiGasto(), TipoComprobanteGasto::CfdiXml, 'f.xml', 'text/xml', $this->solicitante))->toThrow(ErrorGasto::class);
});
