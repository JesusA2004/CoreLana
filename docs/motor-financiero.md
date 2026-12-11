# Motor financiero

Dominio `app/Dominios/MotorFinanciero`. Es **PHP puro**: sin base de datos, sin Eloquent, sin fachadas de Laravel.
Recibe DTOs `readonly` (`Datos/`) y devuelve DTOs. Mismas entradas → misma salida, bit a bit.
Los demás dominios (Productos, Originación, Créditos, Pagos, Reestructuras) guardan configuración y resultados;
el motor solo calcula.

Pruebas: `tests/Unit/MotorFinanciero` (más de 100 pruebas, ~300 000 aserciones). Los valores esperados se
calcularon a mano (aritmética en los comentarios de cada prueba) o con la implementación de referencia
independiente `tests/Unit/MotorFinanciero/referencia/referencia_independiente.py` (racionales exactos de Python,
no comparte código con el motor).

## 1. Precisión y redondeo

| Magnitud | Escala | Redondeo |
|---|---|---|
| Montos (moneda) | 2 (`NUMERIC(24,2)`) | según el punto de redondeo (por defecto HalfUp) |
| Tasas de entrada (fracción: 0.60 = 60 %) | ≤ 12 (`NUMERIC(20,12)`); más decimales → error | ninguno: no se redondean entradas |
| Tasa del periodo, factores, anualidad | 20 (`Decimal::ESCALA_INTERMEDIA`) | HalfEven |
| Devengos / acumulados | 12 (`NUMERIC(30,12)`) | HalfEven |
| TIR del CAT | 30 internamente; se informa a 12 | HalfEven |

No hay `float` en ningún punto. Las entradas monetarias con más de 2 decimales se **rechazan** (no se redondean
en silencio).

**Puntos de redondeo monetario** (`ConfiguracionRedondeo`, cada uno con `Redondeo(escala 0–2, modo)`):

1. `interes`: interés del periodo = saldo × tasa del periodo.
2. `cuota`: cuota nivelada (p. ej. `Redondeo(0, Up)` = al peso siguiente).
3. `capital`: capital constante por periodo (capital constante e interés global).
4. `iva`: IVA = importe ya redondeado × tasa IVA.
5. Cada `ConceptoConfigurado` tiene su propio `Redondeo`.

**Regla de la última cuota**: su capital es todo el saldo pendiente. Por ello Σ capital = principal + Σ interés
capitalizado, **exacto**, y el saldo final es 0. Si la configuración de redondeo liquidara el saldo antes de la
última cuota, el motor lanza `ExcepcionMotorFinanciero` (nunca acorta el plazo en silencio).

## 2. Calendario (`GeneradorCalendario`, `ConfiguracionCalendario`)

- Sin fecha de primer pago: vencimiento k = desembolso + k periodos. Con primer pago: primerPago + (k−1) periodos.
  Las fechas siempre se derivan del ancla, nunca de la fecha anterior (no hay deriva 31→28→28).
- Diaria +1, semanal +7, catorcenal +14 días. Mensual/bimestral/trimestral/semestral/anual: mismo día del mes,
  recortado al último día si el mes es más corto (31-ene → 28/29-feb → 31-mar).
- **Regla fin de mes** (`reglaFinDeMes`, por defecto activa): si el ancla es el último día de su mes, todos los
  vencimientos son fin de mes (30-abr → 31-may). Un desembolso el 28-ene NO se vuelve fin de mes.
- Quincenal: `DiaQuinceYFinDeMes` (días 15 y último, alternados; el primer pago debe ser uno de ellos; por defecto
  el primero estrictamente posterior al desembolso) o `CadaQuinceDias` (+15 naturales).
- Días inhábiles: `AjusteDiaInhabil::Ninguno | SiguienteHabil | AnteriorHabil` sobre un `Contratos\CalendarioHabil`
  inyectable (`CalendarioHabilEnMemoria` para pruebas o para que Productos lo construya con sus días inhábiles).
  Solo se ajusta cada vencimiento; la secuencia nominal no cambia (se conserva `fechaNominal`). El periodo siguiente
  inicia en la fecha ajustada (los días reales cambian). Si el ajuste produce vencimientos no crecientes → error.
- Periodos: (inicio exclusivo, vencimiento inclusivo]. El primero inicia en el desembolso.

## 3. Tasa del periodo (`CalculadoraTasa`) y convenciones

| Convención | Tasa del periodo |
|---|---|
| `Periodica` | anual / periodosPorAño × fracción (fracción = 1 salvo periodos irregulares) |
| `Treinta360` | anual × días 30E/360 / 360 (día 31 → 30 en ambas fechas; febrero no se ajusta) |
| `Real360` | anual × días reales / 360 |
| `Real365` | anual × días reales / 365 (también en bisiesto) |
| `RealReal` | anual × Σ (días del tramo en el año a / días del año a) — Actual/Actual ISDA |

Periodos por año: diaria 360, semanal 52, catorcenal 26, quincenal 24, mensual 12, bimestral 6, trimestral 4,
semestral 2, anual 1. Con convenciones por días el interés usa las fechas reales de cada periodo.

## 4. Métodos de amortización (`GeneradorTablaAmortizacion::generar(ParametrosTabla)`)

Cada cuota (`Datos\Cuota`): número, fechaInicio, fechaVencimiento, días, saldoInicial, capital, interés, IVA del
interés, conceptos (código, tipo, monto, IVA), total, saldoFinal, interés capitalizado, esGracia.
`total = capital + interés + IVA interés + Σ(concepto + IVA)`; `saldoFinal = saldoInicial − capital + capitalizado`.

- **Cuota nivelada (francés)** — anualidad generalizada con la tasa propia de cada periodo:
  `S · Π(1+r_j) = C · Σ_{k=1..m} Π_{j=k+1..m}(1+r_j)`. Con tasas iguales se reduce a `C = S·r / (1 − (1+r)^−n)`
  (verificado: 10,000 al 12 % anual, 12 meses → 888.49; última 888.47). Interés_k = redondeo(saldo × r_k);
  capital_k = C − interés_k; la última absorbe. Opción `cuotaIncluyeIva`: nivela capital + interés + IVA usando
  la tasa r·(1+IVA). Si el interés de un periodo excede la cuota (convención por días reales + tasa muy alta +
  plazo largo) el motor **falla cerrado** (`MENSAJE_AMORTIZACION_NEGATIVA`).
- **Capital constante (alemán)**: capital = redondeo(saldo / periodos amortizables); interés sobre saldo.
- **Interés global (flat)**: interés total = redondeo(principal × Σ r_k) (= principal × tasa × n / periodosPorAño
  en `Periodica`, o × días totales / base con días reales); se reparte en partes iguales (redondeo por cuota, la
  última absorbe). Capital en partes iguales. Solo admite gracia de capital.
- **Al vencimiento (bullet)**: interés de cada periodo sobre el saldo; capital completo en la última cuota.

### Gracia (`PeriodoGracia`)
Los primeros N periodos (cuentan dentro del plazo). `TipoGracia::Capital`: se paga solo interés.
`CapitalEInteres`: no se paga nada y el interés se **capitaliza** (se suma al saldo y genera interés) o se
**difiere** (se acumula sin interés y se cobra en la primera cuota posterior). La amortización (cuota nivelada o
capital constante) se calcula al terminar la gracia sobre el saldo vigente y los periodos restantes.

## 5. Conceptos configurables (`ConceptoConfigurado`)

Campos: código (único), `TipoConcepto` (Comision, Seguro, CargoInicial, CargoAdicional), base
(`MontoFijo`, `PorcentajeMonto` = % del monto solicitado, `PorcentajeSaldoInsoluto` = % del saldo inicial del
periodo), valor (monto o fracción **por evento**, no anual), periodicidad (`AlDesembolso` | `PorCuota`),
`causaIva`, tratamiento inicial (`DescontadoDelDesembolso` | `Financiado`) y redondeo propio.

- Al desembolso descontado: desembolso neto = monto − cargo − IVA.
- Al desembolso financiado: principal = monto + cargo + IVA (genera interés).
- IVA: tasa única de la tabla (`tasaIva`, 0 = exento) aplicada al interés si `ivaSobreInteres` y a cada concepto
  con `causaIva`. El tipo de IVA de cada concepto lo da `TipoConcepto::tipoIva()`.

## 6. Tasas condicionales (`ResolutorTasa::resolver(list<ReglaTasa>, ContextoTasa): ReglaTasa`)

Condiciones opcionales (null = no restringe): monto mín/máx, plazo mín/máx (número de cuotas), frecuencias,
ciclo mín/máx, segmentos, sucursales, vigencia desde/hasta. **Todos los rangos son inclusivos en ambos extremos.**
Si la regla restringe un dato que el contexto no trae (null) la regla no aplica. Gana la menor `prioridad`;
empate → menor id (enteros antes que texto; texto por `strcmp`). Sin coincidencias → `ReglaTasaNoEncontrada` con
el contexto en el mensaje. La regla puede traer tasa moratoria. `candidatas()` devuelve todas ordenadas.

## 7. Interés moratorio (`CalculadoraMoratorio::calcular(adeudos, ParametrosMoratorio, desde, hasta)`)

Tasa: moratoria anual explícita o factor × ordinaria. Por cuota: inicio = max(desde, vencimiento),
días = hasta − inicio (la mora corre desde el día siguiente al vencimiento; el día del vencimiento no genera).
Base `CapitalVencido` o `CuotaVencida` (capital + interés + cargos vencidos, sin IVA ni moratorios).
Interés simple (sin capitalización) salvo `capitalizable` (capitalización diaria). `Periodica` se trata como
Real360. IVA opcional. La base es constante en el rango: el llamador parte el rango en cada pago parcial.

## 8. Prelación de pagos (`AplicadorPagos::aplicar(adeudos, monto, ConfiguracionPrelacion)`)

Entrada: instantánea de adeudos por cuota y concepto (`AdeudoCuota::desdeCuota()` ayuda a construirla).
Cuotas ordenadas por vencimiento y número. Estrategias:
- `PorCuota`: cuota más antigua primero; dentro de ella, conceptos en el orden configurado.
- `PorConcepto`: concepto primero (orden configurado); dentro, cuota más antigua primero.

Nunca aplica más de lo adeudado; `totalAplicado + excedente = pago` exacto. Un concepto adeudado que no esté en el
orden → error. Orden por defecto: `TipoConcepto::prelacionPorDefecto()` (IVA moratorio, moratorio, IVA comisión,
comisión, IVA cargo, cargos, IVA seguro, seguro, IVA interés, interés, capital).

## 9. Pagos anticipados y liquidación

`CalculadoraPrepago::recalcular(SolicitudPrepago): ResultadoPrepago`. El abono se aplica en una fecha del periodo
de la cuota siguiente a la última pagada (inicio ≤ fecha < vencimiento). El interés de ese periodo se parte:
saldo anterior × tasa(inicio→abono) [informado como `interesAlAbono`] + saldo nuevo × tasa(abono→vencimiento);
ambos se cobran en la primera cuota nueva. `ReduccionCuota`: mismas fechas, nueva cuota/capital.
`ReduccionPlazo`: se conserva la cuota nivelada (o capital por periodo) y se eliminan las cuotas finales.
No soportado (falla cerrado): interés global, abonos dentro de la gracia, reducción de plazo en bullet.

`CotizadorLiquidacion::cotizar(SolicitudLiquidacion): CotizacionLiquidacion`: capital vigente + interés devengado
a la fecha (o el interés completo del periodo si el producto lo indica) + IVA + adeudos vencidos + moratorios
+ penalizaciones configurables (fijo o % del saldo / monto) con IVA.

## 10. Devengo (`CalculadoraDevengo`)

`devengarLineal(interésProgramado, inicio, vencimiento, corte)`: reparte el interés de la cuota en línea recta por
días; al vencimiento el acumulado es exactamente el de la tabla (concilia con la contabilidad).
`devengarSobreSaldo(saldo, tasa, convención, frecuencia, inicio, vencimiento, corte)`: saldo × tasa del tramo.
Ambos a escala 12; el diario es la diferencia de acumulados, por lo que Σ diarios = acumulado sin deriva.

## 11. Simulador y CAT (`SimuladorCredito::simular(SolicitudSimulacion): ResultadoSimulacion`)

Resuelve tasa (fija o por reglas), genera la tabla y totales (capital, interés, IVA, conceptos, cargos
iniciales, total de pagos) y, si se pide, el CAT.

**CAT — estado: implementado, PENDIENTE de validación contra la calculadora oficial de Banxico.**
Método: TIR periódica `i` tal que `A = Σ B_k / (1+i)^k`, con A = monto solicitado − cargos descontados (sin IVA)
y B_k = total de la cuota k sin IVA; `CAT = (1+i)^p − 1` (p = periodos por año), presentado con un decimal.
Se resuelve por bisección en BigDecimal (escala 30, tolerancia 1e−24); f(i) es monótona decreciente para pagos
no negativos, así que la raíz es única. Validación: casos exactos a mano (1000 → 1100 a un año = 10.0 %;
1000 → 1210 al segundo semestre = 21.0 %) y TIR independiente en racionales para tablas reales
(10,000 / 12 % / 12 meses → 12.7 %; con apertura 2 % descontada → 17.1 %).

## 12. Decisiones que requieren validación de un especialista financiero/regulatorio

1. Cuota nivelada con convención por días reales: anualidad generalizada con la tasa de cada periodo (alternativa:
   cuota con tasa nominal y ajuste mayor en la última). Y el rechazo cuando un periodo genera más interés que la cuota.
2. Redondeo comercial (HalfUp) a centavos por defecto en interés, IVA, cuota y capital; IVA calculado sobre el
   interés ya redondeado (no sobre el exacto).
3. Interés global: interés total sobre el principal por todo el plazo y reparto en partes iguales (no por días);
   capital igual por cuota; sin soporte de prepago (requiere política de descuento de intereses no devengados).
4. Gracia: los periodos de gracia cuentan dentro del plazo; la capitalización de intereses (anatocismo) debe estar
   pactada expresamente en el contrato; el diferido no genera interés.
5. Comisiones/cargos financiados: se financia también su IVA.
6. Porcentajes de conceptos periódicos son por cuota (no anuales); `PorcentajeMonto` usa el monto solicitado.
7. Moratorio: corre desde el día siguiente al vencimiento; base sin IVA; Periodica → Real360; sin capitalización
   por defecto; IVA sobre moratorio según bandera. Verificar topes legales de tasa moratoria.
8. Prepago: reparto del interés del periodo en curso por días (incluida la convención Periodica, por fracción de días);
   cobro del interés devengado en la primera cuota nueva; las cuotas eliminadas en reducción de plazo dejan de
   causar cargos periódicos.
9. Liquidación: interés devengado vs. interés completo del periodo; penalizaciones por prepago (verificar si están
   permitidas para el tipo de crédito y cliente).
10. Prelación por defecto (moratorios y comisiones antes que interés y capital) y estrategia por cuota vs. por concepto.
11. CAT: exclusión de IVA, tratamiento del IVA de cargos financiados (se incluye dentro del capital pagado),
    inclusión de seguros obligatorios, uso de periodos regulares en vez de días/365, redondeo a un decimal.
12. Calendario: regla fin de mes, primera quincena por defecto (puede ser un periodo muy corto: el producto debe
    exigir días mínimos al primer pago), ajuste por días inhábiles que modifica los días de interés.
13. Convención 30/360: se usa la variante europea 30E/360.

## 13. Limitaciones conocidas

- Tasa de IVA única por tabla (no por concepto); seguros normalmente exentos se modelan con `causaIva = false`.
- El moratorio supone base constante en el rango; el llamador parte por pagos parciales.
- La liquidación supone que la cuota en curso no tiene pagos parciales de interés (se puede pasar
  `saldoCapitalVigente` si hubo abonos a capital).
- Frecuencia diaria con ajuste a día hábil puede colisionar fechas (se rechaza); no hay frecuencia "días hábiles".
- Los tipos `BigDecimal|string|int` de los DTOs no impiden que PHP en modo no estricto convierta un `float` a cadena;
  los llamadores deben usar `declare(strict_types=1)` o `Decimal::desdeEntrada()` en sus fronteras (API/JSON).
