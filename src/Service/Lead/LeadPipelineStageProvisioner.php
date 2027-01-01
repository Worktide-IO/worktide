<?php

declare(strict_types=1);

namespace App\Service\Lead;

use App\Entity\Enum\LeadStageOutcome;
use App\Entity\LeadPipelineStage;
use App\Entity\Workspace;
use App\Repository\LeadPipelineStageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Gives a workspace its default acquisition pipeline and resolves the stage a
 * new lead starts in.
 *
 * The defaults mirror the key-account process: every stage has a criterion so
 * the team moves accounts on the same evidence ("Termin" = a meeting is
 * confirmed with a date, not "we talked about meeting"). Workspaces rename,
 * recolour, reorder or extend them afterwards.
 *
 * Stages created in the current unit of work are remembered per workspace, so
 * a workspace and its first leads can be persisted in one flush (setup,
 * fixtures, imports) without the default lookup hitting an empty table.
 * Keyed by the Workspace object in a WeakMap — never by spl_object_id(), whose
 * values are reused once an object is freed: in a long-running worker that
 * would hand one tenant's stages to another. reset() empties it between
 * messages/requests as a second line of defence.
 */
final class LeadPipelineStageProvisioner implements ResetInterface
{
    /**
     * name, description, criterion, colour, outcome, isDefault
     *
     * @var list<array{0: string, 1: string, 2: ?string, 3: string, 4: LeadStageOutcome, 5: bool}>
     */
    public const DEFAULTS = [
        ['Offen', 'noch nicht bearbeitet', null, '#64748b', LeadStageOutcome::Progress, true],
        ['Recherche', 'Person und Aufhänger klären', 'Das Account ist zur Bearbeitung übernommen; die Recherche nach Ansprechpartnern läuft.', '#7c3aed', LeadStageOutcome::Progress, false],
        ['Erstansprache', 'angeschrieben, Antwort offen', 'Mindestens eine Person ist mit individuellem Aufhänger angesprochen.', '#2563eb', LeadStageOutcome::Progress, false],
        ['Im Dialog', 'Antwort erhalten', 'Eine Person hat geantwortet oder zurückgerufen.', '#0f766e', LeadStageOutcome::Progress, false],
        ['Termin', 'Gespräch vereinbart', 'Ein Gesprächstermin ist mit Datum bestätigt.', '#ca8a04', LeadStageOutcome::Progress, false],
        ['Angebot', 'Konditionen liegen vor', 'Ein Angebot oder Konditionen sind übermittelt.', '#ea580c', LeadStageOutcome::Progress, false],
        ['Gewonnen', 'Rahmenvereinbarung', 'Eine Vereinbarung ist unterschrieben oder der erste Auftrag ist da.', '#16a34a', LeadStageOutcome::Won, false],
        ['Verloren', 'kein Interesse', 'Das Account hat abgesagt oder passt nicht.', '#dc2626', LeadStageOutcome::Lost, false],
        ['Zurückgestellt', 'später wieder aufnehmen', 'Bewusst geparkt, z. B. weil gerade kein Bedarf besteht.', '#94a3b8', LeadStageOutcome::Parked, false],
    ];

    /** @var \WeakMap<Workspace, list<LeadPipelineStage>> stages persisted but maybe not yet flushed */
    private \WeakMap $pending;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LeadPipelineStageRepository $stages,
    ) {
        $this->pending = new \WeakMap();
    }

    public function reset(): void
    {
        $this->pending = new \WeakMap();
    }

    /**
     * Persists the default stages for a brand-new workspace (not flushed).
     * Safe to call from a prePersist listener: it only calls persist().
     *
     * @return list<LeadPipelineStage>
     */
    public function provisionDefaults(Workspace $workspace): array
    {
        if (isset($this->pending[$workspace])) {
            return $this->pending[$workspace];
        }

        $created = [];
        foreach (self::DEFAULTS as $position => [$name, $description, $criterion, $color, $outcome, $isDefault]) {
            $stage = (new LeadPipelineStage())
                ->setName($name)
                ->setDescription($description)
                ->setCriterion($criterion)
                ->setColor($color)
                ->setPosition($position)
                ->setOutcome($outcome)
                ->setIsDefault($isDefault);
            $stage->setWorkspace($workspace);
            $this->em->persist($stage);
            $created[] = $stage;
        }

        return $this->pending[$workspace] = $created;
    }

    /**
     * The stage a new lead starts in. Falls back to the first stage by position
     * if a workspace unset its default, and provisions the defaults for a
     * workspace that has no stages at all (created before this feature and
     * missed by the migration, or a test fixture).
     */
    public function defaultStageFor(Workspace $workspace): LeadPipelineStage
    {
        if (isset($this->pending[$workspace])) {
            return $this->pickDefault($this->pending[$workspace]);
        }

        // A workspace not yet flushed has no rows to find.
        if ($workspace->getId() !== null && $this->em->getUnitOfWork()->isInIdentityMap($workspace)) {
            $existing = $this->stages->findOrdered($workspace);
            if ($existing !== []) {
                return $this->pickDefault($existing);
            }
        }

        return $this->pickDefault($this->provisionDefaults($workspace));
    }

    /** @param list<LeadPipelineStage> $stages non-empty, ordered by position */
    private function pickDefault(array $stages): LeadPipelineStage
    {
        foreach ($stages as $stage) {
            if ($stage->isDefault()) {
                return $stage;
            }
        }

        return $stages[0];
    }
}
