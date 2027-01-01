<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Entity\ProductAttribute;
use App\Entity\ProductAttributeOption;
use App\Entity\Workspace;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;

/**
 * SQL access to the typed product value tables (erp-plan 2.7).
 *
 * Counting and moving values runs in SQL: the tables can hold millions of
 * rows, and none of these operations needs the rows as objects.
 */
final class ProductValueStore
{
    /** Every value table; option values are the one without a locale. */
    public const array TABLES = [
        'product_values_varchar',
        'product_values_text',
        'product_values_int',
        'product_values_decimal',
        'product_values_datetime',
        'product_values_option',
    ];

    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * Values stored for the attribute, in every table — not only the one its
     * current input type points at, so a value left behind by an earlier type
     * still counts and still blocks deleting.
     */
    public function countForAttribute(ProductAttribute $attribute): int
    {
        $id = $attribute->getId()->toBinary();
        $sum = 0;
        foreach (self::TABLES as $table) {
            $sum += (int) $this->em->getConnection()->fetchOne(
                "SELECT COUNT(*) FROM {$table} WHERE attribute_id = :a",
                ['a' => $id],
                ['a' => ParameterType::BINARY],
            );
        }

        return $sum;
    }

    /** Products that use the option. */
    public function countForOption(ProductAttributeOption $option): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM product_values_option WHERE option_id = :o',
            ['o' => $option->getId()->toBinary()],
            ['o' => ParameterType::BINARY],
        );
    }

    /**
     * Moves every use of $from to $into (same attribute) and returns how many
     * products were affected. A product that already has $into keeps that
     * row; its $from row is dropped, so a multiselect never lists an option
     * twice. Runs in one transaction with the caller's removal of $from.
     */
    public function mergeOption(ProductAttributeOption $from, ProductAttributeOption $into): int
    {
        $conn = $this->em->getConnection();
        $params = ['from' => $from->getId()->toBinary(), 'into' => $into->getId()->toBinary()];
        $types = ['from' => ParameterType::BINARY, 'into' => ParameterType::BINARY];

        $affected = (int) $conn->fetchOne('SELECT COUNT(*) FROM product_values_option WHERE option_id = :from', ['from' => $params['from']], ['from' => ParameterType::BINARY]);

        // Duplicates first: rows whose product × channel already has the target.
        $conn->executeStatement(
            'DELETE f FROM product_values_option f
               JOIN product_values_option t
                 ON t.product_id = f.product_id AND t.attribute_id = f.attribute_id
                AND t.channel = f.channel AND t.option_id = :into
              WHERE f.option_id = :from',
            $params,
            $types,
        );
        $conn->executeStatement('UPDATE product_values_option SET option_id = :into WHERE option_id = :from', $params, $types);

        return $affected;
    }

    /**
     * Removes all values of the given workspaces. Must run before the
     * workspaces themselves are deleted: their cascade reaches the
     * attributes, and the value tables reference those with RESTRICT.
     *
     * @param list<Workspace>|list<string> $workspaces entities or binary ids
     */
    public function purgeWorkspaces(array $workspaces): int
    {
        if ($workspaces === []) {
            return 0;
        }
        $ids = array_map(static fn (Workspace|string $w): string => $w instanceof Workspace ? $w->getId()->toBinary() : $w, $workspaces);
        $deleted = 0;
        foreach (self::TABLES as $table) {
            $deleted += (int) $this->em->getConnection()->executeStatement(
                "DELETE FROM {$table} WHERE workspace_id IN (:ids)",
                ['ids' => $ids],
                ['ids' => ArrayParameterType::BINARY],
            );
        }

        return $deleted;
    }
}
