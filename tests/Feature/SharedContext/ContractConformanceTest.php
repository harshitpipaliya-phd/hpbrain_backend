<?php

declare(strict_types=1);

namespace Tests\Feature\SharedContext;

use App\Domain\SharedContext\ContextAssemblyContract;
use App\Domain\SharedContext\Rejected;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Machine-testable conformance against `docs/context-graph/SHARED_CONTEXT_CONTRACT_V1.md` —
 * the contract is a spec document, this is what makes it enforceable rather
 * than aspirational. A future change to `ContextObject`/`Rejected` that
 * silently violates this contract fails here, not just in a docblock.
 */
final class ContractConformanceTest extends TestCase
{
    use BuildsBrainSchema;

    private const TENANT = 'contract-conformance-tenant';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
    }

    public function test_the_happy_path_context_object_satisfies_every_required_and_typed_field(): void
    {
        $result = app(ContextAssemblyContract::class)->assemble([
            'tenant_id' => self::TENANT,
            'user_id' => 'u-1',
            'role' => 'manager',
        ]);

        self::assertNotInstanceOf(Rejected::class, $result);

        self::assertSame(1, $result->contextSchemaVersion);
        self::assertIsString($result->tenantId);
        self::assertIsString($result->userId);
        self::assertIsArray($result->authorizationScope);
        self::assertIsArray($result->knowledgeRefs);
        self::assertIsArray($result->evidenceRefs);
        self::assertIsArray($result->sourceRecordRefs);
        self::assertIsString($result->assemblyTimestamp);
        self::assertIsString($result->accessControlResult);
        self::assertIsString($result->traceId);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i',
            $result->traceId,
            'traceId must be a UUID v4 shape',
        );

        $array = $result->toArray();
        foreach ([
            'contextSchemaVersion', 'tenantId', 'userId', 'sessionId', 'taskId', 'intentHint',
            'role', 'roleCategory', 'module', 'authorizationScope', 'entityType', 'entityId',
            'knowledgeRefs', 'knowledgeGraphSource', 'situation', 'decisionId', 'decisionType',
            'evidenceRefs', 'confidence', 'explanation', 'sourceRecordRefs', 'assemblyTimestamp',
            'accessControlResult', 'traceId',
        ] as $field) {
            self::assertArrayHasKey($field, $array, "contract field '{$field}' missing from toArray()");
        }
    }

    public function test_empty_array_fields_are_arrays_never_null_even_when_nothing_to_report(): void
    {
        $result = app(ContextAssemblyContract::class)->assemble([
            'tenant_id' => self::TENANT,
            'user_id' => 'u-1',
        ]);

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertSame([], $result->knowledgeRefs);
        self::assertSame([], $result->evidenceRefs);
        self::assertSame([], $result->sourceRecordRefs);
        self::assertSame([], $result->authorizationScope);
        self::assertNull($result->knowledgeGraphSource, 'aggregate must be null, not a placeholder, when knowledgeRefs is empty');
    }

    public function test_rejected_reason_is_constructor_validated_against_the_frozen_three(): void
    {
        foreach ([Rejected::UNAUTHORIZED, Rejected::AMBIGUOUS_SCOPE, Rejected::NOT_FOUND] as $reason) {
            self::assertSame($reason, (new Rejected($reason))->reason);
        }

        $this->expectException(InvalidArgumentException::class);
        new Rejected('some_other_reason');
    }

    public function test_rejected_never_carries_a_second_field(): void
    {
        $rejected = new Rejected(Rejected::NOT_FOUND);

        self::assertSame(['reason' => Rejected::NOT_FOUND], $rejected->toArray());
    }

    public function test_knowledge_ref_source_is_one_of_the_four_frozen_values_and_verified_is_derived(): void
    {
        $result = app(ContextAssemblyContract::class)->assemble([
            'tenant_id' => self::TENANT,
            'user_id' => 'u-1',
            'entity_type' => 'Organization',
            'entity_id' => self::TENANT,
        ]);

        self::assertNotInstanceOf(Rejected::class, $result);
        self::assertNotEmpty($result->knowledgeRefs);

        foreach ($result->knowledgeRefs as $ref) {
            self::assertContains(
                $ref['source'],
                ['neo4j_live', 'sql_projection', 'not_synced', 'graph_unavailable'],
            );
            self::assertSame($ref['source'] === 'neo4j_live', $ref['verified']);
        }
    }
}
