<?php

declare(strict_types=1);

namespace Messaging\Infrastructure\Kafka;

use InvalidArgumentException;
use RdKafka\Conf;

final readonly class KafkaConfig
{
    /**
     * TLS + SASL/PLAIN settings for librdkafka (ADR-0010). Broker certificates are verified against
     * $caFile, hostname included; there is no plaintext fallback.
     *
     * @return array<string, string>
     */
    public static function saslSsl(string $username, string $password, string $caFile): array
    {
        if ($username === '' || $password === '' || ! is_readable($caFile)) {
            throw new InvalidArgumentException('SASL_SSL needs KAFKA_SASL_USERNAME, KAFKA_SASL_PASSWORD and a readable KAFKA_SSL_CA_FILE');
        }

        return [
            'security.protocol' => 'SASL_SSL',
            'sasl.mechanisms' => 'PLAIN',
            'sasl.username' => $username,
            'sasl.password' => $password,
            'ssl.ca.location' => $caFile,
            'ssl.endpoint.identification.algorithm' => 'https',
        ];
    }

    /**
     * @param  array<string, string>  $overrides  raw librdkafka properties
     */
    public function __construct(
        public string $brokers,
        public string $clientId,
        public array $overrides = [],
    ) {}

    public function toConf(): Conf
    {
        $conf = new Conf;
        $conf->set('bootstrap.servers', $this->brokers);
        $conf->set('client.id', $this->clientId);
        foreach ($this->overrides as $name => $value) {
            $conf->set($name, $value);
        }

        return $conf;
    }
}
