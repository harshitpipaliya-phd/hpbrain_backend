<?php

declare(strict_types=1);

namespace Tests\Feature\DatabaseConnector;

use App\Domain\DatabaseConnector\ConnectorException;
use App\Domain\DatabaseConnector\NetworkGuard;
use App\Domain\Storage\AwsSigV4;
use App\Domain\Storage\LocalFsGuard;
use App\Domain\Storage\S3Client;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Storage Connectors: Amazon S3 ('s3') and Local File System ('localfs').
 * Http::fake + faked DNS resolver + isolated temp dirs: no real network, no real AWS, no real DB.
 */
final class StorageConnectorsTest extends ConnectorTestCase
{
    private const AK = 'AKIAIOSFODNN7EXAMPLE';
    private const SK = 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY';

    /** @var \Closure(Request): mixed */
    private \Closure $upstream;

    /** @var array<string, array<int, string>> */
    private array $dns = [
        's3.example.com' => ['93.184.216.34'],
        'internal.example.com' => ['10.1.2.3'],
        'rebind.example.com' => ['93.184.216.34', '169.254.169.254'],
    ];

    private string $tempBase = '';

    protected function setUp(): void
    {
        parent::setUp();

        if (! Schema::hasTable('hpbrain_storage_connections')) {
            Schema::create('hpbrain_storage_connections', function ($t) {
                $t->string('id', 36)->primary();
                $t->string('tenant_id', 36);
                $t->string('service', 20);
                $t->string('name', 150);
                $t->text('config_json')->nullable();
                $t->text('secret_encrypted')->nullable();
                $t->text('sync_state_encrypted')->nullable();
                $t->string('status', 24)->default('untested');
                $t->string('status_message', 500)->nullable();
                $t->dateTime('last_sync_at')->nullable();
                $t->string('last_sync_status', 24)->nullable();
                $t->string('last_sync_message', 500)->nullable();
                $t->integer('record_count')->default(0);
                $t->string('created_by', 64);
                $t->timestamp('created_date')->nullable();
                $t->timestamp('updated_date')->nullable();
                $t->unique(['tenant_id', 'service', 'name']);
            });
        }

        $this->app['config']->set('queue.default', 'sync');
        $this->app->instance(NetworkGuard::class, new NetworkGuard(fn (string $h) => $this->dns[$h] ?? []));
        $this->upstream = fn () => Http::response($this->listXml([]), 200, ['Content-Type' => 'application/xml']);
        Http::fake(['*' => fn (Request $r) => ($this->upstream)($r)]);

        $this->tempBase = sys_get_temp_dir().DIRECTORY_SEPARATOR.'hpbrain_localfs_test_'.bin2hex(random_bytes(6));
        mkdir($this->tempBase, 0755, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tempBase);
        parent::tearDown();
    }

    private function removeDir(string $dir): void
    {
        if ($dir === '' || ! is_dir($dir)) {
            return;
        }

        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir.DIRECTORY_SEPARATOR.$item;
            if (is_link($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }

    /** @param array<int, array{key: string, lm: string, etag: string, size: int}> $objects */
    private function listXml(array $objects, bool $truncated = false, ?string $nextToken = null): string
    {
        $contents = '';
        foreach ($objects as $o) {
            $contents .= sprintf(
                '<Contents><Key>%s</Key><LastModified>%s</LastModified><ETag>&quot;%s&quot;</ETag><Size>%d</Size></Contents>',
                htmlspecialchars($o['key'], ENT_XML1),
                htmlspecialchars($o['lm'], ENT_XML1),
                htmlspecialchars($o['etag'], ENT_XML1),
                $o['size'],
            );
        }

        $tokenXml = $nextToken !== null ? '<NextContinuationToken>'.htmlspecialchars($nextToken, ENT_XML1).'</NextContinuationToken>' : '';

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<ListBucketResult xmlns="http://s3.amazonaws.com/doc/2006-03-01/">'
            .'<IsTruncated>'.($truncated ? 'true' : 'false').'</IsTruncated>'
            .$tokenXml
            .$contents
            .'</ListBucketResult>';
    }

    /** @return array<string, mixed> */
    private function s3Payload(array $over = []): array
    {
        return $over + [
            'service' => 's3',
            'name' => 'Prod Docs',
            'bucket' => 'acme-docs',
            'region' => 'us-east-1',
            'prefix' => 'policies/',
            'access_key_id' => self::AK,
            'secret_access_key' => self::SK,
        ];
    }

    private function createS3(array $over = [], string $tenant = self::TENANT_A): string
    {
        $r = $this->api('POST', 'storage-connections', $this->s3Payload($over), $tenant);
        $r->assertStatus(201);

        return (string) $r->json('connection.id');
    }

    private function conn(string $id): array
    {
        return (array) DB::table('hpbrain_storage_connections')->where('id', $id)->first();
    }

    // ---- AWS SigV4 deterministic & official vector tests ----------------------

    public function test_aws_sigv4_matches_official_test_vector_and_s3_canonical_request(): void
    {
        // Official AWS SigV4 test suite vector (get-vanilla-query-order-key-case)
        // Host: example.amazonaws.com, Date: 20150830T123600Z, Region: us-east-1, Service: service
        $dt = new \DateTimeImmutable('2015-08-30T12:36:00Z', new \DateTimeZone('UTC'));
        $built = AwsSigV4::buildCanonicalRequest(
            'GET',
            '/',
            ['Param2' => 'value2', 'Param1' => 'value1'],
            ['Host' => 'example.amazonaws.com', 'X-Amz-Date' => '20150830T123600Z'],
            AwsSigV4::EMPTY_PAYLOAD_HASH,
        );

        $expectedCanonical = "GET\n/\nParam1=value1&Param2=value2\nhost:example.amazonaws.com\nx-amz-date:20150830T123600Z\n\nhost;x-amz-date\n".AwsSigV4::EMPTY_PAYLOAD_HASH;
        $this->assertSame($expectedCanonical, $built['canonical_request']);

        $scope = AwsSigV4::credentialScope('20150830', 'us-east-1', 'service');
        $sts = AwsSigV4::stringToSign('20150830T123600Z', $scope, $built['canonical_request']);
        $expectedSts = "AWS4-HMAC-SHA256\n20150830T123600Z\n20150830/us-east-1/service/aws4_request\n".hash('sha256', $expectedCanonical);
        $this->assertSame($expectedSts, $sts);

        $key = AwsSigV4::signingKey('wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', '20150830', 'us-east-1', 'service');
        $sig = hash_hmac('sha256', $sts, $key);
        $this->assertSame('b97d918cfa904a5beff61c982a1b6f458b799221646efd99d3219ec94cdf2500', $sig);

        // Deterministic S3 ListObjectsV2 header signing check
        $headers = AwsSigV4::signHeaders(
            'GET',
            's3.us-east-1.amazonaws.com',
            '/acme-docs',
            ['list-type' => '2', 'prefix' => 'a b/file.txt', 'max-keys' => '1000'],
            'us-east-1',
            self::AK,
            self::SK,
            $dt,
        );

        $this->assertSame('20150830T123600Z', $headers['X-Amz-Date']);
        $this->assertSame(AwsSigV4::EMPTY_PAYLOAD_HASH, $headers['X-Amz-Content-Sha256']);
        $this->assertStringStartsWith('AWS4-HMAC-SHA256 Credential='.self::AK.'/20150830/us-east-1/s3/aws4_request, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature=', $headers['Authorization']);
        $this->assertSame('list-type=2&max-keys=1000&prefix=a%20b%2Ffile.txt', AwsSigV4::canonicalQueryString(['prefix' => 'a b/file.txt', 'list-type' => '2', 'max-keys' => '1000']));
    }

    public function test_s3_xml_parser_rejects_doctype_and_external_entities(): void
    {
        $client = app(S3Client::class);
        $xxe = '<?xml version="1.0"?><!DOCTYPE foo [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><ListBucketResult><IsTruncated>false</IsTruncated><Contents><Key>&xxe;</Key></Contents></ListBucketResult>';

        $this->expectException(ConnectorException::class);
        $client->parseListXml($xxe);
    }

    // ---- Migration pending, permissions, tenant isolation, secrets -----------

    public function test_migration_pending_degrades_cleanly_to_409(): void
    {
        Schema::drop('hpbrain_storage_connections');

        $this->api('GET', 'storage-connections')->assertStatus(409)->assertJsonPath('error', 'migration_pending');
        $this->api('POST', 'storage-connections', $this->s3Payload())->assertStatus(409)->assertJsonPath('error', 'migration_pending');
    }

    public function test_s3_validation_secrets_and_tenant_isolation(): void
    {
        foreach ([
            ['bucket' => 'AB', 'err' => 'bucket'],
            ['bucket' => '192.168.1.1', 'err' => 'bucket'],
            ['region' => 'US_EAST_1', 'err' => 'region'],
            ['prefix' => '../secret', 'err' => 'prefix'],
            ['endpoint' => 'http://s3.example.com', 'err' => 'endpoint'],
            ['endpoint' => 'https://user:pw@s3.example.com', 'err' => 'endpoint'],
            ['secret_access_key' => 'short', 'err' => 'secret_access_key'],
        ] as $case) {
            $err = $case['err'];
            unset($case['err']);
            $this->api('POST', 'storage-connections', $this->s3Payload($case))->assertStatus(422)->assertJsonValidationErrors([$err]);
        }

        $id = $this->createS3();
        $row = $this->conn($id);
        $this->assertStringNotContainsString(self::SK, $row['secret_encrypted']);
        $this->assertSame(self::SK, app('encrypter')->decryptString($row['secret_encrypted']));

        $show = $this->api('GET', "storage-connections/{$id}")->assertOk();
        $this->assertTrue($show->json('connection.config.has_secret'));
        $this->assertStringNotContainsString(self::SK, $show->getContent());

        // PUT without secret keeps the sealed secret
        $this->api('PUT', "storage-connections/{$id}", ['name' => 'Prod Docs Renamed'])->assertOk();
        $this->assertSame(self::SK, app('encrypter')->decryptString($this->conn($id)['secret_encrypted']));

        // Cross-tenant isolation & viewer permission check
        $this->api('GET', 'storage-connections', [], self::TENANT_B)->assertOk()->assertJsonCount(0, 'connections');
        foreach ([['GET', ''], ['PUT', ''], ['DELETE', ''], ['POST', '/test'], ['POST', '/sync']] as [$m, $suffix]) {
            $this->api($m, "storage-connections/{$id}{$suffix}", $m === 'PUT' ? ['name' => 'x'] : [], self::TENANT_B)->assertStatus(404);
        }

        $this->api('GET', 'storage-connections', [], self::TENANT_A, 'viewer')->assertStatus(403);
        $this->api('POST', 'storage-connections', $this->s3Payload(['name' => 'v']), self::TENANT_A, 'viewer')->assertStatus(403);
    }

    // ---- S3 SSRF, redirects, 429 sleeper -------------------------------------

    public function test_s3_custom_endpoint_enforces_network_guard_and_blocks_redirects(): void
    {
        foreach (['https://10.0.0.5', 'https://127.0.0.1:9000', 'https://169.254.169.254'] as $i => $ep) {
            $this->api('POST', 'storage-connections', $this->s3Payload(['name' => 'ip'.$i, 'endpoint' => $ep]))->assertStatus(422);
        }

        foreach (['internal.example.com', 'rebind.example.com'] as $host) {
            $id = $this->createS3(['name' => $host, 'endpoint' => 'https://'.$host]);
            $res = $this->api('POST', "storage-connections/{$id}/test")->assertOk();
            $res->assertJsonPath('ok', false);
            $this->assertContains($res->json('error'), ['host_private', 'host_blocked']);
        }
        Http::assertNothingSent();

        // Redirects are not followed
        $id = $this->createS3(['name' => 'custom-ok', 'endpoint' => 'https://s3.example.com']);
        $this->upstream = fn () => Http::response('', 302, ['Location' => 'https://169.254.169.254/latest']);
        $this->api('POST', "storage-connections/{$id}/test")->assertOk()->assertJsonPath('ok', false)->assertJsonPath('error', 's3_redirect');
    }

    public function test_s3_client_retries_429_using_injectable_sleeper_and_never_leaks_secret(): void
    {
        $sleeps = [];
        $client = (new S3Client(app(NetworkGuard::class)))->withSleeper(function (int $s) use (&$sleeps): void {
            $sleeps[] = $s;
        });
        $this->app->instance(S3Client::class, $client);

        $calls = 0;
        $this->upstream = function () use (&$calls) {
            $calls++;
            if ($calls === 1) {
                return Http::response('', 429, ['Retry-After' => '2']);
            }

            return Http::response($this->listXml([['key' => 'policies/readme.txt', 'lm' => '2026-01-01T00:00:00Z', 'etag' => 'e1', 'size' => 12]]), 200);
        };

        $id = $this->createS3(['name' => 'retry-test']);
        $res = $this->api('POST', "storage-connections/{$id}/test")->assertOk();
        $res->assertJsonPath('ok', true)->assertJsonPath('object_count_in_page', 1);
        $this->assertSame([2], $sleeps);

        // Transport exception never leaks secret
        $this->upstream = function () {
            throw new ConnectionException('cURL error: Authorization secret='.self::SK);
        };
        $fail = $this->api('POST', "storage-connections/{$id}/test")->assertOk();
        $fail->assertJsonPath('ok', false)->assertJsonPath('error', 's3_unreachable');
        $this->assertStringNotContainsString(self::SK, $fail->getContent());
    }

    // ---- S3 sync, excerpts, caps, incremental --------------------------------

    public function test_s3_sync_indexes_text_excerpts_skips_binary_bodies_and_runs_incrementally(): void
    {
        $id = $this->createS3(['prefix' => '']);
        $fetched = [];

        $objects = [
            ['key' => 'docs/handbook.html', 'lm' => '2026-02-01T10:00:00Z', 'etag' => 'etag1', 'size' => 64],
            ['key' => 'docs/report.pdf', 'lm' => '2026-02-01T10:00:00Z', 'etag' => 'etag2', 'size' => 50000],
            ['key' => 'docs/huge.txt', 'lm' => '2026-02-01T10:00:00Z', 'etag' => 'etag3', 'size' => 3 * 1024 * 1024],
        ];

        $this->upstream = function (Request $r) use (&$objects, &$fetched) {
            // Self-Evolving KG: a text-eligible object (handbook.html below)
            // now also triggers a semantic-match embedding call against
            // Gemini for its extracted entity — a different host entirely,
            // not an S3 GetObject, so it must not be counted in $fetched
            // (which this test uses specifically to assert exactly which S3
            // objects were fetched).
            if (parse_url($r->url(), PHP_URL_HOST) === 'generativelanguage.googleapis.com') {
                return Http::response(['embedding' => ['values' => [0.0]]], 200);
            }

            $path = parse_url($r->url(), PHP_URL_PATH) ?: '';
            if ($path === '/acme-docs') {
                return Http::response($this->listXml($objects), 200);
            }
            $fetched[] = $path;

            return Http::response('<h1>Policy</h1><script>evil()</script><p>Leave rules apply.</p>', 200);
        };

        $this->api('POST', "storage-connections/{$id}/sync")->assertStatus(202);
        $c = $this->conn($id);
        $this->assertSame('success', $c['last_sync_status']);
        $this->assertSame(3, (int) $c['record_count']);
        // Only handbook.html was fetched with GetObject; PDF & >2MB txt were metadata-only!
        // It appears twice: commit()'s own pass, then a second full read by
        // StorageConnectorService::enrichBatch() (Self-Evolving KG) — per
        // IngestionBatch's own docblock, a stream-backed batch's rows() may
        // legitimately be called more than once, each call re-reading the
        // source; this is that accepted cost made concrete, not a bug.
        $this->assertSame(['/acme-docs/docs/handbook.html', '/acme-docs/docs/handbook.html'], $fetched);

        $recs = $this->records(self::TENANT_A, 's3_%');
        $this->assertCount(3, $recs);
        $htmlRec = collect($recs)->firstWhere('natural_key', 'obj:docs/handbook.html');
        $payload = json_decode((string) $htmlRec['payload'], true);
        $this->assertStringContainsString('Leave rules apply.', $payload['text']);
        $this->assertStringNotContainsString('evil()', $payload['text']);

        // Second sync with unchanged objects skips all GetObject calls
        $fetched = [];
        $this->api('POST', "storage-connections/{$id}/sync")->assertStatus(202);
        $this->assertSame([], $fetched);
        $this->assertStringContainsString('3 unchanged', (string) $this->conn($id)['last_sync_message']);

        // Third sync with changed ETag on handbook.html re-fetches and upserts without duplicates
        $objects[0]['etag'] = 'etag1-v2';
        $this->api('POST', "storage-connections/{$id}/sync")->assertStatus(202);
        $this->assertSame(['/acme-docs/docs/handbook.html', '/acme-docs/docs/handbook.html'], $fetched);
        $this->assertCount(3, $this->records(self::TENANT_A, 's3_%'));
    }

    public function test_s3_max_objects_cap_does_not_advance_checkpoint(): void
    {
        config(['brain.storage.max_objects' => 2]);
        $id = $this->createS3(['prefix' => '']);

        $objects = [
            ['key' => 'a.txt', 'lm' => '2026-02-01T00:00:00Z', 'etag' => 'e1', 'size' => 5],
            ['key' => 'b.txt', 'lm' => '2026-02-01T00:00:00Z', 'etag' => 'e2', 'size' => 5],
            ['key' => 'c.txt', 'lm' => '2026-02-01T00:00:00Z', 'etag' => 'e3', 'size' => 5],
        ];
        $this->upstream = function (Request $r) use ($objects) {
            return (parse_url($r->url(), PHP_URL_PATH) === '/acme-docs')
                ? Http::response($this->listXml($objects), 200)
                : Http::response('hello', 200);
        };

        $this->api('POST', "storage-connections/{$id}/sync")->assertStatus(202);
        $c = $this->conn($id);
        $this->assertSame(2, (int) $c['record_count']);
        $this->assertNull($c['sync_state_encrypted']);
        $this->assertStringContainsString('limit of 2 objects', (string) $c['last_sync_message']);
    }

    // ---- Local File System security, traversal, symlink escape, sync ---------

    public function test_localfs_roots_and_path_traversal_rejection(): void
    {
        $allowedRoot = $this->tempBase.DIRECTORY_SEPARATOR.'allowed';
        $sub = $allowedRoot.DIRECTORY_SEPARATOR.'reports';
        mkdir($sub, 0755, true);
        file_put_contents($sub.DIRECTORY_SEPARATOR.'notes.txt', 'Quarterly summary');

        config(['brain.local_fs.roots' => ['corp' => $allowedRoot, 'missing_root' => $this->tempBase.DIRECTORY_SEPARATOR.'nope']]);

        $rootsRes = $this->api('GET', 'storage-connections/roots')->assertOk();
        $roots = $rootsRes->json('roots');
        $this->assertCount(2, $roots);
        $this->assertSame('corp', $roots[0]['name']);
        $this->assertTrue($roots[0]['available']);
        $this->assertFalse($roots[1]['available']);
        // Never leak full server path
        $this->assertStringNotContainsString($this->tempBase, $rootsRes->getContent());

        foreach ([
            ['root' => 'unknown', 'subpath' => '', 'err' => 'root'],
            ['root' => 'corp', 'subpath' => '../etc', 'err' => 'subpath'],
            ['root' => 'corp', 'subpath' => 'reports/../../secret', 'err' => 'subpath'],
            ['root' => 'corp', 'subpath' => "reports\0evil", 'err' => 'subpath'],
            ['root' => 'corp', 'subpath' => 'C:\\Windows\\System32', 'err' => 'subpath'],
            ['root' => 'corp', 'subpath' => '\\\\server\\share', 'err' => 'subpath'],
            ['root' => 'corp', 'subpath' => '/etc/passwd', 'err' => 'subpath'],
            ['root' => 'corp', 'subpath' => 'reports\\nested', 'err' => 'subpath'],
        ] as $case) {
            $this->api('POST', 'storage-connections', [
                'service' => 'localfs',
                'name' => 'bad-'.bin2hex(random_bytes(3)),
                'root' => $case['root'],
                'subpath' => $case['subpath'],
            ])->assertStatus(422)->assertJsonValidationErrors([$case['err']]);
        }
    }

    public function test_localfs_symlink_escapes_are_blocked_and_sync_is_incremental(): void
    {
        $allowedRoot = $this->tempBase.DIRECTORY_SEPARATOR.'allowed';
        $outside = $this->tempBase.DIRECTORY_SEPARATOR.'outside';
        $docs = $allowedRoot.DIRECTORY_SEPARATOR.'docs';
        mkdir($docs, 0755, true);
        mkdir($outside, 0755, true);

        file_put_contents($docs.DIRECTORY_SEPARATOR.'memo.md', "# Ops Memo\nAll systems normal.");
        file_put_contents($docs.DIRECTORY_SEPARATOR.'deck.pdf', '%PDF-1.4 binary');
        $secretFile = $outside.DIRECTORY_SEPARATOR.'secret.txt';
        file_put_contents($secretFile, 'TOP_SECRET_OUTSIDE_ROOT');

        $linkDir = $allowedRoot.DIRECTORY_SEPARATOR.'escape_dir';
        $linkFile = $docs.DIRECTORY_SEPARATOR.'escape_file.txt';
        $symlinksCreated = @symlink($outside, $linkDir) && @symlink($secretFile, $linkFile);

        config(['brain.local_fs.roots' => ['corp' => $allowedRoot]]);

        if ($symlinksCreated) {
            // Directory symlink pointing outside root is rejected with 422 path_escape
            $this->api('POST', 'storage-connections', [
                'service' => 'localfs',
                'name' => 'Escape Dir',
                'root' => 'corp',
                'subpath' => 'escape_dir',
            ])->assertStatus(422)->assertJsonPath('error', 'path_escape');

            // Direct guard check on escaping file symlink throws path_escape
            $guard = app(LocalFsGuard::class);
            $realRoot = realpath($allowedRoot);
            $this->assertNotFalse($realRoot);
            try {
                $guard->readSafeFile($realRoot, $linkFile, 1024);
                $this->fail('Expected path_escape exception for escaping symlink.');
            } catch (ConnectorException $e) {
                $this->assertSame('path_escape', $e->errorCode);
            }
        }

        // Valid subfolder connection succeeds and skips any escaping file symlinks
        $create = $this->api('POST', 'storage-connections', [
            'service' => 'localfs',
            'name' => 'Corporate Docs',
            'root' => 'corp',
            'subpath' => 'docs',
        ])->assertStatus(201);
        $id = (string) $create->json('connection.id');

        $test = $this->api('POST', "storage-connections/{$id}/test")->assertOk();
        $test->assertJsonPath('ok', true)->assertJsonPath('file_count_in_sample', 2);

        $this->api('POST', "storage-connections/{$id}/sync")->assertStatus(202);
        $recs = $this->records(self::TENANT_A, 'localfs_%');
        $this->assertCount(2, $recs);
        $this->assertStringNotContainsString('TOP_SECRET_OUTSIDE_ROOT', json_encode($recs));

        $memoRec = collect($recs)->firstWhere('natural_key', 'file:memo.md');
        $memoPayload = json_decode((string) $memoRec['payload'], true);
        $this->assertStringContainsString('All systems normal.', $memoPayload['text']);

        $pdfRec = collect($recs)->firstWhere('natural_key', 'file:deck.pdf');
        $pdfPayload = json_decode((string) $pdfRec['payload'], true);
        $this->assertSame('', $pdfPayload['text']);

        // Second sync with unchanged mtime+size ingests 0 rows
        $this->api('POST', "storage-connections/{$id}/sync")->assertStatus(202);
        $this->assertStringContainsString('2 unchanged', (string) $this->conn($id)['last_sync_message']);

        // Atomic sync claim rejects concurrent run with 409 sync_active
        DB::table('hpbrain_storage_connections')->where('id', $id)->update([
            'last_sync_status' => 'running',
            'updated_date' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->api('POST', "storage-connections/{$id}/sync")->assertStatus(409)->assertJsonPath('error', 'sync_active');
    }
}
