SHELL := /bin/bash
COMPOSE := docker compose
ORDER := services/order-service
NODE := services/node

.DEFAULT_GOAL := help

help: ## Lista los comandos disponibles
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-14s\033[0m %s\n", $$1, $$2}'

secrets: ## Genera los secretos locales en .env (idempotente; nunca se versiona)
	@./scripts/generate-secrets.sh

up: secrets ## Construye y levanta todo el stack (Kafka, Postgres, servicios)
	$(COMPOSE) up -d --build
	$(COMPOSE) --profile tools build ops-cli
	@echo "order-api http://localhost:8181 · payment http://localhost:8182 · inventory http://localhost:8183 · kafka-ui http://localhost:8190"
	@echo "jaeger http://localhost:8186 · grafana http://localhost:8187 · prometheus http://localhost:8188 (alertas: /alerts)"

down: ## Detiene el stack (conserva datos)
	$(COMPOSE) down

reset: ## Detiene el stack y borra volúmenes (Kafka + Postgres desde cero)
	$(COMPOSE) down -v

ps: ## Estado de los contenedores
	$(COMPOSE) ps

logs: ## Logs en vivo de los servicios de negocio
	$(COMPOSE) logs -f order-api order-relay order-consumer order-saga-expirer order-scheduler payment-service inventory-service

e2e: ## Ejecuta los escenarios end-to-end contra el stack levantado
	./scripts/e2e.sh

restock: ## Fixture de pruebas: repone stock disponible  make restock [UNITS=5000]
	@./scripts/restock.sh $(or $(UNITS),5000)

load: ## Prueba de carga k6 + SLIs + auditoría:  make load [RATE=20] [DURATION=2m]
	RATE=$(or $(RATE),20) DURATION=$(or $(DURATION),2m) ./scripts/load.sh

chaos: ## Prueba de caos bajo carga + auditoría de consistencia (stack levantado, ~3 min)
	./scripts/chaos.sh

test: test-php test-node ## Tests unitarios + feature de ambos stacks

test-php: ## Tests de Laravel (PHPUnit, SQLite en memoria)
	cd $(ORDER) && php artisan test

test-node: ## Tests de Node (Vitest)
	cd $(NODE) && pnpm test

alerts-test: ## Valida y prueba las reglas de alerta con promtool (no necesita el stack)
	docker run --rm --entrypoint promtool -v "$(CURDIR)/infra/prometheus:/etc/prometheus:ro" -w /etc/prometheus \
	  prom/prometheus:v3.7.3 check rules alerts.yml slos.yml
	docker run --rm --entrypoint promtool -v "$(CURDIR)/infra/prometheus:/etc/prometheus:ro" -w /etc/prometheus \
	  prom/prometheus:v3.7.3 test rules alerts.test.yml slos.test.yml
	docker run --rm --entrypoint amtool -v "$(CURDIR)/infra/alertmanager:/etc/alertmanager:ro" \
	  prom/alertmanager:v0.28.1 check-config /etc/alertmanager/alertmanager.yml

alerts: ## Alertas activas (pending/firing) según Prometheus
	@curl -fsS http://localhost:8188/api/v1/alerts | jq -r '.data.alerts[] | "\(.state)\t\(.labels.alertname)\t\(.labels.job // .labels.topic // "")\t\(.annotations.summary)"' | column -t -s $$'\t' || true

contracts: ## Contract tests (JSON Schema de contracts/) en PHP y Node; no necesita el stack
	cd $(ORDER) && php artisan test --testsuite Contract
	cd $(NODE) && pnpm vitest run test-support apps/payment-service/test/contract.test.ts apps/inventory-service/test/contract.test.ts

inject: ## Sólo dev: publica un sobre crudo:  make inject TOPIC=payment.commands FILE=examples/messages/x.json
	@line=$$(jq -c . "$(FILE)") && key=$$(jq -r .aggregateId "$(FILE)") && \
	  headers="message-id:$$(jq -r .id "$(FILE)"),message-type:$$(jq -r .type "$(FILE)")" && \
	  printf '%s\t%s\t%s\n' "$$headers" "$$key" "$$line" | $(COMPOSE) exec -T kafka /opt/kafka/bin/kafka-console-producer.sh \
	    --bootstrap-server localhost:9092 --producer.config /etc/kafka/secrets/admin.properties --topic $(TOPIC) --property parse.key=true --property parse.headers=true && \
	  echo "publicado $$(jq -r '"\(.type) v\(.version) key=\(.aggregateId)"' "$(FILE)") en $(TOPIC)"

notify-test: ## Envía una alerta sintética a Alertmanager:  make notify-test [SEVERITY=critical|warning]
	@curl -fsS -XPOST http://localhost:8189/api/v2/alerts -H 'Content-Type: application/json' \
	  -d '[{"labels":{"alertname":"NotificationPipelineTest","severity":"$(or $(SEVERITY),critical)","job":"demo"},"annotations":{"summary":"Prueba de la cadena de notificación"}}]' \
	  && echo "enviada; en ~10 s: make notifications"

notifications: ## Notificaciones que Alertmanager envió (receptor pager/ticket, estado, alerta)
	@$(COMPOSE) logs --no-log-prefix alert-sink 2>/dev/null | jq -Rr 'fromjson? | select(.json != null) \
	  | .path as $$r | .json.alerts[] | "\($$r | ltrimstr("/"))\t\(.status)\t\(.labels.alertname)\t\(.labels.severity)\t\(.annotations.summary)"' \
	  | column -t -s $$'\t' || true

lint: ## Pint + PHPStan (nivel 8) + ESLint + tsc
	cd $(ORDER) && vendor/bin/pint --test && vendor/bin/phpstan analyse --no-progress --memory-limit=1G
	cd $(NODE) && pnpm lint && pnpm typecheck

install: ## Instala dependencias locales (composer + pnpm)
	cd $(ORDER) && composer install
	cd $(NODE) && pnpm install

dlq: ## Muestra los mensajes de todas las DLQ (con cabeceras de diagnóstico)
	@for t in inventory.commands inventory.events payment.commands payment.events; do \
	  echo "── $$t.dlq"; \
	  $(COMPOSE) exec -T kafka /opt/kafka/bin/kafka-console-consumer.sh --bootstrap-server localhost:9092 \
	    --consumer.config /etc/kafka/secrets/admin.properties \
	    --topic $$t.dlq --from-beginning --timeout-ms 3000 --property print.headers=true 2>/dev/null || true; \
	done

dlq-list: ## Lista una DLQ con ops-cli:  make dlq-list TOPIC=payment.commands
	@$(COMPOSE) run --rm -T ops-cli dlq list $(TOPIC)

dlq-replay: ## Reinyecta mensajes de una DLQ:  make dlq-replay TOPIC=payment.commands ARGS="--key <orderId>"
	@$(COMPOSE) run --rm -T ops-cli dlq replay $(TOPIC) $(ARGS)

audit: ## Auditoría de consistencia entre servicios:  make audit [SINCE=1h]
	@$(COMPOSE) run --rm -T ops-cli audit --since $(or $(SINCE),1h)

outage: ## Simula caída de la pasarela de pago:  make outage ON=true|false
	@curl -fsS -X PUT http://localhost:8182/simulator/outage -H 'Content-Type: application/json' -d '{"enabled":$(ON)}'; echo

outbox: ## Estado del outbox de cada servicio
	@$(COMPOSE) exec -T postgres psql -U orders -d orders -c "SELECT status, count(*) FROM outbox_messages GROUP BY 1"
	@$(COMPOSE) exec -T postgres psql -U payments -d payments -c "SELECT status, count(*) FROM outbox_messages GROUP BY 1"
	@$(COMPOSE) exec -T postgres psql -U inventory -d inventory -c "SELECT status, count(*) FROM outbox_messages GROUP BY 1"

.PHONY: help secrets up down reset ps logs e2e restock load chaos test test-php test-node alerts-test alerts notify-test notifications contracts inject lint install dlq dlq-list dlq-replay audit outage outbox
