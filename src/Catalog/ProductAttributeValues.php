<?php

declare(strict_types=1);

namespace App\Catalog;

use App\Entity\Enum\ProductAttributeInputType as Type;
use App\Entity\Product;
use App\Entity\ProductAttribute;
use App\Entity\ProductAttributeOption;
use App\Entity\User;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Reads and writes the attribute values of one product (erp-plan 2.7).
 *
 * Values travel in an "API form" that is the same for reading, writing and
 * the history, so a value read or taken from the history can be sent back
 * unchanged:
 *
 *   text, textarea   string
 *   number           int
 *   decimal          string ("12.5")
 *   boolean          bool
 *   date             "YYYY-MM-DD"
 *   select           option IRI
 *   multiselect      list of option IRIs, in order
 *
 * null removes the value. A value exists per channel ('' = default) and,
 * for translatable text, per locale ('' = default).
 */
final class ProductAttributeValues
{
    public const string OPTION_IRI = '/v1/product_attribute_options/';

    private const int INT_MAX = 2147483647;
    private const int VARCHAR_MAX = 255;
    private const int TEXT_MAX = 65535;

    public function __construct(private readonly EntityManagerInterface $em) {}

    /**
     * Stored values of the product, grouped per attribute × channel × locale.
     *
     * @return list<array{attribute: ProductAttribute, channel: string, locale: string, value: mixed}>
     */
    public function read(Product $product): array
    {
        $conn = $this->conn();
        $p = ['p' => $product->getId()->toBinary()];
        $t = ['p' => ParameterType::BINARY];
        $raw = [];

        foreach (['product_values_varchar', 'product_values_text', 'product_values_int', 'product_values_decimal', 'product_values_datetime'] as $table) {
            foreach ($conn->fetchAllAssociative("SELECT attribute_id, channel, locale, value FROM {$table} WHERE product_id = :p", $p, $t) as $row) {
                $raw[] = ['table' => $table] + $row;
            }
        }
        $options = [];
        foreach ($conn->fetchAllAssociative('SELECT attribute_id, channel, option_id FROM product_values_option WHERE product_id = :p ORDER BY position, id', $p, $t) as $row) {
            $options[$row['attribute_id'] . '|' . $row['channel']][] = $row;
        }

        $attributeIds = array_unique(array_merge(
            array_column($raw, 'attribute_id'),
            array_map(static fn (array $rows) => $rows[0]['attribute_id'], array_values($options)),
        ));
        $attributes = $this->attributesById($attributeIds);

        $out = [];
        foreach ($raw as $row) {
            $attribute = $attributes[$row['attribute_id']] ?? null;
            if ($attribute === null) {
                continue;
            }
            $out[] = [
                'attribute' => $attribute,
                'channel' => $row['channel'],
                'locale' => $row['locale'],
                'value' => $this->fromStorage($attribute, $row['table'], $row['value']),
            ];
        }
        foreach ($options as $rows) {
            $attribute = $attributes[$rows[0]['attribute_id']] ?? null;
            if ($attribute === null) {
                continue;
            }
            $iris = array_map(static fn (array $r) => self::OPTION_IRI . Uuid::fromBinary($r['option_id'])->toRfc4122(), $rows);
            $out[] = [
                'attribute' => $attribute,
                'channel' => $rows[0]['channel'],
                'locale' => '',
                'value' => $attribute->getInputType() === Type::Multiselect ? $iris : $iris[0],
            ];
        }

        usort($out, static fn (array $a, array $b) => [$a['attribute']->getPosition(), $a['attribute']->getCode(), $a['channel'], $a['locale']]
            <=> [$b['attribute']->getPosition(), $b['attribute']->getCode(), $b['channel'], $b['locale']]);

        return $out;
    }

    /**
     * Checks a value from a client and returns it in canonical API form
     * (null = remove). $current is the stored value, so an option that was
     * archived meanwhile may stay selected but not be newly chosen.
     *
     * @throws AttributeValueException
     */
    public function normalize(ProductAttribute $attribute, mixed $value, mixed $current = null): mixed
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }

        return match ($attribute->getInputType()) {
            Type::Text => $this->text($value, self::VARCHAR_MAX, 'The text is longer than {{ max }} characters. Use a multi-line text attribute for longer text.'),
            Type::Textarea => $this->text($value, self::TEXT_MAX, 'The text is longer than {{ max }} characters.'),
            Type::Number => $this->integer($value),
            Type::Decimal => $this->decimal($value),
            Type::Boolean => $this->boolean($value),
            Type::Date => $this->date($value),
            Type::Select => $this->option($attribute, \is_array($value) && \count($value) === 1 ? $value[0] : $value, (array) $current),
            Type::Multiselect => $this->options($attribute, $value, (array) $current),
        };
    }

    /**
     * Stores the given changes (already normalized) and records each real
     * change in the history. Runs in one transaction.
     *
     * @param list<array{attribute: ProductAttribute, channel: string, locale: string, value: mixed}> $changes
     * @return int number of values that actually changed
     */
    public function write(Product $product, array $changes, ?User $user): int
    {
        $current = [];
        foreach ($this->read($product) as $entry) {
            $current[$this->key($entry['attribute'], $entry['channel'], $entry['locale'])] = $entry['value'];
        }

        $conn = $this->conn();

        return (int) $conn->transactional(function (Connection $conn) use ($product, $changes, $user, $current): int {
            $changed = 0;
            foreach ($changes as $change) {
                $attribute = $change['attribute'];
                $key = $this->key($attribute, $change['channel'], $change['locale']);
                $old = $current[$key] ?? null;
                if ($old === $change['value']) {
                    continue;
                }
                $this->store($conn, $product, $attribute, $change['channel'], $change['locale'], $change['value']);
                $this->recordHistory($conn, $product, $attribute, $change['channel'], $change['locale'], $old, $change['value'], $user);
                $current[$key] = $change['value'];
                ++$changed;
            }

            return $changed;
        });
    }

    /**
     * Newest first.
     *
     * @return list<array{attributeCode: string, channel: string, locale: string, oldValue: mixed, newValue: mixed, user: ?string, createdAt: string}>
     */
    public function history(Product $product, ?string $attributeCode = null, int $limit = 100): array
    {
        $sql = 'SELECT h.attribute_code, h.channel, h.locale, h.old_value, h.new_value, h.created_at, u.first_name, u.last_name, u.email
                  FROM product_value_history h LEFT JOIN users u ON u.id = h.user_id
                 WHERE h.product_id = :p';
        $params = ['p' => $product->getId()->toBinary()];
        $types = ['p' => ParameterType::BINARY];
        if ($attributeCode !== null) {
            $sql .= ' AND h.attribute_code = :c';
            $params['c'] = $attributeCode;
        }
        $sql .= ' ORDER BY h.id DESC LIMIT ' . max(1, min(500, $limit));

        return array_map(static function (array $r): array {
            $name = trim(($r['first_name'] ?? '') . ' ' . ($r['last_name'] ?? ''));

            return [
                'attributeCode' => $r['attribute_code'],
                'channel' => $r['channel'],
                'locale' => $r['locale'],
                'oldValue' => $r['old_value'] === null ? null : json_decode($r['old_value'], true),
                'newValue' => $r['new_value'] === null ? null : json_decode($r['new_value'], true),
                'user' => $name !== '' ? $name : ($r['email'] ?? null),
                'createdAt' => (new \DateTimeImmutable($r['created_at']))->format(\DATE_ATOM),
            ];
        }, $this->conn()->fetchAllAssociative($sql, $params, $types));
    }

    // --- storage ------------------------------------------------------------------

    private function store(Connection $conn, Product $product, ProductAttribute $attribute, string $channel, string $locale, mixed $value): void
    {
        $base = [
            'w' => $product->getWorkspace()->getId()->toBinary(),
            'p' => $product->getId()->toBinary(),
            'a' => $attribute->getId()->toBinary(),
            'c' => $channel,
        ];
        $baseTypes = ['w' => ParameterType::BINARY, 'p' => ParameterType::BINARY, 'a' => ParameterType::BINARY];
        $type = $attribute->getInputType();
        $table = $type->backendTable();

        if ($type->hasOptions()) {
            $conn->executeStatement('DELETE FROM product_values_option WHERE product_id = :p AND attribute_id = :a AND channel = :c', $base, $baseTypes);
            foreach (array_values((array) $value) as $position => $iri) {
                $conn->executeStatement(
                    'INSERT INTO product_values_option (workspace_id, product_id, attribute_id, channel, option_id, position) VALUES (:w, :p, :a, :c, :o, :pos)',
                    $base + ['o' => Uuid::fromString(substr((string) $iri, \strlen(self::OPTION_IRI)))->toBinary(), 'pos' => $position],
                    $baseTypes + ['o' => ParameterType::BINARY, 'pos' => ParameterType::INTEGER],
                );
            }

            return;
        }

        $params = $base + ['l' => $locale];
        if ($value === null) {
            $conn->executeStatement("DELETE FROM {$table} WHERE product_id = :p AND attribute_id = :a AND channel = :c AND locale = :l", $params, $baseTypes);

            return;
        }
        $stored = match ($type) {
            Type::Boolean => $value ? 1 : 0,
            Type::Date => $value . ' 00:00:00',
            default => $value,
        };
        $conn->executeStatement(
            "INSERT INTO {$table} (workspace_id, product_id, attribute_id, channel, locale, value) VALUES (:w, :p, :a, :c, :l, :v)
             ON DUPLICATE KEY UPDATE value = VALUES(value)",
            $params + ['v' => $stored],
            $baseTypes + ['v' => \is_int($stored) ? ParameterType::INTEGER : ParameterType::STRING],
        );
    }

    private function recordHistory(Connection $conn, Product $product, ProductAttribute $attribute, string $channel, string $locale, mixed $old, mixed $new, ?User $user): void
    {
        $json = static fn (mixed $v): ?string => $v === null ? null : json_encode($v, \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_THROW_ON_ERROR);
        $conn->executeStatement(
            'INSERT INTO product_value_history (workspace_id, product_id, attribute_id, attribute_code, channel, locale, old_value, new_value, user_id, created_at)
             VALUES (:w, :p, :a, :code, :c, :l, :old, :new, :u, :at)',
            [
                'w' => $product->getWorkspace()->getId()->toBinary(),
                'p' => $product->getId()->toBinary(),
                'a' => $attribute->getId()->toBinary(),
                'code' => $attribute->getCode(),
                'c' => $channel,
                'l' => $locale,
                'old' => $json($old),
                'new' => $json($new),
                'u' => $user?->getId()?->toBinary(),
                'at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ],
            ['w' => ParameterType::BINARY, 'p' => ParameterType::BINARY, 'a' => ParameterType::BINARY, 'u' => $user !== null ? ParameterType::BINARY : ParameterType::NULL],
        );
    }

    private function fromStorage(ProductAttribute $attribute, string $table, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($table) {
            'product_values_int' => $attribute->getInputType() === Type::Boolean ? (bool) (int) $value : (int) $value,
            'product_values_decimal' => (string) BigDecimal::of((string) $value)->strippedOfTrailingZeros(),
            'product_values_datetime' => substr((string) $value, 0, 10),
            default => (string) $value,
        };
    }

    // --- normalizing ----------------------------------------------------------------

    private function text(mixed $value, int $max, string $tooLong): ?string
    {
        if (!\is_string($value) && !\is_int($value) && !\is_float($value)) {
            throw new AttributeValueException('Enter text.');
        }
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        if (mb_strlen($text) > $max) {
            throw new AttributeValueException($tooLong, ['{{ max }}' => (string) $max]);
        }

        return $text;
    }

    private function integer(mixed $value): int
    {
        if (\is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value) === 1) {
            $value = (int) trim($value);
        }
        if (!\is_int($value) || abs($value) > self::INT_MAX) {
            throw new AttributeValueException('Enter a whole number.');
        }

        return $value;
    }

    private function decimal(mixed $value): string
    {
        if (\is_string($value)) {
            $value = str_replace(',', '.', trim($value));
        }
        if (!\is_string($value) && !\is_int($value) && !\is_float($value)) {
            throw new AttributeValueException('Enter a number.');
        }
        try {
            $number = BigDecimal::of(\is_float($value) ? var_export($value, true) : (string) $value);
        } catch (MathException) {
            throw new AttributeValueException('Enter a number.');
        }
        if ($number->strippedOfTrailingZeros()->getScale() > 6 || $number->abs()->isGreaterThanOrEqualTo('100000000000000')) {
            throw new AttributeValueException('Use at most 14 digits before and 6 after the decimal point.');
        }

        return (string) $number->strippedOfTrailingZeros();
    }

    private function boolean(mixed $value): bool
    {
        return match (true) {
            \is_bool($value) => $value,
            $value === 1, $value === '1', $value === 'true' => true,
            $value === 0, $value === '0', $value === 'false' => false,
            default => throw new AttributeValueException('Choose yes or no.'),
        };
    }

    private function date(mixed $value): string
    {
        $date = \is_string($value) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $value) : false;
        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new AttributeValueException('Enter a date like 2027-01-31.');
        }

        return $value;
    }

    /** @param list<mixed> $current */
    private function option(ProductAttribute $attribute, mixed $value, array $current): string
    {
        if (!\is_string($value)) {
            throw new AttributeValueException('Choose one of the options.');
        }
        $option = $this->findOption($value);
        if ($option === null || $option->getAttribute() !== $attribute) {
            throw new AttributeValueException('This option does not belong to the attribute.');
        }
        $iri = self::OPTION_IRI . $option->getId()->toRfc4122();
        if ($option->isArchived() && !\in_array($iri, $current, true)) {
            throw new AttributeValueException('The option "{{ option }}" is archived.', ['{{ option }}' => $option->getName()]);
        }

        return $iri;
    }

    /**
     * @param list<mixed> $current
     * @return list<string>|null
     */
    private function options(ProductAttribute $attribute, mixed $value, array $current): ?array
    {
        if (!\is_array($value) || !array_is_list($value)) {
            throw new AttributeValueException('Choose one or more of the options.');
        }
        $iris = [];
        foreach ($value as $item) {
            $iris[] = $this->option($attribute, $item, $current);
        }
        $iris = array_values(array_unique($iris));

        return $iris === [] ? null : $iris;
    }

    private function findOption(string $ref): ?ProductAttributeOption
    {
        $id = str_contains($ref, '/') ? basename($ref) : $ref;
        if (!Uuid::isValid($id)) {
            return null;
        }

        return $this->em->find(ProductAttributeOption::class, Uuid::fromString($id));
    }

    // --- helpers ---------------------------------------------------------------------

    /**
     * @param list<string> $binaryIds
     * @return array<string, ProductAttribute> keyed by binary id
     */
    private function attributesById(array $binaryIds): array
    {
        if ($binaryIds === []) {
            return [];
        }
        $uuids = array_map(static fn (string $b) => Uuid::fromBinary($b), array_values($binaryIds));
        $out = [];
        foreach ($this->em->getRepository(ProductAttribute::class)->findBy(['id' => $uuids]) as $attribute) {
            $out[$attribute->getId()->toBinary()] = $attribute;
        }

        return $out;
    }

    private function key(ProductAttribute $attribute, string $channel, string $locale): string
    {
        return $attribute->getId()->toRfc4122() . '|' . $channel . '|' . $locale;
    }

    private function conn(): Connection
    {
        return $this->em->getConnection();
    }
}
