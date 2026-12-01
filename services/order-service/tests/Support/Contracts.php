<?php

declare(strict_types=1);

namespace Tests\Support;

use Messaging\Message;
use Opis\JsonSchema\Errors\ErrorFormatter;
use Opis\JsonSchema\Validator;
use Ramsey\Uuid\Uuid;

/**
 * Contract-test helpers (ADR-0008): validate envelopes against contracts/schemas and load the
 * canonical examples in contracts/examples. Same role as services/node/test-support/contracts.ts.
 */
final class Contracts
{
    private const string ID_PREFIX = 'https://edb.local/contracts/';

    private static ?Validator $validator = null;

    public static function dir(): string
    {
        return dirname(__DIR__, 4).'/contracts';
    }

    /**
     * Problems of $message against its contract (`<type>.v<version>`); empty when it conforms.
     *
     * @return list<string>
     */
    public static function violations(Message $message): array
    {
        $json = json_decode($message->toJson(), flags: JSON_THROW_ON_ERROR);
        $name = sprintf('%s.v%d', $message->type, $message->version);
        if (! is_file(self::dir()."/schemas/$name.schema.json")) {
            return ["no schema contracts/schemas/$name.schema.json"];
        }

        $errors = [];
        foreach (['envelope' => $json, $name => $json->payload] as $schema => $data) {
            $result = self::validator()->validate($data, self::ID_PREFIX."$schema.schema.json");
            if (! $result->isValid() && $result->error() !== null) {
                foreach ((new ErrorFormatter)->format($result->error(), false) as $path => $message) {
                    $errors[] = "$schema$path $message";
                }
            }
        }

        return $errors;
    }

    /**
     * Canonical example of a message version, addressed to $orderId and with a fresh id (so the
     * inbox treats each delivery as a new message).
     */
    public static function example(string $type, int $version, string $orderId): Message
    {
        $raw = (string) file_get_contents(self::dir()."/examples/$type.v$version.json");
        $data = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
        $data['id'] = Uuid::uuid7()->toString();
        $data['aggregateId'] = $data['correlationId'] = $data['payload']['orderId'] = $orderId;

        return Message::fromJson(json_encode($data, JSON_THROW_ON_ERROR));
    }

    private static function validator(): Validator
    {
        if (self::$validator === null) {
            self::$validator = new Validator;
            self::$validator->resolver()?->registerPrefix(self::ID_PREFIX, self::dir().'/schemas/');
            self::$validator->setMaxErrors(10);
        }

        return self::$validator;
    }
}
