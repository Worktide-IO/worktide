<?php

declare(strict_types=1);

namespace App\Module;

use App\Entity\Enum\WorkspaceModuleCode;
use App\Entity\Workspace;
use App\Repository\WorkspaceModuleRepository;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Answers "is module X on for this workspace?" — the single place ERP code
 * asks. Results are cached per request in a WeakMap keyed by the Workspace
 * object (not by spl_object_id, which is reused across requests in a worker
 * and could leak one tenant's answer to another); reset() clears it between
 * requests and {@see forget()} after a toggle in the same request.
 */
final class ModuleRegistry implements ResetInterface
{
    /** @var \WeakMap<Workspace, array<string, true>> */
    private \WeakMap $cache;

    public function __construct(private readonly WorkspaceModuleRepository $modules)
    {
        $this->cache = new \WeakMap();
    }

    public function isEnabled(Workspace $workspace, WorkspaceModuleCode $code): bool
    {
        return isset($this->load($workspace)[$code->value]);
    }

    /**
     * For custom controllers: a switched-off module answers 404, as if the
     * endpoint did not exist for this workspace.
     */
    public function assertEnabled(Workspace $workspace, WorkspaceModuleCode $code): void
    {
        if (!$this->isEnabled($workspace, $code)) {
            throw new NotFoundHttpException(\sprintf('Module "%s" is not enabled for this workspace.', $code->value));
        }
    }

    /** @return list<WorkspaceModuleCode> */
    public function enabledCodes(Workspace $workspace): array
    {
        return array_map(static fn (string $c) => WorkspaceModuleCode::from($c), array_keys($this->load($workspace)));
    }

    public function forget(Workspace $workspace): void
    {
        unset($this->cache[$workspace]);
    }

    public function reset(): void
    {
        $this->cache = new \WeakMap();
    }

    /** @return array<string, true> */
    private function load(Workspace $workspace): array
    {
        if (!isset($this->cache[$workspace])) {
            $enabled = [];
            foreach ($this->modules->enabledCodes($workspace) as $code) {
                $enabled[$code->value] = true;
            }
            $this->cache[$workspace] = $enabled;
        }

        return $this->cache[$workspace];
    }
}
