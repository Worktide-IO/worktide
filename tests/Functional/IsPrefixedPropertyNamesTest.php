<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use ApiPlatform\Metadata\Property\Factory\PropertyMetadataFactoryInterface;
use ApiPlatform\Metadata\Property\Factory\PropertyNameCollectionFactoryInterface;
use ApiPlatform\Metadata\Resource\Factory\ResourceNameCollectionFactoryInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Boolean flags (`private bool $isArchived` + `isArchived()`) must appear in
 * responses as `isArchived` — the name requests use and the SPA reads — and
 * not additionally as `archived`. See IsPrefixedPropertyMetadataFactory.
 */
final class IsPrefixedPropertyNamesTest extends KernelTestCase
{
    public function testEveryIsFlagIsReadableUnderItsOwnName(): void
    {
        self::bootKernel();
        $c = self::getContainer();
        $resources = $c->get(ResourceNameCollectionFactoryInterface::class)->create();
        $names = $c->get(PropertyNameCollectionFactoryInterface::class);
        $metadata = $c->get(PropertyMetadataFactoryInterface::class);

        $checked = 0;
        $broken = [];
        foreach ($resources as $class) {
            $properties = iterator_to_array($names->create($class));
            foreach ($properties as $property) {
                if (preg_match('/^is[A-Z]/', $property) !== 1 || !property_exists($class, $property) || !method_exists($class, $property)) {
                    continue;
                }
                ++$checked;
                if ($metadata->create($class, $property)->isReadable() !== true) {
                    $broken[] = "{$class}::{$property} not readable";
                }
                $derived = lcfirst(substr($property, 2));
                if (\in_array($derived, $properties, true) && !property_exists($class, $derived)
                    && $metadata->create($class, $derived)->isReadable() !== false) {
                    $broken[] = "{$class}::{$derived} exposed next to {$property}";
                }
            }
        }

        self::assertGreaterThan(30, $checked, 'the scan found the flags');
        self::assertSame([], $broken);
    }
}
