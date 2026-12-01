# ADR-0002 · Saga orquestada desde order-service

**Estado:** aceptado

## Contexto
"Crear pedido" abarca tres servicios con bases separadas (inventario, pagos, pedidos). No hay transacción
distribuida (2PC descartado: acopla disponibilidad y no lo soporta Kafka).

## Decisión
Saga **orquestada** (process manager) en `Ordering\Domain\Saga\OrderSaga`:

```
AWAITING_STOCK ──StockReserved──▶ AWAITING_PAYMENT ──PaymentCompleted──▶ COMPLETED
     │ StockReservationFailed            │ PaymentFailed / TimedOut
     ▼                                   ▼
  REJECTED                         COMPENSATING ──StockReleased──▶ CANCELLED
```

- La máquina de estados es **pura** (sin framework ni IO): recibe señales y registra comandos a enviar; el
  coordinador de aplicación persiste saga + pedido + outbox en una transacción.
- **Timeouts**: cada paso tiene deadline; `saga:expire --watch` (worker dedicado, cada 2 s; antes el scheduler, ver ADR-0009) envía `TimedOut`. Un timeout en
  `COMPENSATING` **reenvía** `ReleaseStock` — las compensaciones deben terminar ocurriendo.
- **Pago tardío**: un `PaymentCompleted` recibido tras compensar dispara `RefundPayment`.
- Señales duplicadas o fuera de orden se **ignoran** según el estado (y se registran en logs).
- Bloqueo pesimista (`SELECT … FOR UPDATE`) sobre la fila de la saga: consumer y job de timeouts nunca aplican
  dos señales a la vez.

## Por qué orquestación y no coreografía
El flujo tiene compensaciones y timeouts: con orquestación hay **un lugar** que conoce el estado y el historial
(`GET /api/orders/{id}` lo expone). Con coreografía la lógica queda repartida y es difícil razonar sobre fallos.
El coste — acoplamiento del orquestador a los comandos de los participantes — se acota con el contrato AsyncAPI.
