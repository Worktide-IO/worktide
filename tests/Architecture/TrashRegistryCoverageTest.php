<?php

declare(strict_types=1);

namespace App\Tests\Architecture;

use App\Entity\Trait\SoftDeletableTrait;
use App\Trash\TrashRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Every soft-deletable entity is either restorable from the trash or
 * explicitly excluded, and every trash type with its own voter has its
 * records checked against that voter. Without this, a new soft-deletable
 * entity would silently become unrecoverable, or a new private type would
 * leak its titles into the trash.
 */
final class TrashRegistryCoverageTest extends TestCase
{
    public function testEverySoftDeletableEntityIsInTheTrashOrExcluded(): void
    {
        $registered = array_map(static fn (array $t): string => $t[0], (new TrashRegistry())->all());
        $missing = [];
        foreach ($this->softDeletableEntities() as $class) {
            if (!\in_array($class, $registered, true) && !\in_array($class, TrashRegistry::EXCLUDED, true)) {
                $missing[] = $class;
            }
        }

        self::assertSame([], $missing, 'Add these to TrashRegistry::TYPES (or EXCLUDED, with a reason).');
    }

    public function testTypesWithAVoterAreVoterChecked(): void
    {
        $wrong = [];
        foreach ((new TrashRegistry())->all() as $type => [$class, $checksVoter]) {
            $short = substr((string) strrchr('\\' . $class, '\\'), 1);
            $hasVoter = is_file(\dirname(__DIR__, 2) . '/src/Security/Voter/' . $short . 'Voter.php');
            if ($hasVoter !== $checksVoter) {
                $wrong[] = sprintf('%s (voter %s, flag %s)', $type, $hasVoter ? 'exists' : 'missing', $checksVoter ? 'true' : 'false');
            }
        }

        self::assertSame([], $wrong);
    }

    public function testTypeKeysAreSnakeCaseOfTheEntity(): void
    {
        foreach ((new TrashRegistry())->all() as $type => [$class]) {
            $short = substr((string) strrchr('\\' . $class, '\\'), 1);
            self::assertSame(strtolower((string) preg_replace('/(?<!^)[A-Z]/', '_$0', $short)), $type);
        }
    }

    /** @return list<class-string> */
    private function softDeletableEntities(): array
    {
        $out = [];
        foreach (glob(\dirname(__DIR__, 2) . '/src/Entity/*.php') ?: [] as $file) {
            $class = 'App\\Entity\\' . basename($file, '.php');
            if (!class_exists($class)) {
                continue;
            }
            $traits = [];
            for ($c = $class; $c !== false; $c = get_parent_class($c)) {
                $traits += class_uses($c) ?: [];
            }
            if (isset($traits[SoftDeletableTrait::class])) {
                $out[] = $class;
            }
        }
        sort($out);

        return $out;
    }
}
