<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use Illuminate\Support\Facades\DB;

/** The Organization Data Mapping Wizard's server side: validation, preview, approval. */
final class MappingAndPreviewTest extends ConnectorTestCase
{
    private function discovered(): string
    {
        $id = $this->createConnection();
        $this->api('POST', "db-connections/{$id}/discover")->assertOk();

        return $id;
    }

    private function save(string $id, array $mapping): \Illuminate\Testing\TestResponse
    {
        return $this->api('PUT', "db-connections/{$id}/mapping", ['mapping' => $mapping])->assertOk();
    }

    /** @return array<int, string> error codes */
    private function codes(\Illuminate\Testing\TestResponse $r): array
    {
        return array_column($r->json('validation.errors'), 'code');
    }

    public function test_a_complete_mapping_with_different_filter_columns_per_table_validates(): void
    {
        $r = $this->save($this->discovered(), $this->abcMapping());

        $this->assertTrue($r->json('validation.valid'), json_encode($r->json('validation.errors')));
        $r->assertJsonPath('mapping.source_organization.name', 'ABC School');
        $this->assertSame('institute_id', $r->json('mapping.tables.students.scope.column'));
        $this->assertSame('school_code', $r->json('mapping.tables.teachers.scope.column'));
    }

    public function test_an_unscoped_table_is_rejected(): void
    {
        $m = $this->abcMapping();
        $m['tables']['subjects'] = ['enabled' => true, 'columns' => ['id', 'name']];

        $this->assertContains('unscoped_table', $this->codes($this->save($this->discovered(), $m)));
    }

    public function test_an_empty_filter_value_never_means_read_everything(): void
    {
        $m = $this->abcMapping();
        $m['source_organization']['value'] = '';
        $id = $this->discovered();

        $this->assertContains('source_org_missing', $this->codes($this->save($id, $m)));
        $this->api('POST', "db-connections/{$id}/preview")->assertOk()->assertJsonPath('approvable', false)->assertJsonPath('tables', []);

        $m = $this->abcMapping();
        $m['tables']['students']['scope']['value'] = '   ';
        $r = $this->save($id, $m);
        $this->assertTrue($r->json('validation.valid'), 'a blank override is dropped and the selected organization applies');
    }

    public function test_a_table_with_no_organization_column_needs_an_individual_reference_approval(): void
    {
        $id = $this->discovered();
        $m = $this->abcMapping();
        $m['tables']['subjects'] = ['enabled' => true, 'columns' => ['id', 'name'], 'scope' => ['type' => 'reference']];
        $this->assertContains('reference_unapproved', $this->codes($this->save($id, $m)));

        $m['tables']['subjects']['scope']['approved'] = true;
        $r = $this->save($id, $m);
        $this->assertTrue($r->json('validation.valid'));
        $this->assertContains('reference_table', array_column($r->json('validation.warnings'), 'code'));
    }

    public function test_a_table_without_a_primary_key_needs_an_explicit_key(): void
    {
        $id = $this->discovered();
        $m = $this->abcMapping();
        $m['tables']['audit_trail'] = ['enabled' => true, 'columns' => ['note'], 'scope' => ['type' => 'column', 'column' => 'institute_id']];
        $this->assertContains('no_key', $this->codes($this->save($id, $m)));

        $m['tables']['audit_trail']['key_columns'] = ['note'];
        $this->assertNotContains('no_key', $this->codes($this->save($id, $m)));
    }

    public function test_scope_values_must_fit_the_column_type_and_differing_values_need_confirmation(): void
    {
        $id = $this->discovered();
        $m = $this->abcMapping();
        $m['tables']['students']['scope']['value'] = '25 OR 1=1';
        $this->assertContains('scope_value_type', $this->codes($this->save($id, $m)));

        $m = $this->abcMapping();
        $m['tables']['teachers']['scope']['value'] = 'ABC-25';
        $this->assertContains('scope_value_differs', $this->codes($this->save($id, $m)));

        $m['tables']['teachers']['scope']['value_confirmed'] = true;
        $this->assertNotContains('scope_value_differs', $this->codes($this->save($id, $m)));
    }

    public function test_relationships_are_only_trusted_when_they_are_real_foreign_keys_or_confirmed(): void
    {
        $id = $this->discovered();

        $m = $this->abcMapping();
        $m['tables']['attendance']['scope'] = ['type' => 'parent', 'parent_table' => 'students', 'child_columns' => ['day'], 'parent_columns' => ['id']];
        $this->assertContains('relationship_unconfirmed', $this->codes($this->save($id, $m)));

        $m['relationships'] = [['child_table' => 'attendance', 'child_columns' => ['day'], 'parent_table' => 'students', 'parent_columns' => ['id'], 'confirmed' => true]];
        $this->assertNotContains('relationship_unconfirmed', $this->codes($this->save($id, $m)));

        $this->assertTrue($this->save($id, $this->abcMapping())->json('validation.valid'));

        $m = $this->abcMapping();
        unset($m['tables']['students']);
        $this->assertContains('parent_unscoped', $this->codes($this->save($id, $m)));
    }

    public function test_unknown_tables_and_columns_and_injected_identifiers_are_rejected(): void
    {
        $id = $this->discovered();
        $m = $this->abcMapping();
        $m['tables']['students; DROP TABLE students--'] = ['enabled' => true, 'columns' => ['id'], 'scope' => ['type' => 'column', 'column' => 'institute_id']];
        $m['tables']['students']['columns'][] = 'name) FROM teachers --';

        $codes = $this->codes($this->save($id, $m));
        $this->assertContains('unknown_table', $codes);
        $this->assertContains('unknown_column', $codes);

        $this->api('POST', "db-connections/{$id}/preview")->assertOk()->assertJsonPath('approvable', false)->assertJsonPath('tables', []);
        $this->assertSame(6, (int) $this->external->query('SELECT COUNT(*) FROM students')->fetchColumn());
    }

    public function test_single_tenant_mode_must_be_explicit_and_is_recorded(): void
    {
        $id = $this->discovered();
        $single = ['mode' => 'single_tenant', 'tables' => ['subjects' => ['enabled' => true, 'columns' => ['id', 'name'], 'scope' => ['type' => 'single_tenant']]]];

        $this->assertContains('single_tenant_unconfirmed', $this->codes($this->save($id, $single)));

        $single['single_tenant_confirmed'] = true;
        $r = $this->save($id, $single);
        $this->assertTrue($r->json('validation.valid'), json_encode($r->json('validation.errors')));
        $r->assertJsonPath('mapping.mode', 'single_tenant')->assertJsonPath('mapping.single_tenant_confirmed', true);

        $bad = $this->abcMapping();
        $bad['tables']['subjects'] = ['enabled' => true, 'columns' => ['id'], 'scope' => ['type' => 'single_tenant']];
        $this->assertContains('single_tenant_unconfirmed', $this->codes($this->save($id, $bad)));
    }

    public function test_preview_shows_only_the_selected_organizations_rows_with_sensitive_fields_masked(): void
    {
        $id = $this->discovered();
        $this->save($id, $this->abcMapping());
        $p = $this->api('POST', "db-connections/{$id}/preview")->assertOk();
        $tables = collect($p->json('tables'))->keyBy('table');

        $this->assertTrue($p->json('approvable'), json_encode($p->json('errors')));
        $this->assertSame(3, $tables['students']['count'], 'ABC School has 3 students; XYZ (2) and the other ABC (1) must not appear');
        $this->assertSame(2, $tables['teachers']['count']);
        $this->assertSame(3, $tables['attendance']['count'], 'attendance is scoped through its validated parent relationship');
        $this->assertSame('institute_id = 25', $tables['students']['filter']);
        $this->assertSame('ABC School', $p->json('source_organization.name'));

        foreach ($tables['students']['sample'] as $row) {
            $this->assertDoesNotMatchRegularExpression('/^(asha|ben|cara)@/', (string) $row['email'], 'the mailbox part must be masked');
            $this->assertStringContainsString('***@', (string) $row['email']);
        }

        $content = json_encode($p->json('tables'));
        $this->assertStringNotContainsString('Dev Shah', $content);
        $this->assertStringNotContainsString('Fay Kapoor', $content);
        $this->assertStringNotContainsString('"x1"', json_encode($tables['students']['sample']), 'password hashes are masked or excluded');
    }

    public function test_preview_flags_a_key_that_is_not_unique(): void
    {
        $id = $this->discovered();
        $m = $this->abcMapping();
        $m['tables']['students']['key_columns'] = ['class_id'];
        $this->save($id, $m);

        $p = $this->api('POST', "db-connections/{$id}/preview")->assertOk();
        $this->assertFalse($p->json('approvable'));
        $this->assertContains('duplicate_keys', array_column($p->json('errors'), 'code'));
    }

    public function test_a_watermark_with_null_values_blocks_approval(): void
    {
        $this->external->exec("INSERT INTO students (id, institute_id, name, updated_at) VALUES (9, 25, 'No Stamp', NULL)");
        $id = $this->discovered();
        $m = $this->abcMapping();
        $m['tables']['students']['watermark_column'] = 'updated_at';
        $this->save($id, $m);

        $p = $this->api('POST', "db-connections/{$id}/preview")->assertOk();
        $this->assertContains('watermark_has_nulls', array_column($p->json('errors'), 'code'));
        $this->assertFalse($p->json('approvable'));
    }

    public function test_approval_requires_confirmation_a_matching_preview_and_dies_when_the_mapping_changes(): void
    {
        $id = $this->discovered();
        $this->save($id, $this->abcMapping());

        $hash = $this->api('POST', "db-connections/{$id}/mapping/validate")->json('mapping_hash');
        $this->api('POST', "db-connections/{$id}/approve", ['confirm' => true, 'mapping_hash' => $hash])->assertStatus(422)->assertJsonPath('error', 'preview_required');

        $preview = $this->api('POST', "db-connections/{$id}/preview")->assertOk();
        $this->api('POST', "db-connections/{$id}/approve", ['confirm' => false, 'mapping_hash' => $preview->json('mapping_hash')])->assertStatus(422);
        $this->api('POST', "db-connections/{$id}/approve", ['confirm' => true, 'mapping_hash' => str_repeat('a', 64)])->assertStatus(409)->assertJsonPath('error', 'mapping_changed');

        $this->api('POST', "db-connections/{$id}/approve", ['confirm' => true, 'mapping_hash' => $preview->json('mapping_hash')])
            ->assertOk()->assertJsonPath('connection.mapping_status', 'approved');

        $m = $this->abcMapping();
        $m['tables']['students']['columns'] = ['id', 'name'];
        $this->save($id, $m);
        $this->api('GET', "db-connections/{$id}")->assertJsonPath('connection.mapping_status', 'draft');
        $this->api('POST', "db-connections/{$id}/sync")->assertStatus(409)->assertJsonPath('error', 'mapping_not_approved');
    }

    public function test_the_sync_refuses_a_mapping_whose_stored_hash_no_longer_matches(): void
    {
        $id = $this->approvedConnection();
        $row = DB::table('hpbrain_db_connections')->where('id', $id)->first();
        $mapping = json_decode($row->mapping, true);
        $mapping['source_organization']['value'] = '26';
        DB::table('hpbrain_db_connections')->where('id', $id)->update(['mapping' => json_encode($mapping)]);

        $this->api('POST', "db-connections/{$id}/sync")->assertStatus(202)->assertJsonPath('run.status', 'blocked');
        $this->assertSame([], $this->records(self::TENANT_A), 'a tampered mapping reads and writes nothing');
    }
}
