CREATE TABLE products (
  sku        text PRIMARY KEY,
  name       text        NOT NULL,
  available  integer     NOT NULL CHECK (available >= 0),
  reserved   integer     NOT NULL DEFAULT 0 CHECK (reserved >= 0),
  updated_at timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE reservations (
  order_id   uuid PRIMARY KEY,                -- natural idempotency: one reservation per order
  id         uuid        NOT NULL UNIQUE,
  status     varchar(16) NOT NULL CHECK (status IN ('RESERVED', 'REJECTED', 'RELEASED')),
  lines      jsonb       NOT NULL,
  reason     text,
  created_at timestamptz NOT NULL,
  updated_at timestamptz NOT NULL
);
