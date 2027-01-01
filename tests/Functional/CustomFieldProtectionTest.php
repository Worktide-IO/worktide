<?php

declare(strict_types=1);

namespace App\Tests\Functional;

use App\Entity\CustomFieldDefinition;
use App\Entity\CustomFieldValue;
use App\Entity\Enum\CustomFieldTarget;
use App\Entity\Enum\CustomFieldType;
use App\Entity\Enum\WorkspaceMemberRole;
use App\Entity\User;
use App\Entity\Workspace;
use App\Tests\Support\TenantFixtureTrait;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\Uid\Uuid;

/**
 * Custom-field definitions are workspace schema: only settings managers change
 * them, and a field that holds values can be archived but never deleted — the
 * values table cascades on definition delete, so a delete used to wipe every
 * value of the field.
 */
final class CustomFieldProtectionTest extends WebTestCase
{
    use TenantFixtureTrait;

    private Workspace $ws;
    private string $adminToken;
    private string $memberToken;

    protected function setUp(): void
    {
        $this->bootTenant();
        $this->ws = $this->makeWorkspace('cf');
        $admin = $this->makeUser('cf-admin-' . uniqid() . '@example.test');
        $member = $this->makeUser('cf-member-' . uniqid() . '@example.test');
        $this->makeMember($admin, $this->ws, WorkspaceMemberRole::Admin);
        $this->makeMember($member, $this->ws, WorkspaceMemberRole::Member);
        $this->em->flush();
        $this->adminToken = $this->jwt($admin);
        $this->memberToken = $this->jwt($member);
    }

    protected function tearDown(): void
    {
        $this->rollbackTenant();
        parent::tearDown();
    }

    public function testOnlySettingsManagersCreateFields(): void
    {
        $payload = [
            'workspace' => '/v1/workspaces/' . $this->ws->getId()->toRfc4122(),
            'target' => 'project',
            'type' => 'text',
            'key' => 'budget_code',
            'label' => 'Budget code',
        ];

        $this->post('/v1/custom_field_definitions', $this->memberToken, $payload);
        self::assertSame(403, $this->responseStatus());

        $this->post('/v1/custom_field_definitions', $this->adminToken, $payload);
        self::assertSame(201, $this->responseStatus(), $this->rawBody());
    }

    public function testMembersCannotChangeOrDeleteFields(): void
    {
        $field = $this->field();

        $this->apiPatch($this->iri($field), $this->memberToken, ['label' => 'Renamed']);
        self::assertSame(403, $this->responseStatus());

        $this->apiRequest('DELETE', $this->iri($field), $this->memberToken);
        self::assertSame(403, $this->responseStatus());

        // Reading stays open to members: forms need the definitions.
        $this->apiGet($this->iri($field), $this->memberToken);
        self::assertSame(200, $this->responseStatus());
    }

    public function testUnusedFieldCanBeDeleted(): void
    {
        $field = $this->field();

        $this->apiRequest('DELETE', $this->iri($field), $this->adminToken);
        self::assertSame(204, $this->responseStatus(), $this->rawBody());
    }

    public function testFieldWithValuesCannotBeDeletedButArchived(): void
    {
        $field = $this->field();
        $this->value($field, 'A-100');
        $this->value($field, 'A-200');
        $fieldId = $field->getId();

        $this->apiRequest('DELETE', $this->iri($field), $this->adminToken);
        self::assertSame(409, $this->responseStatus(), $this->rawBody());
        self::assertStringContainsString('2 value(s)', $this->rawBody());
        self::assertStringContainsString('Archive', $this->rawBody());

        $this->em->clear();
        self::assertSame(2, $this->valueCount($fieldId));

        $this->apiPatch('/v1/custom_field_definitions/' . $fieldId->toRfc4122(), $this->adminToken, ['isArchived' => true]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
        self::assertSame(1, (int) $this->em->getConnection()->fetchOne(
            'SELECT is_archived FROM custom_field_definitions WHERE id = ?',
            [$fieldId->toBinary()],
        ));
        self::assertSame(2, $this->valueCount($fieldId));
    }

    public function testTypeIsFixedWhileValuesExist(): void
    {
        $used = $this->field('used');
        $this->value($used, 'not a number');

        $this->apiPatch($this->iri($used), $this->adminToken, ['type' => 'number']);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
        self::assertSame('type', $this->jsonBody()['violations'][0]['propertyPath'] ?? null);

        $this->apiPatch($this->iri($used), $this->adminToken, ['target' => 'task']);
        self::assertSame(422, $this->responseStatus(), $this->rawBody());
        self::assertSame('target', $this->jsonBody()['violations'][0]['propertyPath'] ?? null);

        $this->apiPatch($this->iri($used), $this->adminToken, ['label' => 'Still fine']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
    }

    public function testServiceWritesCannotBreakUsedFieldsEither(): void
    {
        // Paths that skip API validation (services, commands) hit the Doctrine guard.
        $field = $this->field();
        $this->value($field, 'kept');

        $field->setType(CustomFieldType::Number);
        try {
            $this->em->flush();
            self::fail('Changing the type of a used field must be refused.');
        } catch (ConflictHttpException $e) {
            self::assertStringContainsString('type', $e->getMessage());
        }
    }

    public function testServiceCannotRemoveUsedField(): void
    {
        $field = $this->field();
        $this->value($field, 'kept');

        $this->expectException(ConflictHttpException::class);
        $this->em->remove($field);
    }

    public function testTypeOfUnusedFieldCanChange(): void
    {
        $field = $this->field();

        $this->apiPatch($this->iri($field), $this->adminToken, ['type' => 'number', 'target' => 'task']);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
    }

    public function testForeignWorkspaceFieldIsNotReachable(): void
    {
        $field = $this->field();
        $other = $this->makeWorkspace('cf-other');
        $stranger = $this->makeUser('cf-stranger-' . uniqid() . '@example.test');
        $this->makeMember($stranger, $other, WorkspaceMemberRole::Owner);
        $this->em->flush();

        $this->apiRequest('DELETE', $this->iri($field), $this->jwt($stranger));
        self::assertSame(404, $this->responseStatus());
    }

    public function testMembersStillEditValues(): void
    {
        $field = $this->field();
        $value = $this->value($field, 'old');

        $this->apiPatch('/v1/custom_field_values/' . $value->getId()->toRfc4122(), $this->memberToken, ['value' => ['value' => 'new']]);
        self::assertSame(200, $this->responseStatus(), $this->rawBody());
    }

    private function field(string $key = 'ref'): CustomFieldDefinition
    {
        $field = (new CustomFieldDefinition())
            ->setTarget(CustomFieldTarget::Project)
            ->setType(CustomFieldType::Text)
            ->setKey($key)
            ->setLabel('Reference ' . $key);
        $field->setWorkspace($this->ws);
        $this->em->persist($field);
        $this->em->flush();

        return $field;
    }

    private function value(CustomFieldDefinition $field, string $text): CustomFieldValue
    {
        $value = (new CustomFieldValue())
            ->setDefinition($field)
            ->setTarget(CustomFieldTarget::Project)
            ->setTargetId(Uuid::v7())
            ->setValue($text);
        $value->setWorkspace($this->ws);
        $this->em->persist($value);
        $this->em->flush();

        return $value;
    }

    private function valueCount(Uuid $fieldId): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM custom_field_values WHERE definition_id = ?',
            [$fieldId->toBinary()],
        );
    }

    private function iri(CustomFieldDefinition $field): string
    {
        return '/v1/custom_field_definitions/' . $field->getId()->toRfc4122();
    }

    /** @param array<string, mixed> $payload */
    private function post(string $uri, string $token, array $payload): void
    {
        $this->apiRequest('POST', $uri, $token, ['CONTENT_TYPE' => 'application/ld+json'], json_encode($payload, \JSON_THROW_ON_ERROR));
    }
}
