-- Transactional outbox + idempotent-consumer inbox (same schema as the Laravel service).

CREATE TABLE outbox_messages (
  sequence      bigserial PRIMARY KEY,           -- commit order → publish order
  id            uuid        NOT NULL UNIQUE,     -- = envelope id = consumers' dedupe key
  topic         text        NOT NULL,
  message_key   text        NOT NULL,            -- Kafka record key (aggregate id)
  type          text        NOT NULL,
  payload       json        NOT NULL,            -- full envelope
  status        varchar(16) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'published', 'failed')),
  attempts      integer     NOT NULL DEFAULT 0,
  available_at  timestamptz NOT NULL DEFAULT now(),
  last_error    text,
  created_at    timestamptz NOT NULL DEFAULT now(),
  published_at  timestamptz
);
CREATE INDEX outbox_messages_status_available_idx ON outbox_messages (status, available_at);
CREATE INDEX outbox_messages_key_status_idx ON outbox_messages (message_key, status);

CREATE TABLE inbox_messages (
  message_id   uuid        NOT NULL,
  consumer     text        NOT NULL,
  processed_at timestamptz NOT NULL DEFAULT now(),
  PRIMARY KEY (message_id, consumer)
);
CREATE INDEX inbox_messages_processed_at_idx ON inbox_messages (processed_at);
