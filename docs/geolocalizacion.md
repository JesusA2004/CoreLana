# Geolocalización

Reglas transversales: PostGIS en PostgreSQL, MapLibre GL en el frontend (`VITE_MAPA_ESTILO_URL`), **sin Google Maps**.
Cada dominio agrega aquí su sección.

## Organización / Geocercas

**Tipos y SRID**

- Puntos: `geography(Point, 4326)` (WGS84, lat/lng del GPS). Áreas: `geography(MultiPolygon, 4326)`.
- En `geography` las funciones trabajan en **metros** sobre el elipsoide: `ST_DWithin(a, b, metros)`,
  `ST_Distance(a, b)` → metros, `ST_Area` → m². No use `geometry` con grados para distancias.
- Orden de coordenadas: PostGIS y GeoJSON usan **(longitud, latitud)**: `ST_MakePoint(lng, lat)`. La API expone
  `latitud`/`longitud` con nombre explícito.
- Índices **GiST** en toda columna espacial (`sucursales.ubicacion`, `nodos_operativos.ubicacion|cobertura`,
  `geocercas.geometria`).
- Las coordenadas se escriben con parámetros enlazados (nunca concatenadas). `sucursales` y `nodos_operativos` tienen
  `latitud`/`longitud` como columnas **generadas** (solo lectura) a partir de `ubicacion`.

**Geocercas** (`geocercas`)

- `tipo = circulo`: se guardan `centro`, `radio_metros` y además el polígono `ST_Buffer(centro::geography, radio, 32)`
  en `geometria`, para que todas las consultas usen una sola columna. El buffer es un polígono de 128 lados: el área
  difiere de π·r² en menos de 0.2 %.
- `tipo = poligono`: GeoJSON `Polygon` o `MultiPolygon` en `[lng, lat]`; se valida con `ST_IsValid` (rechaza
  autointersecciones) y se guarda como `MultiPolygon`.
- En `geography` los lados del polígono son **geodésicas** (arcos de círculo máximo), no líneas de latitud constante:
  un lado "horizontal" largo se curva hacia el polo. Para límites precisos use vértices más densos.
- Vínculo polimórfico por alias estable `vinculo_tipo` ∈ {`sucursal`, `nodo_operativo`, `ruta`} + `vinculo_id`
  (el alias, no el nombre de clase). `ruta` lo usa el dominio Cobranza (`rutas`).

**Servicio** `App\Dominios\Organizacion\Servicios\ServicioGeocercas`

| Método | SQL | Uso |
|---|---|---|
| `puntoDentro($geocerca, $lat, $lng, $precisionMetros = 0)` | `ST_Covers` (precisión 0; el borde cuenta como dentro) o `ST_DWithin(geometria, punto, precision)` | El punto GPS está dentro si su círculo de incertidumbre toca la geocerca. La precisión se acota a 500 m para que una lectura mala no "entre" a todo. |
| `distanciaMetros($geocerca, $lat, $lng)` | `ST_Distance` | 0 si está dentro. |
| `cercanos($lat, $lng, $radio)` | `ST_DWithin` + orden por `ST_Distance` | Geocercas activas de la empresa en contexto (máx. 200 km). |
| `sucursalesCercanas($lat, $lng, $radio)` | igual, sobre `sucursales.ubicacion` | — |

Para alertas de rastreo (dominio Cobranza): use `puntoDentro()` con la precisión reportada por el GPS; registre el
punto, la precisión y la distancia (`distanciaMetros`) en la alerta.
