<?php

declare(strict_types=1);

namespace App\EventSubscriber;

use App\Entity\Customer;
use App\Entity\SupplierProduct;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * A partner stays a supplier while articles are bought from it (E6a):
 * unmarking it would leave supplier articles that no form can save again.
 * Remove them first, or keep the mark.
 */
#[AsEntityListener(event: Events::preUpdate, entity: Customer::class)]
final class SupplierGuardListener
{
    public function __construct(private readonly TranslatorInterface $translator) {}

    public function preUpdate(Customer $partner, PreUpdateEventArgs $event): void
    {
        if (!$event->hasChangedField('isVendor') || $event->getNewValue('isVendor') === true) {
            return;
        }
        $count = (int) $event->getObjectManager()->createQuery(
            'SELECT COUNT(s.id) FROM '.SupplierProduct::class.' s WHERE s.supplier = :p',
        )->setParameter('p', $partner)->getSingleScalarResult();
        if ($count > 0) {
            throw new ConflictHttpException($this->translator->trans(
                'This partner supplies {count} articles: remove them from the articles first.',
                ['{count}' => $count],
                'validators',
            ));
        }
    }
}
