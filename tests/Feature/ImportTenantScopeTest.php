<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\Jwt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Tests\Support\BuildsBrainSchema;
use Tests\TestCase;

/**
 * Cross-tenant paths in the imports API that the route-segment matrix cannot see:
 *  - GET imports/{t}/{id}/logs looked the job up under a hardcoded 'platform'
 *    tenant, never the caller's;
 *  - POST imports/preview|validate opened any server-side file path the client
 *    supplied, including another tenant's uploads under ingestion/<tenant>/.
 */
final class ImportTenantScopeTest extends TestCase
{
    use \Tests\Support\SeedsEntityMappings;
    use BuildsBrainSchema;

    private const HOME = 'tenant-alpha';
    private const FOREIGN = 'tenant-beta';

    protected function setUp(): void
    {
        parent::setUp();
        $this->buildBrainSchema();

        if (! Schema::hasTable('institute_detail')) {
            Schema::create('institute_detail', function ($t) {
                $t->string('sub_institute_id');
                $t->timestamp('deleted_at')->nullable();
            });
        }

        foreach ([self::HOME, self::FOREIGN] as $t) {
            DB::table('institute_detail')->insert(['sub_institute_id' => $t, 'deleted_at' => null]);
        }
        $this->installEntityMappings([self::HOME, self::FOREIGN]);

        Storage::fake('local');
    }

    private function auth(): array
    {
        return ['Authorization' => 'Bearer '.Jwt::issueAccess([
            'id' => 'user-admin', 'tenantId' => self::HOME, 'role' => 'tenant_admin',
        ])];
    }

    private function job(string $id, string $tenant): void
    {
        DB::table('hpbrain_import_jobs')->insert([
            'id' => $id, 'tenant_id' => $tenant, 'import_type' => 'csv', 'entity_type' => 'person',
            'status' => 'completed', 'total_rows' => 1, 'processed_rows' => 1,
            'success_count' => 0, 'error_count' => 1, 'duplicate_count' => 0,
            'started_by' => 't', 'created_date' => '2026-06-01 09:00:00',
        ]);
        DB::table('hpbrain_import_logs')->insert([
            'id' => 'log-'.$id, 'tenant_id' => $tenant, 'import_job_id' => $id,
            'row_number' => 1, 'action' => 'error', 'error_message' => 'secret-of-'.$tenant,
        ]);
    }

    public function test_logs_return_the_callers_own_job_and_nothing_of_another_tenants(): void
    {
        $this->job('job-home', self::HOME);
        $this->job('job-foreign', self::FOREIGN);

        $own = $this->withHeaders($this->auth())->getJson('/api/v1/imports/'.self::HOME.'/job-home/logs');
        $own->assertOk();
        self::assertCount(1, $own->json());

        $other = $this->withHeaders($this->auth())->getJson('/api/v1/imports/'.self::HOME.'/job-foreign/logs');
        $other->assertOk();
        self::assertSame([], $other->json());
        self::assertStringNotContainsString('secret-of-'.self::FOREIGN, (string) $other->getContent());
    }

    public function test_preview_reads_own_upload_but_refuses_another_tenants_file(): void
    {
        Storage::disk('local')->put('ingestion/'.self::HOME.'/own.csv', "name\nAda\n");
        Storage::disk('local')->put('ingestion/'.self::FOREIGN.'/theirs.csv', "name\nsecret-person\n");

        $own = $this->withHeaders($this->auth())->postJson('/api/v1/imports/preview', [
            'file_path' => Storage::disk('local')->path('ingestion/'.self::HOME.'/own.csv'),
            'entity_type' => 'person',
        ]);
        $own->assertOk();
        self::assertSame(1, $own->json('total'));

        $foreign = $this->withHeaders($this->auth())->postJson('/api/v1/imports/preview', [
            'file_path' => Storage::disk('local')->path('ingestion/'.self::FOREIGN.'/theirs.csv'),
            'entity_type' => 'person',
        ]);
        self::assertFalse($foreign->json('valid'));
        self::assertStringNotContainsString('secret-person', (string) $foreign->getContent());

        $traversal = $this->withHeaders($this->auth())->postJson('/api/v1/imports/validate', [
            'file_path' => Storage::disk('local')->path('ingestion/'.self::HOME.'/../'.self::FOREIGN.'/theirs.csv'),
            'entity_type' => 'person',
        ]);
        self::assertFalse($traversal->json('valid'));
    }

    public function test_legacy_process_endpoint_cannot_mark_a_job_successful_without_an_import(): void
    {
        $this->job('job-not-processable', self::HOME);

        $this->withHeaders($this->auth())
            ->postJson('/api/v1/imports/'.self::HOME.'/job-not-processable/process')
            ->assertStatus(410)
            ->assertJson(['error' => 'import_processing_unavailable']);

        $job = DB::table('hpbrain_import_jobs')->where('id', 'job-not-processable')->first();
        self::assertSame('completed', $job->status);
        self::assertSame(0, (int) $job->success_count);
    }
}
