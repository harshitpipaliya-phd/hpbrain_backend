<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Jwt;
use Database\Seeders\EntityMappingSeeder;
use Illuminate\Support\Facades\DB;
use Tests\Support\BuildsBrainSchema;
use Tests\Support\BuildsErpFixture;
use Tests\TestCase;

final class CreationWorkflowTest extends TestCase
{
    use BuildsBrainSchema;
    use BuildsErpFixture;

    private const TENANT = '4';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();
        $this->buildErpSchema();
        $this->seedErpFixture((int) self::TENANT);
        (new EntityMappingSeeder())->run();
    }

    private function auth(string $tenant = self::TENANT, string $role = 'admin'): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-1', 'tenantId' => $tenant, 'role' => $role,
        ])];
    }

    /** @test */
    public function department_can_be_created_with_tenant_isolation_and_transaction(): void
    {
        $payload = [
            'name'        => 'Quality Assurance',
            'description' => 'Clinical QA and Standards',
            'code'        => 'QA',
        ];

        $response = $this->withHeaders($this->auth())->postJson('/api/v1/departments', $payload);

        $response->assertStatus(201);
        $data = $response->json();

        $this->assertSame('Quality Assurance', $data['name']);
        $this->assertSame('Clinical QA and Standards', $data['description']);
        $this->assertSame(self::TENANT, $data['orgId']);
        $this->assertSame('active', $data['status']);

        // Verify in database table
        $this->assertDatabaseHas('hrms_departments', [
            'department'           => 'Quality Assurance',
            'roles_responsibility' => 'Clinical QA and Standards',
            'sub_institute_id'     => (int) self::TENANT,
            'status'               => 1,
        ]);
    }

    /** @test */
    public function duplicate_department_name_in_same_tenant_is_rejected(): void
    {
        $payload = [
            'name' => 'Duplicate Dept',
        ];

        $first = $this->withHeaders($this->auth())->postJson('/api/v1/departments', $payload);
        $first->assertStatus(201);

        $second = $this->withHeaders($this->auth())->postJson('/api/v1/departments', $payload);
        $second->assertStatus(422)
            ->assertJsonFragment(['error' => 'department_already_exists']);
    }

    /** @test */
    public function person_can_be_created_with_proper_profile_and_tenant_isolation(): void
    {
        // First ensure a department exists
        $dept = $this->withHeaders($this->auth())->postJson('/api/v1/departments', [
            'name' => 'Cardiology',
        ]);
        $deptId = (int) $dept->json('id');

        $personPayload = [
            'employeeId'   => 'EMP-9901',
            'firstName'    => 'Jane',
            'lastName'     => 'Doe',
            'email'        => 'jane.doe@example.com',
            'phone'        => '9876543210',
            'gender'       => 'female',
            'departmentId' => $deptId,
            'joiningDate'  => '2026-09-01',
        ];

        $response = $this->withHeaders($this->auth())->postJson('/api/v1/people', $personPayload);

        $response->assertStatus(201);
        $data = $response->json();

        $this->assertSame('Jane', $data['firstName']);
        $this->assertSame('Doe', $data['lastName']);
        $this->assertSame('jane.doe@example.com', $data['email']);
        $this->assertSame(self::TENANT, $data['orgId']);
        $this->assertNotEmpty($data['tempPassword']);

        // Verify in database table
        $this->assertDatabaseHas('tbluser', [
            'employee_no'      => 'EMP-9901',
            'first_name'       => 'Jane',
            'last_name'        => 'Doe',
            'email'            => 'jane.doe@example.com',
            'department_id'    => $deptId,
            'sub_institute_id' => (int) self::TENANT,
            'status'           => 1,
        ]);
    }

    /** @test */
    public function duplicate_person_email_is_rejected(): void
    {
        $payload = [
            'employeeId' => 'EMP-1111',
            'firstName'  => 'First',
            'lastName'   => 'Person',
            'email'      => 'unique.email@example.com',
        ];

        $first = $this->withHeaders($this->auth())->postJson('/api/v1/people', $payload);
        $first->assertStatus(201);

        $secondPayload = [
            'employeeId' => 'EMP-2222',
            'firstName'  => 'Second',
            'lastName'   => 'Person',
            'email'      => 'unique.email@example.com',
        ];

        $second = $this->withHeaders($this->auth())->postJson('/api/v1/people', $secondPayload);
        $second->assertStatus(422)
            ->assertJsonFragment(['error' => 'email_already_exists']);
    }

    /**
     * Regression: the email uniqueness check in PersonController::store()
     * used to query `tbluser` for the email with no tenant filter at all, so
     * a person could not be created if ANY tenant already used that email.
     * The check is now scoped to the caller's own tenant, matching the
     * employeeId check right below it.
     *
     * @test
     */
    public function duplicate_person_email_in_a_different_tenant_is_allowed(): void
    {
        // A person belonging to a wholly different tenant, inserted directly
        // (avoids re-running seedErpFixture, whose fixture ids would collide).
        DB::table('tbluser')->insert([
            'id' => 9001, 'sub_institute_id' => 9999, 'employee_no' => 'FOREIGN-1',
            'first_name' => 'Foreign', 'last_name' => 'Person',
            'email' => 'shared.email@example.com',
            'department_id' => null, 'user_profile_id' => 1, 'status' => 1,
        ]);

        $payload = [
            'employeeId' => 'EMP-4444',
            'firstName'  => 'Own',
            'lastName'   => 'Tenant',
            'email'      => 'shared.email@example.com',
        ];

        $response = $this->withHeaders($this->auth())->postJson('/api/v1/people', $payload);

        $response->assertStatus(201);
        $this->assertSame('shared.email@example.com', $response->json('email'));
    }

    /** @test */
    public function person_cannot_be_assigned_to_department_of_another_tenant(): void
    {
        // Insert department directly belonging to another tenant
        $otherDeptId = DB::table('hrms_departments')->insertGetId([
            'sub_institute_id'     => 9999,
            'department'           => 'Foreign Department',
            'roles_responsibility' => 'Foreign',
            'parent_id'            => 0,
            'status'               => 1,
            'is_calculated'        => 0,
        ]);

        $personPayload = [
            'employeeId'   => 'EMP-3333',
            'firstName'    => 'Malicious',
            'lastName'     => 'CrossTenant',
            'email'        => 'crosstenant@example.com',
            'departmentId' => $otherDeptId,
        ];

        $response = $this->withHeaders($this->auth(self::TENANT))->postJson('/api/v1/people', $personPayload);
        $response->assertStatus(422)
            ->assertJsonFragment(['error' => 'department_not_found']);
    }

    /** @test */
    public function person_options_returns_departments_and_roles_scoped_to_tenant(): void
    {
        $response = $this->withHeaders($this->auth(self::TENANT))->getJson('/api/v1/people/' . self::TENANT . '/options');
        $response->assertOk()
            ->assertJsonStructure([
                'departments',
                'roles',
            ]);
    }

    /**
     * Phase 1 KG/CG: creating a department through the Brain's own endpoint
     * must enqueue a real Department node fact, not just write the ERP row —
     * this is the producer-side gap that previously left Neo4j with zero
     * Department nodes.
     *
     * @test
     */
    public function department_creation_enqueues_a_graph_outbox_node(): void
    {
        $response = $this->withHeaders($this->auth())->postJson('/api/v1/departments', [
            'name'        => 'Nuclear Medicine',
            'description' => 'Imaging services',
        ]);
        $response->assertStatus(201);
        $deptId = (string) $response->json('id');

        $this->assertDatabaseHas('hpbrain_kg_graph_outbox', [
            'tenant_id'  => self::TENANT,
            'kind'       => 'node',
            'label'      => 'Department',
            'entity_id'  => $deptId,
            'status'     => 'PENDING',
        ]);

        $row = DB::table('hpbrain_kg_graph_outbox')
            ->where('label', 'Department')->where('entity_id', $deptId)->first();
        $properties = json_decode($row->properties, true);
        $this->assertSame('Nuclear Medicine', $properties['name']);
        $this->assertSame('Imaging services', $properties['description']);
    }

    /**
     * Phase 1 KG/CG: same guarantee for Person — creation, update, and
     * archive must each keep the synced node current.
     *
     * @test
     */
    public function person_creation_update_and_archive_each_enqueue_a_graph_outbox_node(): void
    {
        $created = $this->withHeaders($this->auth())->postJson('/api/v1/people', [
            'employeeId' => 'EMP-5501',
            'firstName'  => 'Priya',
            'lastName'   => 'Shah',
            'email'      => 'priya.shah@example.com',
        ]);
        $created->assertStatus(201);
        $personId = (string) $created->json('id');

        $this->assertDatabaseHas('hpbrain_kg_graph_outbox', [
            'tenant_id' => self::TENANT,
            'kind'      => 'node',
            'label'     => 'Person',
            'entity_id' => $personId,
            'status'    => 'PENDING',
        ]);

        $afterCreate = DB::table('hpbrain_kg_graph_outbox')
            ->where('label', 'Person')->where('entity_id', $personId)->first();
        $this->assertSame('Priya', json_decode($afterCreate->properties, true)['firstName']);

        // Manually drain this one row so the next enqueue proves it goes
        // back to PENDING (the "update re-syncs" behaviour), not that it
        // merely happened to already be PENDING from creation.
        DB::table('hpbrain_kg_graph_outbox')
            ->where('id', $afterCreate->id)->update(['status' => 'SENT']);

        $updated = $this->withHeaders($this->auth())
            ->patchJson("/api/v1/people/" . self::TENANT . "/{$personId}", ['lastName' => 'Mehta']);
        $updated->assertOk();

        $afterUpdate = DB::table('hpbrain_kg_graph_outbox')
            ->where('label', 'Person')->where('entity_id', $personId)->first();
        $this->assertSame('PENDING', $afterUpdate->status);
        $this->assertSame('Mehta', json_decode($afterUpdate->properties, true)['lastName']);

        DB::table('hpbrain_kg_graph_outbox')
            ->where('id', $afterUpdate->id)->update(['status' => 'SENT']);

        $archived = $this->withHeaders($this->auth())
            ->postJson("/api/v1/people/" . self::TENANT . "/{$personId}/archive");
        $archived->assertOk();

        $afterArchive = DB::table('hpbrain_kg_graph_outbox')
            ->where('label', 'Person')->where('entity_id', $personId)->first();
        $this->assertSame('PENDING', $afterArchive->status);
        $this->assertSame(0, json_decode($afterArchive->properties, true)['status']);
    }

    /**
     * Phase 1 KG/CG: editing an organization through the Brain's own
     * endpoint must keep its synced Organization node current. Properties
     * are built from $data (universal field names) rather than the
     * physical, per-tenant column names in $orgFields/$profileFields, so
     * they mean the same thing on every tenant's ERP shape.
     *
     * @test
     */
    public function organization_update_enqueues_a_graph_outbox_node(): void
    {
        $response = $this->withHeaders($this->auth())
            ->patchJson('/api/v1/organizations/' . self::TENANT . '/' . self::TENANT, [
                'name'      => 'Updated Org Name',
                'legalName' => 'Updated Org Name Pvt Ltd',
            ]);
        $response->assertOk();

        $this->assertDatabaseHas('hpbrain_kg_graph_outbox', [
            'tenant_id' => self::TENANT,
            'kind'      => 'node',
            'label'     => 'Organization',
            'entity_id' => self::TENANT,
            'status'    => 'PENDING',
        ]);

        $row = DB::table('hpbrain_kg_graph_outbox')
            ->where('label', 'Organization')->where('entity_id', self::TENANT)->first();
        $properties = json_decode($row->properties, true);
        $this->assertSame('Updated Org Name', $properties['name']);
        $this->assertSame('Updated Org Name Pvt Ltd', $properties['legalName']);
    }
}
