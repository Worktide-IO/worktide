<?php

declare(strict_types=1);

namespace App\ApiPlatform\Metadata;

use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;

/**
 * Keeps boolean fields like `isArchived` under their own name in API output.
 *
 * Entities store flags as `private bool $isArchived` with the accessors
 * `isArchived()` / `setIsArchived()`. Since Symfony 8.2, PropertyInfo only
 * counts `isArchived()` as the reader of `isArchived` when getter-setter
 * extraction is on, which API Platform does not request. It then reports
 * `isArchived` as write-only and derives a second, read-only property
 * `archived` from the method. Responses said `"archived": true` while
 * requests still had to send `"isArchived"`, and every SPA check of
 * `row.isArchived` read `undefined` (archived badges never showed, a toggle
 * built on `!row.isArchived` could only ever archive).
 *
 * This restores the one-name contract:
 *  - `isX` is readable when the class has a public `isX()` without required
 *    arguments (the serializer's property accessor reads it that way);
 *  - the derived `x` is hidden when the class also has a real property
 *    `isX` — it is the same value under a second name.
 *
 * Explicit `#[ApiProperty(readable: …)]` settings are left alone.
 */
#[AsDecorator(decorates: 'api_platform.metadata.property.metadata_factory', priority: -10)]
final class IsPrefixedPropertyMetadataFactory implements PropertyMetadataFactoryInterface
{
    public function __construct(#[AutowireDecorated] private readonly PropertyMetadataFactoryInterface $inner) {}

    public function create(string $resourceClass, string $property, array $options = []): ApiProperty
    {
        $metadata = $this->inner->create($resourceClass, $property, $options);
        if (!class_exists($resourceClass)) {
            return $metadata;
        }

        if (preg_match('/^is[A-Z]/', $property) === 1) {
            if ($metadata->isReadable() !== true && $this->hasReader($resourceClass, $property) && property_exists($resourceClass, $property)) {
                return $metadata->withReadable(true);
            }

            return $metadata;
        }

        $prefixed = 'is' . ucfirst($property);
        if (!property_exists($resourceClass, $property)
            && property_exists($resourceClass, $prefixed)
            && $this->hasReader($resourceClass, $prefixed)
        ) {
            return $metadata->withReadable(false)->withWritable(false);
        }

        return $metadata;
    }

    private function hasReader(string $class, string $method): bool
    {
        if (!method_exists($class, $method)) {
            return false;
        }
        $reflection = new \ReflectionMethod($class, $method);

        return $reflection->isPublic() && !$reflection->isStatic() && $reflection->getNumberOfRequiredParameters() === 0;
    }
}
