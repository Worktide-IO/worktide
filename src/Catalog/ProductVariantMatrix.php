<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Entity\DomainEventLog;
use App\Entity\Product;
use App\Entity\ProductAttribute;
use App\Entity\ProductAttributeOption;
use App\Entity\User;
use App\Erp\Sales\DocumentRuleException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\String\Slugger\AsciiSlugger;

/**
 * Variant matrix (erp-plan 2.7, E5a): from the variant axes of a parent
 * product and the options chosen per axis, create one variant per
 * combination that does not exist yet. Existing variants are kept as they
 * are, so the matrix can grow later (a new size) without touching stock or
 * prices already maintained on the variants.
 *
 * A variant starts with the parent's set, type, unit, tax code and currency,
 * a name and SKU that carry the option names, and no price of its own — it
 * takes the parent's until one is set.
 */
final class ProductVariantMatrix
{
    public const int MAX_COMBINATIONS = 200;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly ProductAttributeValues $values,
    ) {}

    /**
     * @param list<array{attribute: ProductAttribute, options: list<ProductAttributeOption>}> $axes
     *
     * @return array{created: list<Product>, existing: int}
     *
     * @throws DocumentRuleException
     */
    public function generate(Product $parent, array $axes, User $by): array
    {
        if ($parent->isVariant()) {
            throw new DocumentRuleException('A variant cannot have variants of its own.');
        }
        if ($axes === []) {
            throw new DocumentRuleException('Choose at least one variant axis with options.');
        }
        $seen = [];
        foreach ($axes as $axis) {
            $a = $axis['attribute'];
            if ($a->getWorkspace() !== $parent->getWorkspace() || !$a->isVariantAxis() || $a->isArchived()) {
                throw new DocumentRuleException('"{{ attribute }}" is not a variant axis.', ['{{ attribute }}' => $a->getName()]);
            }
            if (isset($seen[$a->getCode()])) {
                throw new DocumentRuleException('"{{ attribute }}" is listed twice.', ['{{ attribute }}' => $a->getName()]);
            }
            $seen[$a->getCode()] = true;
            if ($axis['options'] === []) {
                throw new DocumentRuleException('Choose at least one option for "{{ attribute }}".', ['{{ attribute }}' => $a->getName()]);
            }
            foreach ($axis['options'] as $o) {
                if ($o->getAttribute() !== $a || $o->isArchived()) {
                    throw new DocumentRuleException('"{{ option }}" is no active option of "{{ attribute }}".', ['{{ option }}' => $o->getName(), '{{ attribute }}' => $a->getName()]);
                }
            }
        }
        usort($axes, static fn (array $x, array $y) => [$x['attribute']->getPosition(), $x['attribute']->getCode()] <=> [$y['attribute']->getPosition(), $y['attribute']->getCode()]);

        $combinations = [[]];
        foreach ($axes as $axis) {
            $next = [];
            foreach ($combinations as $combo) {
                foreach ($axis['options'] as $o) {
                    $next[] = [...$combo, $o];
                }
            }
            $combinations = $next;
            if (\count($combinations) > self::MAX_COMBINATIONS) {
                throw new DocumentRuleException('That would be more than {{ max }} variants; choose fewer options.', ['{{ max }}' => (string) self::MAX_COMBINATIONS]);
            }
        }

        // What the live variants already cover, as "attributeCode=optionIri" keys.
        $existing = [];
        foreach ($this->variants($parent) as $variant) {
            $existing[] = $this->signature($variant, array_keys($seen));
        }

        $created = [];
        $kept = 0;
        foreach ($combinations as $combo) {
            $signature = [];
            foreach ($combo as $o) {
                $signature[$o->getAttribute()->getCode()] = ProductAttributeValues::OPTION_IRI . $o->getId()->toRfc4122();
            }
            ksort($signature);
            if (\in_array($signature, $existing, true)) {
                ++$kept;
                continue;
            }
            $created[] = $this->create($parent, $combo, $by);
        }

        if ($created !== []) {
            $this->em->persist(new DomainEventLog('product.variants_created', 'Product', $parent->getId(), $parent->getWorkspace(), $by, [
                'count' => \count($created),
                'axes' => array_keys($seen),
            ]));
            $this->em->flush();
        }

        return ['created' => $created, 'existing' => $kept];
    }

    /** @return list<Product> live variants, by name */
    public function variants(Product $parent): array
    {
        return $this->em->createQuery('SELECT p FROM App\Entity\Product p WHERE p.variantParent = :parent AND p.deletedAt IS NULL ORDER BY p.position ASC, p.name ASC')
            ->setParameter('parent', $parent)->getResult();
    }

    /**
     * @param list<string> $codes axis codes of this run
     *
     * @return array<string, string>
     */
    private function signature(Product $variant, array $codes): array
    {
        $out = [];
        foreach ($this->values->read($variant) as $entry) {
            if ($entry['channel'] === '' && \in_array($entry['attribute']->getCode(), $codes, true) && \is_string($entry['value'])) {
                $out[$entry['attribute']->getCode()] = $entry['value'];
            }
        }
        ksort($out);

        return $out;
    }

    /** @param list<ProductAttributeOption> $combo */
    private function create(Product $parent, array $combo, User $by): Product
    {
        $names = array_map(static fn (ProductAttributeOption $o) => $o->getName(), $combo);
        $slugger = new AsciiSlugger();
        $suffix = strtolower((string) $slugger->slug(implode('-', $names)));

        $variant = (new Product())
            ->setName(mb_substr($parent->getName() . ' – ' . implode(' / ', $names), 0, 160))
            ->setSlug($this->freeSlug($parent, $suffix))
            ->setType($parent->getType())
            ->setStatus($parent->getStatus())
            ->setCurrency($parent->getCurrency())
            ->setUnit($parent->getUnit())
            ->setTaxCode($parent->getTaxCode())
            ->setAttributeSet($parent->getAttributeSet())
            ->setVariantParent($parent);
        $variant->setWorkspace($parent->getWorkspace());
        $variant->setCreatedByUser($by);
        if ($parent->getSku() !== null) {
            $variant->setSku(mb_substr($parent->getSku() . '-' . implode('-', array_map(static fn (string $n) => strtoupper((string) $slugger->slug($n, '')), $names)), 0, 64));
        }
        $this->em->persist($variant);
        $this->em->flush();

        $this->values->write($variant, array_map(static fn (ProductAttributeOption $o) => [
            'attribute' => $o->getAttribute(),
            'channel' => '',
            'locale' => '',
            'value' => ProductAttributeValues::OPTION_IRI . $o->getId()->toRfc4122(),
        ], $combo), $by);

        return $variant;
    }

    private function freeSlug(Product $parent, string $suffix): string
    {
        $base = rtrim(substr($parent->getSlug() . '-' . $suffix, 0, 58), '-');
        $slug = $base;
        for ($i = 2; $this->slugTaken($parent, $slug); ++$i) {
            $slug = $base . '-' . $i;
        }

        return $slug;
    }

    private function slugTaken(Product $parent, string $slug): bool
    {
        // Soft-deleted rows keep their slug (unique index), so they count too.
        $conn = $this->em->getConnection();

        return (bool) $conn->fetchOne('SELECT 1 FROM products WHERE workspace_id = ? AND slug = ?', [$parent->getWorkspace()->getId()->toBinary(), $slug]);
    }
}
