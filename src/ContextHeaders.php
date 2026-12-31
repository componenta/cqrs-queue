<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Queue\Internal\JsonValues;
use Componenta\CQRS\Queue\Internal\Names;
use Componenta\Queue\Exception\PermanentMessageException;
use Componenta\Queue\Headers;
use InvalidArgumentException;
use JsonException;
use ReflectionReference;

use function preg_match;
use function str_starts_with;

/** Explicit wire mapping for transportable operation attributes. */
final readonly class ContextHeaders
{
    public const string FORMAT_HEADER = 'cqrs-format';
    public const string FORMAT_VERSION = '1';
    public const string CONTEXT_PREFIX = 'cqrs-context-';

    private const string JSON_FORMAT_VERSION = '2';
    private const int MAX_JSON_DEPTH = 64;

    /** @var array<string, string> */
    private array $attributeToHeader;

    /** @var array<string, string> */
    private array $headerToAttribute;

    /** @var array<string, true> */
    private array $jsonAttributes;

    /**
     * @param array<array-key, mixed> $attributes String attribute name => lower-case wire suffix.
     * @param array<array-key, mixed> $jsonAttributes JSON-valued attribute name => lower-case wire suffix.
     */
    public function __construct(array $attributes = [], array $jsonAttributes = [])
    {
        $outbound = [];
        $inbound = [];
        $json = [];
        foreach ([$attributes, $jsonAttributes] as $set => $mapping) {
            foreach ($mapping as $attribute => $suffix) {
                $attribute = Names::attribute($attribute);
                if (!is_string($suffix) || preg_match('/\A[a-z][a-z0-9_-]*\z/', $suffix) !== 1) {
                    throw new InvalidArgumentException('Context wire suffixes must be lower-case ASCII identifiers starting with a letter.');
                }
                $header = self::CONTEXT_PREFIX . $suffix;
                if (isset($inbound[$header])) {
                    throw new InvalidArgumentException('Two operation attributes cannot share a context header.');
                }
                if (isset($outbound[$attribute])) {
                    throw new InvalidArgumentException('An operation attribute must have one context encoding.');
                }
                $outbound[$attribute] = $header;
                $inbound[$header] = $attribute;
                if ($set === 1) {
                    $json[$attribute] = true;
                }
            }
        }
        $this->attributeToHeader = $outbound;
        $this->headerToAttribute = $inbound;
        $this->jsonAttributes = $json;
    }

    /** @param array<string, mixed> $attributes */
    public function encode(array $attributes): Headers
    {
        $headers = [self::FORMAT_HEADER => $this->format()];
        foreach ($this->attributeToHeader as $attribute => $header) {
            if (!array_key_exists($attribute, $attributes)) {
                continue;
            }

            $value = $attributes[$attribute];
            if (isset($this->jsonAttributes[$attribute])) {
                if (ReflectionReference::fromArrayElement($attributes, $attribute) !== null) {
                    throw new InvalidArgumentException('A JSON context attribute cannot retain a PHP reference.');
                }
                $headers[$header] = self::encodeJson($value, $attribute);
                continue;
            }

            if (!is_string($value)) {
                throw new InvalidArgumentException('Allowlisted operation context values must be strings.');
            }
            $headers[$header] = $value;
        }
        return new Headers($headers);
    }

    /** @return array<string, mixed> */
    public function decode(Headers $headers): array
    {
        if (($headers->values[self::FORMAT_HEADER] ?? null) !== $this->format()) {
            throw new PermanentMessageException('The message does not use the supported CQRS bridge format.');
        }
        $attributes = [];
        foreach ($headers->values as $header => $value) {
            if ($header === self::FORMAT_HEADER || !str_starts_with($header, 'cqrs-')) {
                continue;
            }
            $attribute = $this->headerToAttribute[$header] ?? null;
            if ($attribute === null) {
                throw new PermanentMessageException('The message contains an unregistered CQRS context or runtime header.');
            }

            if (isset($this->jsonAttributes[$attribute])) {
                try {
                    $value = JsonValues::decode($value, self::MAX_JSON_DEPTH);
                    JsonValues::assertSupported($value, $attribute);
                } catch (InvalidCommandPayloadException $error) {
                    throw new PermanentMessageException('The message contains invalid JSON operation context.', previous: $error);
                }
            }
            $attributes[$attribute] = $value;
        }
        return $attributes;
    }

    private function format(): string
    {
        return $this->jsonAttributes === [] ? self::FORMAT_VERSION : self::JSON_FORMAT_VERSION;
    }

    private static function encodeJson(mixed $value, string $attribute): string
    {
        try {
            JsonValues::assertSupported($value, $attribute);
            $payload = json_encode($value, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION, self::MAX_JSON_DEPTH);
            $decoded = JsonValues::decode($payload, self::MAX_JSON_DEPTH);
        } catch (InvalidCommandPayloadException | JsonException $error) {
            throw new InvalidArgumentException('Cannot encode JSON operation context.', previous: $error);
        }

        if (!JsonValues::equivalent($value, $decoded)) {
            throw new InvalidArgumentException('JSON encoding changed an operation context value.');
        }

        return $payload;
    }
}
