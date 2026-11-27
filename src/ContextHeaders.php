<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

use Componenta\CQRS\Queue\Internal\Names;
use Componenta\Queue\Exception\PermanentMessageException;
use Componenta\Queue\Headers;
use InvalidArgumentException;

/** An explicit, immutable allowlist of string-valued operation attributes. */
final readonly class ContextHeaders
{
    public const string FORMAT_HEADER = 'cqrs-format';
    public const string FORMAT_VERSION = '1';
    public const string CONTEXT_PREFIX = 'cqrs-context-';

    /** @var array<string,string> */
    private array $attributeToHeader;

    /** @var array<string,string> */
    private array $headerToAttribute;

    /** @param array<array-key,mixed> $attributes CQRS attribute name => lower-case wire suffix. */
    public function __construct(array $attributes = [])
    {
        $outbound = [];
        $inbound = [];
        foreach ($attributes as $attribute => $suffix) {
            $attribute = Names::attribute($attribute);
            if (!is_string($suffix) || preg_match('/\A[a-z][a-z0-9_-]*\z/', $suffix) !== 1) {
                throw new InvalidArgumentException('Context wire suffixes must be lower-case ASCII identifiers starting with a letter.');
            }
            $header = self::CONTEXT_PREFIX . $suffix;
            if (isset($inbound[$header])) {
                throw new InvalidArgumentException('Two operation attributes cannot share a context header.');
            }
            $outbound[$attribute] = $header;
            $inbound[$header] = $attribute;
        }
        $this->attributeToHeader = $outbound;
        $this->headerToAttribute = $inbound;
    }

    /** @param array<string,mixed> $attributes */
    public function encode(array $attributes): Headers
    {
        $headers = [self::FORMAT_HEADER => self::FORMAT_VERSION];
        foreach ($this->attributeToHeader as $attribute => $header) {
            if (!array_key_exists($attribute, $attributes)) {
                continue;
            }
            $value = $attributes[$attribute];
            if (!is_string($value)) {
                throw new InvalidArgumentException('Allowlisted operation context values must be strings.');
            }
            $headers[$header] = $value;
        }
        return new Headers($headers);
    }

    /** @return array<string,string> */
    public function decode(Headers $headers): array
    {
        if (($headers->values[self::FORMAT_HEADER] ?? null) !== self::FORMAT_VERSION) {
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
            $attributes[$attribute] = $value;
        }
        return $attributes;
    }
}
