<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Entity\Enum\ProductAttributeInputType as Type;
use App\Entity\Product;
use App\Entity\ProductAttribute;
use App\Entity\ProductAttributeGroup;
use App\Entity\ProductAttributeGroupItem;
use App\Entity\ProductAttributeSet;
use App\Entity\Workspace;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Moves free key → value attributes (the old `Product.attributes` JSON map,
 * and what catalogue imports deliver) into the typed attribute model.
 *
 * - A key becomes an attribute whose code is derived from the key
 *   ("Hersteller" → `hersteller`); the key stays its label. New attributes
 *   are text, filterable (the JSON keys powered the facets), and placed in
 *   the set "Standard", group "Allgemein".
 * - An existing attribute with that code is reused, whatever its type; a
 *   value its type rejects is reported and skipped, never forced.
 * - Text longer than a single-line attribute takes goes to `<code>_long`
 *   (multi-line) instead of being cut.
 * - The product gets the set "Standard" if it has none.
 *
 * Idempotent: an unchanged value is not written again. The JSON column is
 * not touched, so nothing is lost if a run is repeated or aborted.
 */
final class JsonAttributeAdopter
{
    public const string DEFAULT_SET = 'Standard';
    public const string DEFAULT_GROUP = 'Allgemein';

    /** @var array<string, array<string, ProductAttribute>> workspace id → code → attribute */
    private array $attributes = [];

    /** @var array<string, array{0: ProductAttributeSet, 1: ProductAttributeGroup}> */
    private array $defaults = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProductAttributeValues $values,
    ) {}

    /**
     * @param array<mixed> $map
     * @return list<string> warnings (skipped keys), empty when everything was taken over
     */
    public function adopt(Product $product, array $map, bool $dryRun = false): array
    {
        $workspace = $product->getWorkspace();
        $warnings = [];
        $changes = [];

        foreach ($map as $key => $raw) {
            $label = trim((string) $key);
            $value = $this->stringify($raw);
            if ($label === '' || $value === null) {
                continue;
            }
            $code = self::code($label);
            $attribute = $this->attribute($workspace, $code, $label, mb_strlen($value) > 255 ? Type::Textarea : Type::Text, $dryRun);
            if ($attribute->getInputType() === Type::Text && mb_strlen($value) > 255) {
                $attribute = $this->attribute($workspace, substr($code, 0, 59) . '_long', $label, Type::Textarea, $dryRun);
            }
            if ($dryRun) {
                continue;
            }
            try {
                $changes[] = [
                    'attribute' => $attribute,
                    'channel' => '',
                    'locale' => '',
                    'value' => $this->values->normalize($attribute, $value),
                ];
            } catch (AttributeValueException $e) {
                $warnings[] = sprintf('%s: "%s" does not fit attribute %s (%s)', $label, mb_strimwidth($value, 0, 40, '…'), $attribute->getCode(), $e->getMessage());
            }
        }

        if (!$dryRun && $changes !== []) {
            if ($product->getAttributeSet() === null) {
                $product->setAttributeSet($this->defaults($workspace)[0]);
            }
            $this->em->flush();
            $this->values->write($product, $changes, null);
        }

        return $warnings;
    }

    /** "Farbe außen" → "farbe_aussen"; same rule as the SPA's code suggestion. */
    public static function code(string $label): string
    {
        $code = mb_strtolower($label);
        $code = strtr($code, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);
        $ascii = \function_exists('iconv') ? iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $code) : false;
        $code = preg_replace('/[^a-z0-9]+/', '_', $ascii !== false ? strtolower($ascii) : $code) ?? '';
        $code = trim(preg_replace('/^[^a-z]+/', '', $code) ?? '', '_');
        $code = substr($code, 0, 64);

        return $code !== '' ? rtrim($code, '_') : 'attr_' . substr(md5($label), 0, 8);
    }

    private function attribute(Workspace $workspace, string $code, string $label, Type $type, bool $dryRun): ProductAttribute
    {
        $wsKey = $workspace->getId()->toRfc4122();
        if (!isset($this->attributes[$wsKey])) {
            $this->attributes[$wsKey] = [];
            foreach ($this->em->getRepository(ProductAttribute::class)->findBy(['workspace' => $workspace]) as $existing) {
                $this->attributes[$wsKey][$existing->getCode()] = $existing;
            }
        }
        if (isset($this->attributes[$wsKey][$code])) {
            return $this->attributes[$wsKey][$code];
        }

        $attribute = (new ProductAttribute())
            ->setCode($code)
            ->setName(mb_substr($label, 0, 120))
            ->setInputType($type)
            ->setIsFilterable($type === Type::Text)
            ->setIsSearchable(true)
            ->setPosition(\count($this->attributes[$wsKey]));
        $attribute->setWorkspace($workspace);
        $this->attributes[$wsKey][$code] = $attribute;
        if ($dryRun) {
            return $attribute;
        }

        $this->em->persist($attribute);
        [, $group] = $this->defaults($workspace);
        $item = (new ProductAttributeGroupItem())->setGroup($group)->setAttribute($attribute)->setPosition($attribute->getPosition());
        $this->em->persist($item);
        $this->em->flush();

        return $attribute;
    }

    /** @return array{0: ProductAttributeSet, 1: ProductAttributeGroup} */
    private function defaults(Workspace $workspace): array
    {
        $wsKey = $workspace->getId()->toRfc4122();
        if (isset($this->defaults[$wsKey])) {
            return $this->defaults[$wsKey];
        }
        $set = $this->em->getRepository(ProductAttributeSet::class)->findOneBy(['workspace' => $workspace, 'name' => self::DEFAULT_SET]);
        if ($set === null) {
            $set = (new ProductAttributeSet())->setName(self::DEFAULT_SET);
            $set->setWorkspace($workspace);
            $this->em->persist($set);
        }
        $group = $set->getId() !== null
            ? $this->em->getRepository(ProductAttributeGroup::class)->findOneBy(['attributeSet' => $set], ['position' => 'ASC'])
            : null;
        if ($group === null) {
            $group = (new ProductAttributeGroup())->setAttributeSet($set)->setName(self::DEFAULT_GROUP);
            $this->em->persist($group);
        }
        $this->em->flush();

        return $this->defaults[$wsKey] = [$set, $group];
    }

    private function stringify(mixed $raw): ?string
    {
        if ($raw === null || $raw === '' || $raw === []) {
            return null;
        }
        if (\is_bool($raw)) {
            return $raw ? 'ja' : 'nein';
        }
        if (\is_scalar($raw)) {
            $text = trim((string) $raw);

            return $text === '' ? null : $text;
        }

        return json_encode($raw, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: null;
    }
}
