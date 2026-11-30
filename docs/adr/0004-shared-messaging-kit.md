# ADR-0004 · Un kit de mensajería por stack con el mismo diseño

**Estado:** aceptado

Se implementa el mismo modelo en ambos lenguajes, con nombres equivalentes, para que el patrón se aprenda una vez:

| Concepto | PHP (`Messaging\`) | TypeScript (`@edb/messaging`) |
|---|---|---|
| Envelope | `Message`, `MessageFactory` | `Message`, `MessageFactory` |
| Outbox | `Outbox`, `OutboxStore`, `OutboxRelay`, `DatabaseOutbox` | `OutboxWriter`, `OutboxStore`, `OutboxRelay`, `PgOutboxStore` |
| Inbox | `Inbox`, `DatabaseInbox` | `Inbox`, `PgInbox` |
| Pipeline | `MessageConsumer`, `HandlerMap`, `MessageHandler` | `MessageConsumer`, `HandlerMap`, `MessageHandler` |
| Reintentos | `RetryPolicy` | `RetryPolicy` |
| DLQ | `ProducerDeadLetterQueue` | `ProducerDeadLetterQueue` |
| Transporte | `RdKafkaProducer`, `KafkaConsumerLoop` (php-rdkafka) | `KafkaProducer`, `KafkaConsumerRunner` (KafkaJS) |

El núcleo depende sólo de **puertos** (`Producer`, `Inbox`, `TransactionManager`, `Clock`…); Kafka y Postgres son
adaptadores intercambiables, por eso todo el pipeline se prueba sin broker ni base.

Notas de interoperabilidad descubiertas al integrar:
- **Compresión gzip**: KafkaJS sólo decodifica gzip sin plugins nativos (LZ4 tumbaba al consumer Node).
- **Particionador murmur2** en librdkafka para que una key caiga en la misma partición que con KafkaJS/Java.
- **Fechas** ISO-8601 UTC con milisegundos y `Z` en ambos lados.
