<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Catalog\AttributeValueException;
use App\Catalog\ProductAttributeValues;
use App\Entity\Enum\Capability;
use App\Entity\Product;
use App\Entity\ProductAttribute;
use App\Entity\ProductAttributeGroupItem;
use App\Entity\User;
use App\Security\Voter\WorktidePermission;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Attribute values of a product (erp-plan 2.7).
 *
 *   GET   /v1/products/{id}/attribute_values[?includeArchived=1]
 *   PATCH /v1/products/{id}/attribute_values   {"values": [{"attribute": "<iri|code>", "channel": "", "locale": "", "value": …}]}
 *   GET   /v1/products/{id}/attribute_values/history[?attribute=<code>]
 *
 * PATCH only touches the entries it lists; `value: null` removes one. It is
 * all-or-nothing: any invalid entry rejects the request with 422 and a
 * violation per entry (`values[2]`), messages in the user's language.
 *
 * Reading needs workspace membership; writing needs `catalog.manage`
 * (members have it by default — maintaining articles is everyday work,
 * changing the attribute schema is not).
 *
 * A variant also lists its parent's values where it has none of its own,
 * marked `inherited: true` (axis values are never inherited). Writing one
 * gives the variant its own value.
 *
 * Each value says whether its attribute is in the product's set (`inSet`).
 * Values outside the set are kept and shown — nothing is lost when the set
 * changes. Archived attributes are left out unless asked for, and cannot be
 * written.
 */
final class ProductAttributeValuesController
{
    private const string LOCALE_RE = '/^[a-z]{2}(-[A-Z]{2})?$/';
    private const string CHANNEL_RE = '/^[a-z0-9][a-z0-9_-]{0,63}$/';

    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $em,
        private readonly ProductAttributeValues $values,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route(path: '/v1/products/{id}/attribute_values', name: 'api_product_attribute_values_get', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['GET'])]
    public function get(string $id, Request $request): JsonResponse
    {
        $product = $this->product($id);

        return new JsonResponse($this->payload($product, $request->query->getBoolean('includeArchived')));
    }

    #[Route(path: '/v1/products/{id}/attribute_values', name: 'api_product_attribute_values_patch', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['PATCH'])]
    public function patch(string $id, Request $request): JsonResponse
    {
        $product = $this->product($id);
        if (!$this->security->isGranted(Capability::CatalogManage->value, $product->getWorkspace())) {
            throw new AccessDeniedHttpException('Maintaining articles needs the catalogue permission.');
        }

        $body = json_decode($request->getContent() ?: '{}', true);
        $entries = \is_array($body) ? ($body['values'] ?? null) : null;
        if (!\is_array($entries) || !array_is_list($entries)) {
            throw new BadRequestHttpException('"values" must be a list.');
        }

        $current = [];
        foreach ($this->values->read($product) as $entry) {
            $current[$entry['attribute']->getCode() . '|' . $entry['channel'] . '|' . $entry['locale']] = $entry['value'];
        }
        $required = $this->requiredCodes($product);

        $changes = [];
        $violations = [];
        $seen = [];
        foreach ($entries as $i => $entry) {
            $path = "values[{$i}]";
            try {
                if (!\is_array($entry) || !\array_key_exists('value', $entry)) {
                    throw new AttributeValueException('Each entry needs an attribute and a value.');
                }
                $attribute = $this->attribute($product, $entry['attribute'] ?? null);
                $channel = (string) ($entry['channel'] ?? '');
                $locale = (string) ($entry['locale'] ?? '');
                if ($attribute->isArchived()) {
                    throw new AttributeValueException('The attribute "{{ attribute }}" is archived.', ['{{ attribute }}' => $attribute->getName()]);
                }
                if ($channel !== '' && (!$attribute->isChannelScoped() || preg_match(self::CHANNEL_RE, $channel) !== 1)) {
                    throw new AttributeValueException('The attribute "{{ attribute }}" has no value per channel.', ['{{ attribute }}' => $attribute->getName()]);
                }
                if ($locale !== '' && (!$attribute->isTranslatable() || preg_match(self::LOCALE_RE, $locale) !== 1)) {
                    throw new AttributeValueException('The attribute "{{ attribute }}" has no value per language.', ['{{ attribute }}' => $attribute->getName()]);
                }
                $key = $attribute->getCode() . '|' . $channel . '|' . $locale;
                if (isset($seen[$key])) {
                    throw new AttributeValueException('This value is listed twice.');
                }
                $seen[$key] = true;

                $value = $this->values->normalize($attribute, $entry['value'], $current[$key] ?? null);
                if ($value === null && $channel === '' && $locale === '' && isset($required[$attribute->getCode()])) {
                    throw new AttributeValueException('"{{ attribute }}" is required.', ['{{ attribute }}' => $attribute->getName()]);
                }
                $changes[] = ['attribute' => $attribute, 'channel' => $channel, 'locale' => $locale, 'value' => $value];
            } catch (AttributeValueException $e) {
                $violations[] = ['propertyPath' => $path, 'message' => $this->translator->trans($e->getMessage(), $e->parameters, 'validators')];
            }
        }

        if ($violations !== []) {
            return new JsonResponse([
                '@type' => 'ConstraintViolation',
                'title' => 'An error occurred',
                'status' => 422,
                'detail' => implode("\n", array_map(static fn (array $v) => $v['propertyPath'] . ': ' . $v['message'], $violations)),
                'violations' => $violations,
            ], 422);
        }

        $user = $this->security->getUser();
        $this->values->write($product, $changes, $user instanceof User ? $user : null);

        return new JsonResponse($this->payload($product, false));
    }

    #[Route(path: '/v1/products/{id}/attribute_values/history', name: 'api_product_attribute_values_history', requirements: ['id' => '[0-9a-f-]{36}'], methods: ['GET'])]
    public function history(string $id, Request $request): JsonResponse
    {
        $product = $this->product($id);
        $code = $request->query->get('attribute');

        return new JsonResponse(['member' => $this->values->history($product, \is_string($code) && $code !== '' ? $code : null)]);
    }

    /** @return array<string, mixed> */
    private function payload(Product $product, bool $includeArchived): array
    {
        $inSet = array_flip($this->setAttributeIds($product));
        $values = [];
        foreach ($this->values->read($product) as $entry) {
            $attribute = $entry['attribute'];
            if ($attribute->isArchived() && !$includeArchived) {
                continue;
            }
            $values[] = [
                'attribute' => '/v1/product_attributes/' . $attribute->getId()->toRfc4122(),
                'code' => $attribute->getCode(),
                'channel' => $entry['channel'],
                'locale' => $entry['locale'],
                'value' => $entry['value'],
                'inSet' => isset($inSet[$attribute->getId()->toRfc4122()]),
                'inherited' => false,
            ];
        }

        // A variant shows what it takes from its parent, marked, where it has no value of its own.
        $parent = $product->getVariantParent();
        if ($parent !== null) {
            $own = [];
            foreach ($values as $v) {
                $own[$v['code'] . '|' . $v['channel'] . '|' . $v['locale']] = true;
            }
            foreach ($this->values->read($parent) as $entry) {
                $attribute = $entry['attribute'];
                if (($attribute->isArchived() && !$includeArchived) || $attribute->isVariantAxis() || isset($own[$attribute->getCode() . '|' . $entry['channel'] . '|' . $entry['locale']])) {
                    continue;
                }
                $values[] = [
                    'attribute' => '/v1/product_attributes/' . $attribute->getId()->toRfc4122(),
                    'code' => $attribute->getCode(),
                    'channel' => $entry['channel'],
                    'locale' => $entry['locale'],
                    'value' => $entry['value'],
                    'inSet' => isset($inSet[$attribute->getId()->toRfc4122()]),
                    'inherited' => true,
                ];
            }
        }

        $set = $product->getAttributeSet();

        return [
            'attributeSet' => $set !== null ? '/v1/product_attribute_sets/' . $set->getId()->toRfc4122() : null,
            'values' => $values,
        ];
    }

    private function product(string $id): Product
    {
        if (!$this->security->getUser() instanceof User) {
            throw new AccessDeniedHttpException();
        }
        $product = $this->em->find(Product::class, Uuid::fromString($id));
        if ($product === null || $product->isDeleted() || !$this->security->isGranted(WorktidePermission::VIEW, $product->getWorkspace())) {
            throw new NotFoundHttpException('Product not found.');
        }

        return $product;
    }

    /** By IRI, id or code — always within the product's workspace. */
    private function attribute(Product $product, mixed $ref): ProductAttribute
    {
        $attribute = null;
        if (\is_string($ref) && $ref !== '') {
            $id = str_contains($ref, '/') ? basename($ref) : $ref;
            $attribute = Uuid::isValid($id)
                ? $this->em->find(ProductAttribute::class, Uuid::fromString($id))
                : $this->em->getRepository(ProductAttribute::class)->findOneBy(['workspace' => $product->getWorkspace(), 'code' => $ref]);
        }
        if ($attribute === null || $attribute->getWorkspace() !== $product->getWorkspace()) {
            throw new AttributeValueException('Unknown attribute.');
        }

        return $attribute;
    }

    /** @return list<string> attribute ids (RFC 4122) placed in the product's set */
    private function setAttributeIds(Product $product): array
    {
        $set = $product->getAttributeSet();
        if ($set === null) {
            return [];
        }
        $items = $this->em->getRepository(ProductAttributeGroupItem::class)->findBy(['attributeSet' => $set]);

        return array_map(static fn (ProductAttributeGroupItem $i) => $i->getAttribute()->getId()->toRfc4122(), $items);
    }

    /** @return array<string, true> codes of required, active attributes in the set */
    private function requiredCodes(Product $product): array
    {
        $set = $product->getAttributeSet();
        if ($set === null) {
            return [];
        }
        $out = [];
        foreach ($this->em->getRepository(ProductAttributeGroupItem::class)->findBy(['attributeSet' => $set]) as $item) {
            $attribute = $item->getAttribute();
            if ($attribute->isRequired() && !$attribute->isArchived()) {
                $out[$attribute->getCode()] = true;
            }
        }

        return $out;
    }
}
