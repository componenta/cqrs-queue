<?php

declare(strict_types=1);

use Componenta\CQRS\Queue\ContextHeaders;
use Componenta\Queue\Headers;

it('round trips mixed context after missing optional attributes without consuming transport headers', function (): void {
    $context = new ContextHeaders(['tenant' => 'tenant', 'locale' => 'locale'], ['tags' => 'tags', 'ratio' => 'ratio']);
    $attributes = ['locale' => 'de', 'tags' => ['priority' => 1], 'ratio' => 1.0];
    $headers = $context->encode($attributes);

    expect($headers->values)->toBe([
        'cqrs-format' => '2',
        'cqrs-context-locale' => 'de',
        'cqrs-context-tags' => '{"priority":1}',
        'cqrs-context-ratio' => '1.0',
    ])->and($context->decode(new Headers(['trace' => 'local'] + $headers->values)))->toBe($attributes);
});

it('rejects invalid and ambiguous context mappings', function (array $plain, array $json, string $reason): void {
    expect(fn () => new ContextHeaders($plain, $json))->toThrow(InvalidArgumentException::class, $reason);
})->with([
    'two encodings' => [['id' => 'id'], ['id' => 'other'], 'one context encoding'],
    'whitespace attribute' => [['  ' => 'id'], [], 'attribute names'],
    'invalid UTF-8' => [["tenant\xff" => 'id'], [], 'attribute names'],
    'control character' => [["tenant\n" => 'id'], [], 'attribute names'],
    'numeric attribute' => [[1 => 'id'], [], 'attribute names'],
    'non-string suffix' => [[], ['id' => 1], 'wire suffixes'],
]);

it('rejects lossy JSON context before publication', function (): void {
    $context = new ContextHeaders(jsonAttributes: ['info' => 'info']);
    $value = ['key' => 'value'];
    $attributes = ['info' => &$value];
    $removed = ['key' => 'value', 7 => 'removed'];
    unset($removed[7]);

    expect(fn () => $context->encode($attributes))
        ->toThrow(InvalidArgumentException::class, 'cannot retain a PHP reference')
        ->and(fn () => $context->encode(['info' => $removed]))
        ->toThrow(InvalidArgumentException::class, 'JSON encoding changed an operation context value')
        ->and(fn () => $context->encode(['info' => ["\xff"]]))
        ->toThrow(InvalidArgumentException::class, 'Cannot encode JSON operation context')
        ->and(fn () => $context->encode(['info' => ['child' => new stdClass()]]))
        ->toThrow(function (InvalidArgumentException $error): void {
            expect($error->getPrevious()?->getMessage())->toContain('JSON field "info.child" contains unsupported value of type stdClass');
        });
});

it('preserves the JSON nesting boundary and refuses non-finite numeric context from the wire', function (): void {
    $context = new ContextHeaders(jsonAttributes: ['info' => 'info']);
    $value = 1.0;
    for ($i = 0; $i < 63; ++$i) {
        $value = [$value];
    }
    $attributes = ['info' => $value];

    expect($context->decode($context->encode($attributes)))->toBe($attributes)
        ->and(fn () => $context->encode(['info' => [$value]]))
        ->toThrow(InvalidArgumentException::class, 'Cannot encode JSON operation context')
        ->and(fn () => $context->decode(new Headers(['cqrs-format' => '2', 'cqrs-context-info' => '1e9999'])))
        ->toThrow(\Componenta\Queue\Exception\PermanentMessageException::class, 'invalid JSON operation context');
});
