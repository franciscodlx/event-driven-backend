# ADR-0008 · Contratos verificables y evolución de esquemas (upcasting)

**Estado:** aceptado

## Contexto
El contrato vivía en `asyncapi.yaml` y en dos validadores escritos a mano (zod en Node, validación ad hoc en PHP).
Nada comprobaba que lo que un servicio **produce** coincida con lo que el otro **acepta**: un campo renombrado en
PHP se descubría en producción, como mensajes en la DLQ. Tampoco había una forma segura de hacer un cambio
**incompatible**: Kafka retiene mensajes viejos, los reintentos y la DLQ los reprocesan días después, y los
servicios no se despliegan a la vez.

## Decisión
- **JSON Schema por tipo y versión** en `contracts/schemas/<Type>.v<N>.schema.json` (draft 2020-12), más
  `envelope.schema.json`. Es la fuente de verdad: `asyncapi.yaml` sólo los referencia.
- **Un ejemplo canónico por versión** en `contracts/examples/<Type>.v<N>.json`, el mismo para todos los lenguajes.
- **Contract tests en ambos lados**, sin broker:
  - *productor*: se ejecuta el código real (saga en PHP, handlers en Node) y **todo** lo que llega al outbox se
    valida contra su esquema (`Contracts::violations`, `contractViolations`);
  - *consumidor*: el servicio procesa los ejemplos canónicos de cada tipo que consume;
  - *catálogo*: cada esquema tiene ejemplo válido y cada `$ref` del AsyncAPI existe.
  Corren en `make test` y en CI (`make contracts` los aísla).
- **Versionado con upcasters.** `version` del sobre sube sólo con cambios incompatibles. Cada consumidor registra
  pasos puros `vN → vN+1` (`Upcasters`, igual en ambos kits) y el `MessageConsumer` actualiza el mensaje **antes**
  de enrutarlo: los handlers sólo conocen la última versión. Un mensaje más nuevo de lo que el consumidor entiende
  lanza `UnsupportedMessageVersion` (no reintentable) y va a la DLQ, desde donde se reprocesa tras actualizar el
  consumidor (ADR-0006). La identidad del mensaje no cambia, así que la deduplicación del inbox se mantiene.
- **Orden de despliegue (expand → migrate → contract):** primero el consumidor acepta vN y vN+1 (upcaster), luego
  el productor emite vN+1; el upcaster se retira cuando ya no quedan vN en tópicos, reintentos ni DLQ.
- **Primer caso real:** `ProcessPayment` v2 lleva el importe como objeto (`amount: {cents, currency}`, como el
  `Money` del dominio). order-service emite v2; payment-service acepta v1 y v2.

## Consecuencias
- \+ Un cambio de contrato rompe un test en el repositorio del productor o del consumidor, no la saga en producción.
- \+ Mensajes viejos (retenidos, reintentados, en DLQ) siguen siendo procesables después de un cambio incompatible.
- − Esquemas y validadores runtime (zod, PHP) coexisten: los tests garantizan que coincidan, pero son dos fuentes
  que mantener. Generar los validadores desde los esquemas sería el siguiente paso.
- − Sin registro de esquemas (Schema Registry): la compatibilidad se verifica en CI, no en el broker. Es suficiente
  mientras los productores y consumidores vivan en este repositorio.
