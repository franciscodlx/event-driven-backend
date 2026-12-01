# ADR-0010 · Seguridad: TLS + SASL en Kafka, ACLs de mínimo privilegio y secretos fuera del repositorio

**Estado:** aceptado

## Contexto
Hasta la iteración 5 cualquier proceso con red hacia Kafka podía leer o escribir **cualquier** tópico sin
credenciales y en texto plano: un servicio comprometido podía falsificar `PaymentCompleted` y confirmar pedidos
sin cobro. Las contraseñas de Postgres y la `APP_KEY` estaban escritas en `docker-compose.yml`.

## Modelo de amenazas (local → producción)
| Amenaza | Control |
|---|---|
| Escuchar o alterar mensajes en la red | TLS en **todos** los listeners: clientes, broker↔broker y quórum de controllers |
| Cliente anónimo o con credenciales robadas de otro servicio | SASL: un principal por servicio; sin super-usuario salvo `admin` |
| Servicio comprometido que falsifica eventos ajenos o lee comandos de otros | ACLs de mínimo privilegio, `allow.everyone.if.no.acl.found=false` |
| Secretos en el repositorio / en la imagen | `.env` generado localmente (`make secrets`, ignorado por git); el compose falla si falta |
| Un servicio leyendo la base de otro | usuario y base por servicio, `REVOKE ALL … FROM PUBLIC` |

## Decisión
- **TLS** con una CA local generada al arrancar (`kafka-secrets`, `infra/kafka/init-secrets.sh`): certificado de
  broker con SAN `kafka, kafka-2, kafka-3, localhost`. Los clientes sólo reciben la **CA pública** (volumen
  `kafka-ca`) y verifican el certificado **y el nombre** del broker; no hay fallback a texto plano.
- **SASL/PLAIN sobre TLS**, un usuario por proceso lógico: `order-service`, `payment-service`, `inventory-service`,
  `ops-cli`, `monitoring` (exporter y Kafka UI de sólo lectura) y `admin` (sólo herramientas de infraestructura).
  PLAIN es aceptable únicamente porque viaja dentro de TLS; en producción, SCRAM-SHA-512 u OAUTHBEARER.
- **ACLs** creadas por `kafka-init` (`infra/kafka/create-topics.sh`), derivadas del contrato:

  | Principal | Lee | Escribe |
  |---|---|---|
  | order-service | `inventory.events`, `payment.events` | `inventory.commands`, `payment.commands`, `order.events`, sus DLQ |
  | inventory-service | `inventory.commands` | `inventory.events`, `inventory.commands.dlq` |
  | payment-service | `payment.commands` | `payment.events`, `payment.commands.dlq` |
  | ops-cli | las 4 DLQ | los 4 tópicos originales (replay); grupos `ops-dlq-reader-*` |
  | monitoring | todo (lectura) | nada |

- **Secretos** en `.env` (generado con valores aleatorios por `scripts/generate-secrets.sh`, idempotente, `chmod 600`);
  `docker-compose.yml` sólo los referencia con `${VAR:?run make secrets}`. `.env.example` documenta las variables.
- Los kits validan la configuración al arrancar: `SASL_SSL` sin usuario, contraseña o CA legible es un error de
  arranque (`kafkaSecurity()` en Node, `KafkaConfig::saslSsl()` en PHP).
- `make e2e` (escenario 12) prueba que se rechazan: un cliente sin TLS/SASL, una contraseña incorrecta, que
  payment-service publique en `order.events` y que lea `inventory.commands`.

## Consecuencias
- \+ Un servicio comprometido sólo puede emitir los eventos que ya le corresponden: no puede confirmar pedidos ajenos.
- \+ Sin secretos en git; cada entorno tiene los suyos.
- − Rotar una contraseña de Kafka o de Postgres exige reiniciar brokers (JAAS estático) o `make reset` (las de
  Postgres se fijan al inicializar el volumen). Con SCRAM las credenciales serían dinámicas.
- − La CA local no es una PKI: en producción, certificados de la PKI corporativa o de un gestor (cert-manager, ACM).
- − Los secretos siguen siendo variables de entorno de los contenedores (visibles con `docker inspect`). Producción:
  un gestor de secretos (Vault, AWS Secrets Manager) o *Docker/Kubernetes secrets* montados como archivos.
- − Grafana sigue en modo anónimo y Prometheus/Jaeger sin autenticación: aceptable sólo porque escuchan en
  `127.0.0.1`.
