-- W3C trace context of the transaction that wrote the message, so the relay (later, maybe in
-- another process) publishes it as part of the same distributed trace.
ALTER TABLE outbox_messages ADD COLUMN trace_context jsonb;
