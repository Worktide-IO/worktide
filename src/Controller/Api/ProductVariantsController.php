<?php

declare(strict_types=1);

namespace App\Controller\Api;

use App\Catalog\PriceResolver;
use App\Catalog\ProductVariantMatrix;
use App\Entity\Customer;
use App\Entity\Enum\Capability;
use App\Entity\Product;
use App\Entity\ProductAttribute;
use App\Entity\ProductAttributeOption;
use App\Entity\User;
use App\Entity\Workspace;
use App\Erp\Sales\DocumentRuleException;
use App\Security\Voter\WorktidePermission;
use Brick\Math\BigDecimal;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Article master data beyond plain CRUD (E5a).
 *
 * POST /v1/product_variants  {product, axes: [{attribute: <iri|code>, options: [<iri>…]}]}
 *      creates the variants of the matrix that do not exist yet
 * GET  /v1/product_prices?workspace=…&products[]=…&customer=…&currency=EUR&quantity=1&date=Y-m-d
 *      the price, unit and tax code a new document line takes per article
 */
final class ProductVariantsController
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Security $security,
        private readonly ProductVariantMatrix $matrix,
        private readonly PriceResolver $prices,
        private readonly TranslatorInterface $translator,
    ) {}

    #[Route(path: '/v1/product_variants', name: 'api_product_variants_create', methods: ['POST'])]
    public function create(Request $request): JsonResponse
    {
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            throw new AccessDeniedHttpException();
        }
        try {
            $body = $request->toArray();
        } catch (\Throwable) {
            return $this->problem(400, 'The request body is not valid JSON.');
        }
        $parent = $this->product($body['product'] ?? null);
        if (!$this->security->isGranted(Capability::CatalogManage->value, $parent->getWorkspace())) {
            throw new AccessDeniedHttpException('Maintaining articles needs the catalogue permission.');
        }
        $axes = [];
        foreach (\is_array($body['axes'] ?? null) ? $body['axes'] : [] as $axis) {
            $attribute = $this->attribute($parent->getWorkspace(), \is_array($axis) ? ($axis['attribute'] ?? null) : null);
            if ($attribute === null) {
                return $this->problem(422, 'Unknown attribute.');
            }
            $options = [];
            foreach (\is_array($axis['options'] ?? null) ? $axis['options'] : [] as $ref) {
                $id = \is_string($ref) ? basename($ref) : '';
                $option = Uuid::isValid($id) ? $this->em->find(ProductAttributeOption::class, Uuid::fromString($id)) : null;
                if ($option === null || $option->getAttribute()?->getWorkspace() !== $parent->getWorkspace()) {
                    return $this->problem(422, 'Unknown option.');
                }
                $options[$option->getId()->toRfc4122()] = $option;
            }
            $axes[] = ['attribute' => $attribute, 'options' => array_values($options)];
        }
        try {
            $result = $this->matrix->generate($parent, $axes, $user);
        } catch (DocumentRuleException $e) {
            return $this->problem(422, $e->getMessage(), $e->parameters);
        }

        return new JsonResponse([
            'created' => array_map(static fn (Product $p) => [
                '@id' => '/v1/products/' . $p->getId()->toRfc4122(),
                'id' => $p->getId()->toRfc4122(),
                'name' => $p->getName(),
                'sku' => $p->getSku(),
            ], $result['created']),
            'existing' => $result['existing'],
        ], $result['created'] === [] ? 200 : 201);
    }

    #[Route(path: '/v1/product_prices', name: 'api_product_prices', methods: ['GET'])]
    public function prices(Request $request): JsonResponse
    {
        $ws = $this->workspace($request->query->get('workspace'));
        $customer = null;
        $customerRef = $request->query->get('customer');
        if (\is_string($customerRef) && $customerRef !== '') {
            $id = basename($customerRef);
            $customer = Uuid::isValid($id) ? $this->em->find(Customer::class, Uuid::fromString($id)) : null;
            if ($customer === null || $customer->getWorkspace() !== $ws) {
                return $this->problem(422, 'Unknown customer.');
            }
        }
        $quantity = (string) $request->query->get('quantity', '1');
        try {
            if (BigDecimal::of($quantity)->isNegativeOrZero()) {
                throw new \InvalidArgumentException();
            }
        } catch (\Throwable) {
            return $this->problem(422, 'The quantity must be greater than zero.');
        }
        $currency = strtoupper((string) $request->query->get('currency', 'EUR'));
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            return $this->problem(422, 'Unknown currency.');
        }
        // A document date may arrive as a full timestamp; the day is what counts.
        $dateRaw = substr((string) $request->query->get('date', ''), 0, 10);
        $day = $dateRaw !== '' ? \DateTimeImmutable::createFromFormat('!Y-m-d', $dateRaw) : new \DateTimeImmutable('today');
        if ($day === false || $day->format('Y-m-d') !== ($dateRaw !== '' ? $dateRaw : $day->format('Y-m-d'))) {
            return $this->problem(422, 'Unknown date.');
        }

        $refs = $request->query->all('products');
        $out = [];
        foreach (\array_slice($refs, 0, 100) as $ref) {
            $id = \is_string($ref) ? basename($ref) : '';
            $product = Uuid::isValid($id) ? $this->em->find(Product::class, Uuid::fromString($id)) : null;
            if ($product === null || $product->isDeleted() || $product->getWorkspace() !== $ws) {
                continue;
            }
            $price = $this->prices->resolve($product, $customer, $quantity, $currency, $day);
            $taxCode = $product->getTaxCode() ?? $product->getVariantParent()?->getTaxCode();
            $out[] = [
                'product' => '/v1/products/' . $product->getId()->toRfc4122(),
                'priceMinor' => $price['priceMinor'],
                'source' => $price['source'],
                'priceList' => $price['priceList']?->getName(),
                'minQuantity' => $price['minQuantity'],
                'unit' => $product->getUnit(),
                'taxCode' => $taxCode !== null && $taxCode->isActive() ? '/v1/tax_codes/' . $taxCode->getId()->toRfc4122() : null,
            ];
        }

        return new JsonResponse(['member' => $out]);
    }

    private function product(mixed $ref): Product
    {
        $id = \is_string($ref) ? basename($ref) : '';
        $product = Uuid::isValid($id) ? $this->em->find(Product::class, Uuid::fromString($id)) : null;
        if ($product === null || $product->isDeleted() || !$this->security->isGranted(WorktidePermission::VIEW, $product->getWorkspace())) {
            throw new NotFoundHttpException('Product not found.');
        }

        return $product;
    }

    private function attribute(Workspace $ws, mixed $ref): ?ProductAttribute
    {
        if (!\is_string($ref) || $ref === '') {
            return null;
        }
        $id = str_contains($ref, '/') ? basename($ref) : $ref;
        $attribute = Uuid::isValid($id)
            ? $this->em->find(ProductAttribute::class, Uuid::fromString($id))
            : $this->em->getRepository(ProductAttribute::class)->findOneBy(['workspace' => $ws, 'code' => $ref]);

        return $attribute !== null && $attribute->getWorkspace() === $ws ? $attribute : null;
    }

    private function workspace(mixed $raw): Workspace
    {
        if (!$this->security->getUser() instanceof User) {
            throw new AccessDeniedHttpException();
        }
        $id = \is_string($raw) ? basename($raw) : '';
        $ws = Uuid::isValid($id) ? $this->em->find(Workspace::class, Uuid::fromString($id)) : null;
        if ($ws === null || !$this->security->isGranted(WorktidePermission::VIEW, $ws)) {
            throw new NotFoundHttpException('Workspace not found.');
        }

        return $ws;
    }

    /** @param array<string, string> $parameters */
    private function problem(int $status, string $template, array $parameters = []): JsonResponse
    {
        return new JsonResponse([
            '@type' => 'Error',
            'title' => 'An error occurred',
            'status' => $status,
            'detail' => $this->translator->trans($template, $parameters, 'validators'),
        ], $status);
    }
}
