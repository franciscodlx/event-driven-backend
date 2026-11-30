-- Database-per-service on a shared dev server: each service owns its schema and credentials;
-- no service can read another's tables. Integration happens only through Kafka.
CREATE USER orders WITH PASSWORD 'orders';
CREATE DATABASE orders OWNER orders;

CREATE USER payments WITH PASSWORD 'payments';
CREATE DATABASE payments OWNER payments;

CREATE USER inventory WITH PASSWORD 'inventory';
CREATE DATABASE inventory OWNER inventory;
