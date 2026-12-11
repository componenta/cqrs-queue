<?php

declare(strict_types=1);

namespace Componenta\CQRS\Queue;

use Closure;
use Componenta\CQRS\Queue\Exception\InvalidCommandPayloadException;
use Componenta\CQRS\Queue\Internal\JsonValues;
use InvalidArgumentException;
use JsonException;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use Throwable;

/** JSON command codec for one explicitly registered constructor-backed command class. */
final readonly class JsonCommandCodec implements CommandCodecInterface
{
    public const int FORMAT_VERSION = 1;

    private const string FORMAT_KEY = '__componenta_cqrs';
    private const string DATA_KEY = 'data';

    /** @var class-string */
    private string $commandClass;

    /** @var array<string, ObjectFieldCodecInterface> */
    private array $objectFields;

    /**
     * @param array<array-key, mixed> $objectFields
     */
    public function __construct(string $commandClass, array $objectFields = [], private int $version = self::FORMAT_VERSION)
    {
        if (!class_exists($commandClass) || $version < 1) {
            throw new InvalidArgumentException('A JSON command codec requires a known class and a positive version.');
        }
        $this->commandClass = (new ReflectionClass($commandClass))->getName();

        $fields = [];
        foreach ($objectFields as $name => $codec) {
            if (!is_string($name) || $name === '' || !$codec instanceof ObjectFieldCodecInterface) {
                throw new InvalidArgumentException('Object field codecs must be mapped by constructor field name.');
            }
            $fields[$name] = $codec;
        }
        $this->objectFields = $fields;
    }

    #[\Override]
    public function encode(object $command): string
    {
        if ($command::class !== $this->commandClass) {
            throw new InvalidCommandPayloadException(sprintf(
                'The codec for %s cannot encode %s.',
                $this->commandClass,
                $command::class,
            ));
        }

        return $this->encodeData($this->extractConstructorData(new ReflectionClass($command), $command));
    }

    #[\Override]
    public function decode(string $payload): object
    {
        $data = $this->payloadData(JsonValues::decode($payload));
        $commandClass = $this->commandClass;
        $reflection = new ReflectionClass($commandClass);
        $parameters = $this->constructorParameters($reflection);
        $properties = $this->assertSupportedProperties($reflection, $parameters);

        $unknownFields = array_values(array_diff(array_keys($data), array_keys($parameters)));
        if ($unknownFields !== []) {
            throw new InvalidCommandPayloadException(sprintf(
                'Payload for %s contains unknown field(s): %s.',
                $commandClass,
                implode(', ', $unknownFields),
            ));
        }

        $expectedState = [];
        foreach ($parameters as $name => $parameter) {
            if (array_key_exists($name, $data)) {
                $value = $data[$name];
                JsonValues::assertSupported($value, $name);
                if (!isset($this->objectFields[$name])) {
                    $this->assertParameterType($value, $parameter, $commandClass);
                }
                $expectedState[$name] = $value;
                continue;
            }

            // An object reference must be explicit, including for fields with a constructor default.
            if (isset($this->objectFields[$name]) || !$parameter->isDefaultValueAvailable()) {
                throw new InvalidCommandPayloadException("Missing required parameter '{$name}' for {$commandClass}.");
            }

            $value = $parameter->getDefaultValue();
            JsonValues::assertSupported($value, $name);
            $expectedState[$name] = $value;
        }

        // Admitting all ordinary state before resolving references avoids I/O on malformed payloads.
        foreach ($this->objectFields as $name => $codec) {
            $value = $codec->decode($expectedState[$name]);
            $this->assertParameterType($value, $parameters[$name], $commandClass);
            $expectedState[$name] = $value;
        }

        $command = $this->instantiate($reflection, array_values($expectedState));
        $this->assertNoDynamicProperties($command, $properties, $commandClass);
        $this->assertRoundTripState($command, $expectedState, $properties, $commandClass);

        return $command;
    }

    /** @param array<string, mixed> $data */
    private function encodeData(array $data): string
    {
        try {
            $payload = json_encode([
                self::FORMAT_KEY => $this->version,
                self::DATA_KEY => $data,
            ], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
            $encodedData = $this->payloadData(
                json_decode($payload, true, 512, JSON_THROW_ON_ERROR),
            );
        } catch (JsonException $exception) {
            throw new InvalidCommandPayloadException(
                "Failed to serialize command: {$exception->getMessage()}",
                previous: $exception,
            );
        }

        if (!JsonValues::equivalent($data, $encodedData)) {
            throw new InvalidCommandPayloadException(
                'JSON encoding changed command state; configure PHP for lossless JSON float serialization or use a custom serializer.',
            );
        }

        return $payload;
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @return array<string, mixed>
     */
    private function extractConstructorData(ReflectionClass $reflection, object $command): array
    {
        $parameters = $this->constructorParameters($reflection);
        $properties = $this->assertSupportedProperties($reflection, $parameters);
        $this->assertNoDynamicProperties($command, $properties, $reflection->getName());
        $this->assertNoReferencedProperties($command);
        $data = [];

        foreach ($properties as $name => $property) {
            if (!$property->isInitialized($command)) {
                throw new InvalidCommandPayloadException("Command property '{$name}' is not initialized.");
            }

            try {
                $value = $property->getValue($command);
            } catch (Throwable $exception) {
                throw new InvalidCommandPayloadException(
                    "Cannot read command property '{$name}': {$exception->getMessage()}",
                    previous: $exception,
                );
            }

            $this->assertParameterType($value, $parameters[$name], $reflection->getName());
            if (isset($this->objectFields[$name])) {
                if (!is_object($value)) {
                    throw new InvalidCommandPayloadException("Command field '{$name}' must be an object.");
                }
                $value = $this->objectFields[$name]->encode($value);
            }
            JsonValues::assertSupported($value, $name);
            $data[$name] = $value;
        }

        return $data;
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @return array<string, ReflectionParameter>
     */
    private function constructorParameters(ReflectionClass $reflection): array
    {
        if (!$reflection->isInstantiable()) {
            throw new InvalidCommandPayloadException("Command class '{$reflection->getName()}' must be instantiable.");
        }

        $constructor = $reflection->getConstructor();
        if ($constructor === null) {
            return [];
        }

        $parameters = [];
        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->isVariadic() || $parameter->isPassedByReference()) {
                throw new InvalidCommandPayloadException(sprintf(
                    'Default JSON serialization does not support variadic or by-reference constructor parameter "%s" on %s.',
                    $parameter->getName(),
                    $reflection->getName(),
                ));
            }

            $this->assertSupportedParameterType($parameter, $reflection);
            $parameters[$parameter->getName()] = $parameter;
        }

        return $parameters;
    }

    /** @param ReflectionClass<object> $reflection */
    private function assertSupportedParameterType(
        ReflectionParameter $parameter,
        ReflectionClass $reflection,
    ): void {
        $type = $parameter->getType();

        if ($type === null || !self::containsExecutableType($type)) {
            return;
        }

        throw new InvalidCommandPayloadException(sprintf(
            'Default JSON serialization does not support executable callable constructor parameter "%s" on %s; configure a trusted custom serializer.',
            $parameter->getName(),
            $reflection->getName(),
        ));
    }

    private static function containsExecutableType(ReflectionType $type): bool
    {
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $member) {
                if (self::containsExecutableType($member)) {
                    return true;
                }
            }

            return false;
        }

        if (!$type instanceof ReflectionNamedType) {
            return false;
        }

        if ($type->isBuiltin()) {
            return $type->getName() === 'callable';
        }

        return is_a($type->getName(), Closure::class, true);
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @param array<string, ReflectionParameter> $parameters
     * @return array<string, ReflectionProperty>
     */
    private function assertSupportedProperties(ReflectionClass $reflection, array $parameters): array
    {
        for ($class = $reflection; $class !== false; $class = $class->getParentClass()) {
            if ($class->isInternal() && $class->getName() !== \stdClass::class) {
                throw new InvalidCommandPayloadException(sprintf(
                    'Default JSON serialization does not support internal class "%s" on %s; configure a custom serializer.',
                    $class->getName(),
                    $reflection->getName(),
                ));
            }
        }

        $this->assertNoInheritedPrivateProperties($reflection);
        $properties = [];

        foreach ($reflection->getProperties() as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $name = $property->getName();
            if (!array_key_exists($name, $parameters)) {
                throw new InvalidCommandPayloadException(sprintf(
                    'Command property "%s::$%s" is not represented by a constructor parameter.',
                    $reflection->getName(),
                    $name,
                ));
            }

            if (!$property->isPublic()) {
                throw new InvalidCommandPayloadException(sprintf(
                    'Default JSON serialization requires constructor-backed property "%s::$%s" to be public.',
                    $reflection->getName(),
                    $name,
                ));
            }

            if ($property->isVirtual() || $property->getHooks() !== []) {
                throw new InvalidCommandPayloadException(sprintf(
                    'Default JSON serialization does not support hooked or virtual property "%s::$%s".',
                    $reflection->getName(),
                    $name,
                ));
            }

            $properties[$name] = $property;
        }

        foreach (array_keys($parameters) as $name) {
            if (!isset($properties[$name])) {
                throw new InvalidCommandPayloadException(sprintf(
                    'Constructor parameter "%s::$%s" must have a matching public stored property for default JSON serialization.',
                    $reflection->getName(),
                    $name,
                ));
            }
        }

        foreach (array_keys($this->objectFields) as $name) {
            if (!isset($properties[$name])) {
                throw new InvalidCommandPayloadException("Object field '{$name}' must be a constructor-backed property.");
            }
        }

        return $properties;
    }

    /** @param ReflectionClass<object> $reflection */
    private function assertNoInheritedPrivateProperties(ReflectionClass $reflection): void
    {
        $ancestor = $reflection->getParentClass();

        while ($ancestor !== false) {
            foreach ($ancestor->getProperties(ReflectionProperty::IS_PRIVATE) as $property) {
                if ($property->isStatic()
                    || $property->getDeclaringClass()->getName() !== $ancestor->getName()
                ) {
                    continue;
                }

                throw new InvalidCommandPayloadException(sprintf(
                    'Default JSON serialization does not support inherited private property "%s::$%s" on %s; configure a custom serializer.',
                    $ancestor->getName(),
                    $property->getName(),
                    $reflection->getName(),
                ));
            }

            $ancestor = $ancestor->getParentClass();
        }
    }

    /** @param array<string, ReflectionProperty> $properties */
    private function assertNoDynamicProperties(
        object $command,
        array $properties,
        string $commandClass,
    ): void {
        $dynamic = array_values(array_diff(
            array_keys(get_object_vars($command)),
            array_keys($properties),
        ));

        if ($dynamic === []) {
            return;
        }

        throw new InvalidCommandPayloadException(sprintf(
            'Command %s contains unsupported dynamic property(s): %s.',
            $commandClass,
            implode(', ', $dynamic),
        ));
    }

    private function assertNoReferencedProperties(object $command): void
    {
        $values = get_object_vars($command);
        foreach ($values as $name => $_) {
            if (\ReflectionReference::fromArrayElement($values, $name) !== null) {
                throw new InvalidCommandPayloadException(sprintf(
                    'Command field "%s" contains a PHP reference; configure a custom serializer.',
                    $name,
                ));
            }
        }
    }

    /**
     * @param array<string, mixed> $expectedState
     * @param array<string, ReflectionProperty> $properties
     */
    private function assertRoundTripState(
        object $command,
        array $expectedState,
        array $properties,
        string $commandClass,
    ): void {
        $this->assertNoReferencedProperties($command);
        foreach ($expectedState as $name => $expected) {
            $property = $properties[$name];

            if (!$property->isInitialized($command)) {
                throw new InvalidCommandPayloadException(sprintf(
                    'Restored command %s left constructor-backed field "%s" uninitialized.',
                    $commandClass,
                    $name,
                ));
            }

            try {
                $actual = $property->getValue($command);
            } catch (Throwable $exception) {
                throw new InvalidCommandPayloadException(
                    sprintf('Cannot read restored command field "%s": %s', $name, $exception->getMessage()),
                    previous: $exception,
                );
            }

            if (is_array($actual)) {
                JsonValues::assertSupported($actual, $name);
            }

            if (!JsonValues::equivalent($expected, $actual)) {
                throw new InvalidCommandPayloadException(sprintf(
                    'Restored command %s changed constructor-backed field "%s" during reconstruction.',
                    $commandClass,
                    $name,
                ));
            }
        }
    }

    /** @return array<string, mixed> */
    private function payloadData(mixed $decoded): array
    {
        $decoded = $this->jsonObject($decoded, 'Invalid payload: expected a JSON object.');

        if (!array_key_exists(self::FORMAT_KEY, $decoded)) {
            throw new InvalidCommandPayloadException('Command payload must use the versioned envelope.');
        }

        $version = $decoded[self::FORMAT_KEY];
        if ($version !== $this->version) {
            throw new InvalidCommandPayloadException(sprintf(
                'Unsupported command payload version "%s".',
                is_scalar($version) ? (string) $version : get_debug_type($version),
            ));
        }

        if (count($decoded) !== 2 || !array_key_exists(self::DATA_KEY, $decoded)) {
            throw new InvalidCommandPayloadException('Invalid versioned command payload envelope.');
        }

        return $this->jsonObject(
            $decoded[self::DATA_KEY],
            'Invalid versioned command payload envelope.',
        );
    }

    /** @return array<string, mixed> */
    private function jsonObject(mixed $value, string $error): array
    {
        if (!is_array($value)) {
            throw new InvalidCommandPayloadException($error);
        }

        $object = [];
        foreach ($value as $key => $item) {
            if (!is_string($key)) {
                throw new InvalidCommandPayloadException($error);
            }

            $object[$key] = $item;
        }

        return $object;
    }

    private function assertParameterType(mixed $value, ReflectionParameter $parameter, string $commandClass): void
    {
        $type = $parameter->getType();

        if ($type === null || $this->matchesType($value, $type)) {
            return;
        }

        throw new InvalidCommandPayloadException(sprintf(
            'Payload field "%s" for %s must match %s; %s given.',
            $parameter->getName(),
            $commandClass,
            (string) $type,
            get_debug_type($value),
        ));
    }

    private function matchesType(mixed $value, ReflectionType $type): bool
    {
        if ($value === null && $type->allowsNull()) {
            return true;
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($this->matchesType($value, $member)) {
                    return true;
                }
            }

            return false;
        }

        if ($type instanceof ReflectionIntersectionType) {
            foreach ($type->getTypes() as $member) {
                if (!$this->matchesType($value, $member)) {
                    return false;
                }
            }

            return true;
        }

        assert($type instanceof ReflectionNamedType);

        return match ($type->getName()) {
            'mixed' => true,
            'null' => $value === null,
            'bool' => is_bool($value),
            'true' => $value === true,
            'false' => $value === false,
            'int' => is_int($value),
            'float' => is_float($value),
            'string' => is_string($value),
            'array' => is_array($value),
            'iterable' => is_iterable($value),
            'object' => is_object($value),
            'callable' => false,
            default => is_object($value) && is_a($value, $type->getName()),
        };
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @param list<mixed> $arguments
     */
    private function instantiate(ReflectionClass $reflection, array $arguments): object
    {
        try {
            return $reflection->newInstanceArgs($arguments);
        } catch (Throwable $exception) {
            throw new InvalidCommandPayloadException(sprintf(
                'Failed to instantiate command %s: %s',
                $reflection->getName(),
                $exception->getMessage(),
            ), previous: $exception);
        }
    }
}
