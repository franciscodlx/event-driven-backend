<?php

declare(strict_types=1);

namespace Tests\Unit\Messaging;

use InvalidArgumentException;
use Messaging\Infrastructure\Kafka\KafkaConfig;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class KafkaConfigTest extends TestCase
{
    #[Test]
    public function sasl_ssl_verifies_the_broker_certificate_and_hostname(): void
    {
        $settings = KafkaConfig::saslSsl('order-service', 's3cret', __FILE__);

        self::assertSame('SASL_SSL', $settings['security.protocol']);
        self::assertSame('PLAIN', $settings['sasl.mechanisms']);
        self::assertSame(__FILE__, $settings['ssl.ca.location']);
        self::assertSame('https', $settings['ssl.endpoint.identification.algorithm']);
    }

    #[Test]
    public function incomplete_credentials_fail_fast_at_boot(): void
    {
        $this->expectException(InvalidArgumentException::class);
        KafkaConfig::saslSsl('order-service', '', '/missing/ca.pem');
    }
}
