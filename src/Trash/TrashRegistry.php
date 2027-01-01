<?php

declare(strict_types=1);

namespace App\Trash;

use App\Entity;

/**
 * Which soft-deleted records the trash shows, under which type key, and how
 * their visibility is checked.
 *
 * An explicit list rather than "every SoftDeletableTrait entity", because
 * some records carry visibility rules beyond workspace membership (private
 * documents, mailboxes, restricted channels). For those the trash asks the
 * entity's voter for VIEW per record, so an admin does not learn the subject
 * of a conversation they could not open before it was deleted.
 * {@see \App\Tests\Architecture\TrashRegistryCoverageTest} fails when a new
 * soft-deletable, workspace-scoped entity is neither listed here nor excluded,
 * and when a listed entity has a voter but is not marked as voter-checked.
 *
 * The type key is the API's snake_case resource name and is what the SPA
 * translates; never rename a key once shipped.
 */
final class TrashRegistry
{
    /**
     * type key => [entity class, check VIEW through the entity's voter]
     *
     * @var array<string, array{class-string, bool}>
     */
    private const TYPES = [
        'absence' => [Entity\Absence::class, false],
        'agreement_type' => [Entity\AgreementType::class, false],
        'channel' => [Entity\Channel::class, true],
        'comment' => [Entity\Comment::class, true],
        'contact' => [Entity\Contact::class, false],
        'contact_absence' => [Entity\ContactAbsence::class, false],
        'conversation' => [Entity\Conversation::class, true],
        'conversation_note' => [Entity\ConversationNote::class, true],
        'customer' => [Entity\Customer::class, true],
        'customer_agreement' => [Entity\CustomerAgreement::class, false],
        'customer_bookmark' => [Entity\CustomerBookmark::class, false],
        'customer_goal' => [Entity\CustomerGoal::class, false],
        'customer_system' => [Entity\CustomerSystem::class, false],
        'dashboard' => [Entity\Dashboard::class, true],
        'document' => [Entity\Document::class, true],
        'document_space' => [Entity\DocumentSpace::class, false],
        'file' => [Entity\File::class, true],
        'folder' => [Entity\Folder::class, true],
        'idea' => [Entity\Idea::class, false],
        'industry' => [Entity\Industry::class, false],
        'lead' => [Entity\Lead::class, false],
        'meeting_type' => [Entity\MeetingType::class, false],
        'newsletter' => [Entity\Newsletter::class, false],
        'newsletter_issue' => [Entity\NewsletterIssue::class, false],
        'newsletter_template' => [Entity\NewsletterTemplate::class, false],
        'product' => [Entity\Product::class, false],
        'project' => [Entity\Project::class, true],
        'project_milestone' => [Entity\ProjectMilestone::class, true],
        'project_offer' => [Entity\ProjectOffer::class, false],
        'project_proposal' => [Entity\ProjectProposal::class, false],
        'project_status_update' => [Entity\ProjectStatusUpdate::class, true],
        'project_template' => [Entity\ProjectTemplate::class, false],
        'project_version' => [Entity\ProjectVersion::class, true],
        'public_form' => [Entity\PublicForm::class, true],
        'research_mission' => [Entity\ResearchMission::class, false],
        'saved_reply' => [Entity\SavedReply::class, false],
        'service' => [Entity\Service::class, false],
        'service_subscription' => [Entity\ServiceSubscription::class, false],
        'service_version' => [Entity\ServiceVersion::class, false],
        'social_post' => [Entity\SocialPost::class, true],
        'sprint' => [Entity\Sprint::class, true],
        'task' => [Entity\Task::class, true],
        'task_bundle' => [Entity\TaskBundle::class, false],
        'task_list' => [Entity\TaskList::class, true],
        'team' => [Entity\Team::class, false],
        'workflow' => [Entity\Workflow::class, false],
    ];

    /**
     * Soft-deletable, but deliberately not in the trash: not workspace-scoped
     * (users and workspaces have their own lifecycle) or hard-delete link rows.
     *
     * @var list<class-string>
     */
    public const EXCLUDED = [
        Entity\User::class,
        Entity\Workspace::class,
        Entity\CustomerProduct::class,
        Entity\ServiceAssignment::class,
    ];

    /** Accessors tried in order for the human-readable label. */
    private const LABEL_METHODS = ['getName', 'getTitle', 'getSubject', 'getLabel', 'getDisplayName', 'getFullName'];

    /** Text accessors used for an excerpt when a record has no name (comments, notes). */
    private const EXCERPT_METHODS = ['getBody', 'getContent', 'getText', 'getNote', 'getDescription'];

    /** @return array<string, array{class-string, bool}> */
    public function all(): array
    {
        return self::TYPES;
    }

    /** @return class-string|null */
    public function classFor(string $type): ?string
    {
        return self::TYPES[$type][0] ?? null;
    }

    public function checksVoter(string $type): bool
    {
        return self::TYPES[$type][1] ?? true;
    }

    public function label(object $entity): string
    {
        foreach (self::LABEL_METHODS as $method) {
            if (method_exists($entity, $method)) {
                $value = $entity->{$method}();
                if (\is_string($value) && trim($value) !== '') {
                    return $this->shorten($value);
                }
            }
        }
        foreach (self::EXCERPT_METHODS as $method) {
            if (method_exists($entity, $method)) {
                $value = $entity->{$method}();
                if (\is_string($value) && trim($value) !== '') {
                    return $this->shorten(strip_tags($value));
                }
            }
        }

        return '';
    }

    private function shorten(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return mb_strlen($text) > 120 ? mb_substr($text, 0, 119) . '…' : $text;
    }
}
