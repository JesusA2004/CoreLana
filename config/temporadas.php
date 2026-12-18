<?php

/*
|--------------------------------------------------------------------------
| Ambientación por temporada (docs/temporadas.md)
|--------------------------------------------------------------------------
|
| Fechas recurrentes (cada año) en que la interfaz muestra la decoración de
| temporada. Cada entrada es la clave de App\Nucleo\Temporadas\Temporada.
|
| - `desde` / `hasta`: «MM-DD», ambos inclusive. Si `desde` es posterior a
|   `hasta` el rango cruza el año (p. ej. 12-30 → 01-02).
| - `regla`: fecha móvil en lugar de `desde`/`hasta`. Hoy solo existe
|   `tercer_domingo_junio` (Día del Padre) con `dias_antes`/`dias_despues`.
| - `prioridad`: si dos rangos se traslapan gana la MAYOR.
|
| Cada empresa puede apagar la decoración, excluir temporadas o fijar una
| (configuraciones `temporadas.*`, API /api/v1/organizacion/temporadas).
| Las fechas se evalúan en la zona horaria de la empresa.
|
*/

return [

    // Interruptor global de plataforma: apagado, ninguna empresa ve decoración.
    'habilitadas' => (bool) env('TEMPORADAS_ENABLED', true),

    // Fuerza una temporada en toda la plataforma (pruebas visuales). Vacío = por fecha.
    'forzada' => env('TEMPORADA_FORZADA'),

    // Zona horaria cuando no hay empresa (pantalla de acceso).
    'zona_horaria' => 'America/Mexico_City',

    // `?temporada=<clave>` para verla en la sesión propia: siempre en local,
    // en otros ambientes solo con el permiso organizacion.temporada.configurar.
    'vista_previa_libre_en' => ['local', 'testing'],

    'temporadas' => [
        'ano_nuevo' => ['desde' => '01-01', 'hasta' => '01-03', 'prioridad' => 50],
        'dia_de_reyes' => ['desde' => '01-04', 'hasta' => '01-07', 'prioridad' => 50],
        'amor_y_amistad' => ['desde' => '02-10', 'hasta' => '02-14', 'prioridad' => 50],
        'dia_de_la_mujer' => ['desde' => '03-06', 'hasta' => '03-08', 'prioridad' => 50],
        'primavera' => ['desde' => '03-20', 'hasta' => '04-02', 'prioridad' => 40],
        'dia_del_nino' => ['desde' => '04-28', 'hasta' => '04-30', 'prioridad' => 60],
        'dia_del_trabajo' => ['desde' => '04-29', 'hasta' => '05-01', 'prioridad' => 50],
        'dia_de_las_madres' => ['desde' => '05-08', 'hasta' => '05-10', 'prioridad' => 50],
        'dia_del_padre' => ['regla' => 'tercer_domingo_junio', 'dias_antes' => 2, 'dias_despues' => 0, 'prioridad' => 60],
        'verano' => ['desde' => '06-21', 'hasta' => '07-15', 'prioridad' => 40],
        'fiestas_patrias' => ['desde' => '09-01', 'hasta' => '09-16', 'prioridad' => 50],
        'dia_de_muertos' => ['desde' => '10-28', 'hasta' => '11-02', 'prioridad' => 50],
        'dia_del_hombre' => ['desde' => '11-17', 'hasta' => '11-19', 'prioridad' => 50],
        'navidad' => ['desde' => '12-12', 'hasta' => '12-25', 'prioridad' => 50],
        'fin_de_ano' => ['desde' => '12-26', 'hasta' => '12-31', 'prioridad' => 50],
    ],

];
