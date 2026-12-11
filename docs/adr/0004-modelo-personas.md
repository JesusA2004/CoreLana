# ADR 0004 — Modelo de personas (party), PII y deduplicación

- Estado: aceptado
- Dominio: Personas (migraciones `2026_01_04_*`)

## Contexto
Una misma persona física o moral puede ser a la vez cliente, colaborador, aval, referencia
o representante legal. Duplicarla por rol rompe la detección de conflictos de interés, la
verificación de bloqueos y la calidad de datos. Además se guarda PII (CURP, RFC,
identificaciones, contactos) que debe estar cifrada y aun así permitir dedupe y búsqueda.

## Decisión
1. **Party model.** `personas` (+ `personas_fisicas` / `personas_morales`) existe una sola vez
   por empresa. Los roles (`clientes`, `colaboradores`) y relaciones (`relaciones_personas`:
   aval, obligado_solidario, representante_legal, beneficiario, cónyuge, familiar, socio,
   apoderado, dependiente_economico) apuntan al mismo `persona_id`. Únicos
   `(empresa_id, persona_id)` en clientes y colaboradores.
2. **PII cifrada + hash determinista.** Columnas `*_cifrado` con cast `encrypted` de Laravel
   (APP_KEY). Para dedupe/búsqueda exacta: `*_hash` = HMAC-SHA256 del valor normalizado
   (mayúsculas, sin acentos ni separadores) con una sal **por empresa** derivada de
   `personas.pii.clave_hash` + uuid de la empresa. Índices únicos parciales
   `(empresa_id, curp_hash)` y `(empresa_id, rfc_hash)`. El hash se calcula en el evento
   `saving` del modelo, nunca a mano. El mismo CURP en otra empresa es válido y produce otro hash.
3. **Enmascarado** en recursos API (`Enmascarador`: CURP `****************09`, teléfono
   `******5678`, correo `j*****@dominio`) salvo permiso `personas.persona.ver_datos_sensibles`.
   Cada consulta sin enmascarar se audita (`personas.datos_sensibles.consultados`).
4. **Duplicados probables**: hash exacto (CURP/RFC) + `pg_trgm` (`%` con índice GIN sobre
   `nombre_completo_busqueda`, umbral `personas.duplicados.umbral_similitud`) con la misma
   fecha de nacimiento.
5. **Fusión** con autorización dual: solicitud (`personas.persona.fusionar`) y aplicación por
   otro usuario (`personas.persona.autorizar_fusion`, `Autorizador::verificarAprobacion`). Se
   re-apuntan roles y datos; la absorbida **no se borra**: `estado=fusionada`,
   `fusionada_en`, `persona_destino_id`. Las relaciones origen↔destino se cierran
   (`vigente=false`). No se fusionan dos personas con el mismo rol (dos clientes).
6. **Bloqueos corporativos sin compartir PII**: `bloqueos_personas.hash_corporativo` usa una
   sal **por corporativo**; otra empresa del corporativo lo detecta recalculando el hash
   con los documentos de su propia persona. El motivo y la persona de origen no se revelan.
   Los bloqueos nunca se borran (trigger `corelana_prohibir_modificacion` en DELETE).

## Consecuencias
- Rotar `PERSONAS_CLAVE_HASH` exige re-hash de todas las columnas `*_hash` (comando pendiente).
- Rotar APP_KEY exige re-cifrado (usar `APP_PREVIOUS_KEYS`).
- La búsqueda por CURP/RFC es solo exacta; la difusa es por nombre.
- Las fusiones conservan la PII de la absorbida como historia (no se transfiere al destino).
