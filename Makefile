SHELL := /bin/bash
COMPOSE := docker compose
ORDER := services/order-service
NODE := services/node

.DEFAULT_GOAL := help

help: ## Lista los comandos disponibles
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-14s\033[0m %s\n", $$1, $$2}'

up: ## Construye y levanta todo el stack (Kafka, Postgres, servicios)
	$(COMPOSE) up -d --build
	$(COMPOSE) --profile tools build ops-cli
	@echo "order-api http://localhost:8181 · payment http://localhost:8182 · inventory http://localhost:8183 · kafka-ui http://localhost:8190 · jaeger http://localhost:8186"

down: ## Detiene el stack (conserva datos)
	$(COMPOSE) down

reset: ## Detiene el stack y borra volúmenes (Kafka + Postgres desde cero)
	$(COMPOSE) down -v

ps: ## Estado de los contenedores
	$(COMPOSE) ps

logs: ## Logs en vivo de los servicios de negocio
	$(COMPOSE) logs -f order-api order-relay order-consumer order-scheduler payment-service inventory-service

e2e: ## Ejecuta los escenarios end-to-end contra el stack levantado
	./scripts/e2e.sh

test: test-php test-node ## Tests unitarios + feature de ambos stacks

test-php: ## Tests de Laravel (PHPUnit, SQLite en memoria)
	cd $(ORDER) && php artisan test

test-node: ## Tests de Node (Vitest)
	cd $(NODE) && pnpm test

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
	    --topic $$t.dlq --from-beginning --timeout-ms 3000 --property print.headers=true 2>/dev/null || true; \
	done

dlq-list: ## Lista una DLQ con ops-cli:  make dlq-list TOPIC=payment.commands
	@$(COMPOSE) run --rm -T ops-cli dlq list $(TOPIC)

dlq-replay: ## Reinyecta mensajes de una DLQ:  make dlq-replay TOPIC=payment.commands ARGS="--key <orderId>"
	@$(COMPOSE) run --rm -T ops-cli dlq replay $(TOPIC) $(ARGS)

outage: ## Simula caída de la pasarela de pago:  make outage ON=true|false
	@curl -fsS -X PUT http://localhost:8182/simulator/outage -H 'Content-Type: application/json' -d '{"enabled":$(ON)}'; echo

outbox: ## Estado del outbox de cada servicio
	@$(COMPOSE) exec -T postgres psql -U orders -d orders -c "SELECT status, count(*) FROM outbox_messages GROUP BY 1"
	@$(COMPOSE) exec -T postgres psql -U payments -d payments -c "SELECT status, count(*) FROM outbox_messages GROUP BY 1"
	@$(COMPOSE) exec -T postgres psql -U inventory -d inventory -c "SELECT status, count(*) FROM outbox_messages GROUP BY 1"

.PHONY: help up down reset ps logs e2e test test-php test-node lint install dlq dlq-list dlq-replay outage outbox
