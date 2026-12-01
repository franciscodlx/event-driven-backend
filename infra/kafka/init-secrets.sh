#!/usr/bin/env bash
# Kafka TLS material and admin client config, generated once into the `kafka-secrets` volume (ADR-0010):
#   ca.pem            local CA — the only file clients need (to verify the brokers)
#   broker.p12        broker key + certificate (SAN: kafka, kafka-2, kafka-3, localhost), signed by the CA
#   truststore.p12    the CA, for brokers talking to each other and for the Kafka CLI tools
#   admin.properties  SASL_SSL client config of the `admin` super user, for the CLI tools inside the brokers
# Idempotent: an existing CA is kept (rotating it means `make reset`).
set -euo pipefail
: "${KAFKA_SSL_STORE_PASSWORD:?}" "${KAFKA_ADMIN_PASSWORD:?}"
cd /secrets
umask 077

if [[ ! -f ca.pem ]]; then
  openssl req -x509 -newkey rsa:3072 -sha256 -days 3650 -nodes -subj "/CN=edb-local-kafka-ca" \
    -keyout ca.key -out ca.pem 2>/dev/null
  openssl req -newkey rsa:3072 -sha256 -nodes -subj "/CN=kafka" -keyout broker.key -out broker.csr 2>/dev/null
  printf 'subjectAltName=DNS:kafka,DNS:kafka-2,DNS:kafka-3,DNS:localhost\nextendedKeyUsage=serverAuth,clientAuth\n' >ext.cnf
  openssl x509 -req -sha256 -days 825 -in broker.csr -CA ca.pem -CAkey ca.key -CAcreateserial \
    -extfile ext.cnf -out broker.pem 2>/dev/null
  rm -f broker.csr ext.cnf ca.srl
  echo "generated a new local CA and broker certificate"
fi

# Stores are rebuilt every time so they always match the current password in .env.
rm -f broker.p12 truststore.p12
openssl pkcs12 -export -name broker -inkey broker.key -in broker.pem -certfile ca.pem \
  -out broker.p12 -passout "pass:$KAFKA_SSL_STORE_PASSWORD"
keytool -importcert -noprompt -alias edb-ca -file ca.pem -keystore truststore.p12 -storetype PKCS12 \
  -storepass "$KAFKA_SSL_STORE_PASSWORD" >/dev/null 2>&1

cat >admin.properties <<PROPS
security.protocol=SASL_SSL
sasl.mechanism=PLAIN
sasl.jaas.config=org.apache.kafka.common.security.plain.PlainLoginModule required username="admin" password="$KAFKA_ADMIN_PASSWORD";
ssl.truststore.location=/etc/kafka/secrets/truststore.p12
ssl.truststore.type=PKCS12
ssl.truststore.password=$KAFKA_SSL_STORE_PASSWORD
PROPS

# Brokers run as uid 1000; every client only needs the public CA certificate.
chown 1000:1000 ./*
chmod 600 ca.key broker.key broker.p12 truststore.p12 admin.properties
chmod 644 ca.pem broker.pem
echo "kafka secrets ready: $(ls | tr '\n' ' ')"
