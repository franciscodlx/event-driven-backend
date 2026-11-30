<?php

declare(strict_types=1);

namespace Messaging\Infrastructure\Kafka;

use RdKafka\Conf;

final readonly class KafkaConfig
{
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
