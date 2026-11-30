CREATE TABLE payments (
  id              uuid PRIMARY KEY,
  order_id        uuid        NOT NULL UNIQUE,   -- natural idempotency: one payment per order
  customer_id     text        NOT NULL,
  amount_cents    bigint      NOT NULL CHECK (amount_cents >= 0),
  currency        char(3)     NOT NULL,
  status          varchar(16) NOT NULL CHECK (status IN ('COMPLETED', 'DECLINED', 'REFUNDED')),
  transaction_id  text,
  failure_reason  text,
  created_at      timestamptz NOT NULL,
  updated_at      timestamptz NOT NULL
);
