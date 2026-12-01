# syntax=docker/dockerfile:1.7
# One Dockerfile for every Node service of the workspace:  --build-arg SERVICE=payment-service

FROM node:22-alpine AS base
RUN corepack enable
WORKDIR /repo

# ---- Install all deps (cached by manifests only) and build ---------------------------------
FROM base AS build
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml tsconfig.base.json ./
COPY packages/messaging/package.json packages/messaging/
COPY packages/telemetry/package.json packages/telemetry/
COPY apps/payment-service/package.json apps/payment-service/
COPY apps/inventory-service/package.json apps/inventory-service/
COPY apps/ops-cli/package.json apps/ops-cli/
RUN pnpm install --frozen-lockfile
COPY packages packages
COPY apps apps
RUN pnpm -r build \
 # Tools without a database of their own (ops-cli) get an empty migrations dir for the runtime COPY.
 && for app in apps/*/; do mkdir -p "$app/migrations"; done

# ---- Production-only dependency tree ----------------------------------------------------------
FROM base AS prod-deps
COPY package.json pnpm-lock.yaml pnpm-workspace.yaml ./
COPY packages/messaging/package.json packages/messaging/
COPY packages/telemetry/package.json packages/telemetry/
COPY apps/payment-service/package.json apps/payment-service/
COPY apps/inventory-service/package.json apps/inventory-service/
COPY apps/ops-cli/package.json apps/ops-cli/
RUN pnpm install --frozen-lockfile --prod

# ---- Runtime ----------------------------------------------------------------------------------
FROM node:22-alpine AS runtime
ARG SERVICE
ENV NODE_ENV=production
WORKDIR /repo
COPY --from=prod-deps --chown=node:node /repo ./
COPY --from=build --chown=node:node /repo/packages/messaging/dist packages/messaging/dist
COPY --from=build --chown=node:node /repo/packages/messaging/migrations packages/messaging/migrations
COPY --from=build --chown=node:node /repo/packages/telemetry/dist packages/telemetry/dist
COPY --from=build --chown=node:node /repo/apps/${SERVICE}/dist apps/${SERVICE}/dist
COPY --from=build --chown=node:node /repo/apps/${SERVICE}/migrations apps/${SERVICE}/migrations
WORKDIR /repo/apps/${SERVICE}
USER node
EXPOSE 8080
HEALTHCHECK --interval=10s --timeout=3s --retries=5 CMD wget -qO- http://127.0.0.1:8080/health >/dev/null || exit 1
# The OpenTelemetry SDK is preloaded so `pg`/`http` are instrumented before the app imports them;
# it is configured (or disabled with OTEL_SDK_DISABLED=true) through the standard OTEL_* variables.
CMD ["node", "--enable-source-maps", "--import", "@edb/telemetry/register", "dist/main.js"]
