<?php

namespace App\Providers;

use App\Dominios\Caja\Reportes\FuenteCorteMovimientosCaja;
use App\Dominios\Caja\Revisiones\FuenteCasosDiferenciaCaja;
use App\Dominios\Caja\Revisiones\FuenteCasosEfectivoContinuidad;
use App\Dominios\Caja\Revisiones\FuenteCasosSesionPorBaja;
use App\Dominios\Caja\Servicios\FuenteDepositosCajaConciliables;
use App\Dominios\Cobranza\Manejadores\ManejadorGestionOffline;
use App\Dominios\Cobranza\Manejadores\ManejadorPromesaOffline;
use App\Dominios\Cobranza\Proveedores\ProveedorCobranzaHoy;
use App\Dominios\Cobranza\Reportes\EfectividadCobranzaReporte;
use App\Dominios\Creditos\Consultas\CarteraDispositivoCreditos;
use App\Dominios\Creditos\Reportes\FuenteCorteMovimientosCredito;
use App\Dominios\Creditos\Reportes\ProveedorSnapshotCarteraCreditos;
use App\Dominios\Desembolsos\Manejadores\ManejadorDesembolsoOffline;
use App\Dominios\Desembolsos\Reportes\FuenteCorteDesembolsos;
use App\Dominios\Desembolsos\Revisiones\FuenteCasosDispersionFallida;
use App\Dominios\Desembolsos\Revisiones\FuenteCasosEntregaCampo;
use App\Dominios\Desembolsos\Servicios\FuenteDesembolsosConciliables;
use App\Dominios\Gastos\Reportes\FuenteCorteGastos;
use App\Dominios\Gastos\Revisiones\FuenteCasosGastoPorAutorizar;
use App\Dominios\Gastos\Servicios\FuenteGastosConciliables;
use App\Dominios\Impresion\Servicios\ProveedorPlantillasTicket;
use App\Dominios\Pagos\Manejadores\ManejadorPagoOffline;
use App\Dominios\Pagos\Reportes\FuenteCorteAplicacionesPago;
use App\Dominios\Pagos\Reportes\FuenteCortePagos;
use App\Dominios\Pagos\Reportes\FuenteCorteReversosPago;
use App\Dominios\Pagos\Reportes\FuenteIngresosCobranzaLendusPagos;
use App\Dominios\Pagos\Revisiones\FuenteCasosPagoEnRevision;
use App\Dominios\Pagos\Servicios\FuentePagosConciliables;
use App\Dominios\Reportes\Contratos\DefinicionReporte;
use App\Dominios\Reportes\Contratos\FuenteIngresosCobranzaLendus;
use App\Dominios\Reportes\Contratos\FuenteMovimientosCorte;
use App\Dominios\Reportes\Contratos\ProveedorSnapshotCorte;
use App\Dominios\Revisiones\Contratos\FuenteCasosRevision;
use App\Dominios\Rutas\Difusion\CanalRastreoSucursal;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Dominios\Sincronizacion\Contratos\FuenteCarteraDispositivo;
use App\Dominios\Sincronizacion\Contratos\ManejadorOperacionOffline;
use App\Dominios\Sincronizacion\Contratos\ProveedorPaqueteSincronizacion;
use App\Dominios\Sincronizacion\Revisiones\FuenteCasosOperacionOffline;
use App\Dominios\Tesoreria\Contratos\FuenteOperacionesConciliables;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Contexto de empresa reiniciado por solicitud/job (seguro con Octane y workers).
        $this->app->scoped(ContextoEmpresa::class);

        // Autorización de negocio (dominio Seguridad).
        $this->app->scoped(Autorizador::class, AutorizadorCoreLana::class);

        // Integraciones entre dominios (contratos con etiqueta). Tesorería ya incluye sus propias
        // fuentes; aquí se registran las de OTROS dominios (Pagos, Caja, Desembolsos… al integrarse).
        $this->app->tag([FuenteGastosConciliables::class, FuentePagosConciliables::class], FuenteOperacionesConciliables::ETIQUETA);
        $this->app->tag([FuenteDesembolsosConciliables::class], FuenteOperacionesConciliables::ETIQUETA);
        $this->app->tag([FuenteDepositosCajaConciliables::class], FuenteOperacionesConciliables::ETIQUETA);

        // Paquete offline: secciones aportadas por otros dominios (Sincronización trae las suyas).
        $this->app->tag([ProveedorPlantillasTicket::class], ProveedorPaqueteSincronizacion::ETIQUETA);

        // Cobranza: manejadores offline (gestion, promesa_pago), sección cobranza_hoy y reporte de efectividad.
        $this->app->tag([ManejadorGestionOffline::class, ManejadorPromesaOffline::class], ManejadorOperacionOffline::ETIQUETA);
        $this->app->tag([ProveedorCobranzaHoy::class], ProveedorPaqueteSincronizacion::ETIQUETA);
        $this->app->tag([EfectividadCobranzaReporte::class], DefinicionReporte::ETIQUETA);

        // Pagos y Desembolsos: manejadores offline de los cobros (pago) y entregas en efectivo (desembolso_efectivo).
        $this->app->tag([ManejadorPagoOffline::class, ManejadorDesembolsoOffline::class], ManejadorOperacionOffline::ETIQUETA);

        // Cortes (ADR 0005): fuentes de movimientos y snapshot de cartera de los dominios dueños de las tablas.
        $this->app->tag([FuenteCorteMovimientosCredito::class], FuenteMovimientosCorte::ETIQUETA);
        $this->app->tag([FuenteCorteMovimientosCaja::class], FuenteMovimientosCorte::ETIQUETA);
        $this->app->tag([FuenteCorteGastos::class], FuenteMovimientosCorte::ETIQUETA);
        $this->app->tag([FuenteCorteDesembolsos::class], FuenteMovimientosCorte::ETIQUETA);
        $this->app->tag([FuenteCortePagos::class, FuenteCorteAplicacionesPago::class, FuenteCorteReversosPago::class], FuenteMovimientosCorte::ETIQUETA);

        // Exportación compatible Lendus: Ingresos Cobranza (Pagos). Colocación la enlaza ProveedorDesembolsos.
        $this->app->bind(FuenteIngresosCobranzaLendus::class, FuenteIngresosCobranzaLendusPagos::class);
        $this->app->tag([ProveedorSnapshotCarteraCreditos::class], ProveedorSnapshotCorte::ETIQUETA);

        // Paquete offline: cartera y cobros del día del gestor (Créditos).
        $this->app->bind(FuenteCarteraDispositivo::class, CarteraDispositivoCreditos::class);

        // Revisiones (bandeja de mesa de control): fuentes de casos aportadas por cada dominio dueño (docs/revisiones.md).
        $this->app->tag([FuenteCasosPagoEnRevision::class, FuenteCasosOperacionOffline::class, FuenteCasosEntregaCampo::class, FuenteCasosDispersionFallida::class, FuenteCasosDiferenciaCaja::class, FuenteCasosEfectivoContinuidad::class, FuenteCasosGastoPorAutorizar::class], FuenteCasosRevision::ETIQUETA);
        $this->app->tag([FuenteCasosSesionPorBaja::class], FuenteCasosRevision::ETIQUETA);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();

        // Fuera de producción: detectar N+1, atributos inexistentes y asignación masiva silenciosa.
        Model::shouldBeStrict(! app()->isProduction());

        // Superadministrador de plataforma (bandera, no rol): pasa los Gate de Laravel.
        // La autorización de negocio usa Autorizador, que además audita cada uso.
        Gate::before(fn ($usuario) => $usuario instanceof User && $usuario->esSuperadministrador() ? true : null);

        // Canal privado del mapa en vivo (Rutas): empresas.{empresa}.sucursales.{sucursal}.rastreo.
        Broadcast::channel('empresas.{empresa}.sucursales.{sucursal}.rastreo', CanalRastreoSucursal::class);

        // Proxies de confianza (balanceador) para IP real y esquema HTTPS correctos.
        /** @var list<string> $proxies */
        $proxies = config('corelana.proxies_confianza', []);
        if ($proxies !== []) {
            TrustProxies::at($proxies);
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
