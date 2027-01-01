<?php

declare(strict_types=1);

namespace App\Command;

use App\Catalog\JsonAttributeAdopter;
use App\Entity\Product;
use App\Entity\Workspace;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * One-off move of the free `Product.attributes` JSON map into typed
 * attributes (erp-plan 2.7, E0d-2). Dry run by default; re-runs change
 * nothing that is already taken over; the JSON column stays as it is.
 */
#[AsCommand(name: 'app:catalog:adopt-json-attributes', description: 'Move free product attributes (JSON) into typed attributes and values')]
final class CatalogAdoptJsonAttributesCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly JsonAttributeAdopter $adopter,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('workspace', null, InputOption::VALUE_REQUIRED, 'Workspace slug (default: all workspaces)')
            ->addOption('apply', null, InputOption::VALUE_NONE, 'Write the values (default is a dry run)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $criteria = [];
        if (\is_string($slug = $input->getOption('workspace'))) {
            $workspace = $this->em->getRepository(Workspace::class)->findOneBy(['slug' => $slug]);
            if ($workspace === null) {
                $output->writeln("<error>Workspace {$slug} not found</error>");

                return Command::FAILURE;
            }
            $criteria['workspace'] = $workspace;
        }
        $apply = (bool) $input->getOption('apply');

        $products = 0;
        $warnings = 0;
        $conn = $this->em->getConnection();
        $conn->beginTransaction();
        try {
            foreach ($this->em->getRepository(Product::class)->findBy($criteria) as $product) {
                $map = $product->getAttributes();
                if ($map === null || $map === []) {
                    continue;
                }
                ++$products;
                foreach ($this->adopter->adopt($product, $map) as $warning) {
                    ++$warnings;
                    $output->writeln('<comment>' . $product->getSlug() . ': ' . $warning . '</comment>');
                }
            }
            $apply ? $conn->commit() : $conn->rollBack();
        } catch (\Throwable $e) {
            $conn->rollBack();
            $output->writeln('<error>' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $output->writeln(sprintf('<info>%d article(s) with free attributes, %d value(s) skipped (%s)</info>', $products, $warnings, $apply ? 'applied' : 'dry run, nothing written'));

        return Command::SUCCESS;
    }
}
