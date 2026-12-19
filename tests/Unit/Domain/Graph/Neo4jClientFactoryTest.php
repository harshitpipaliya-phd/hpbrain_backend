<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Graph;

use App\Domain\Graph\Neo4jClientFactory;
use InvalidArgumentException;
use Tests\TestCase;

final class Neo4jClientFactoryTest extends TestCase
{
    public function test_unknown_product_throws_invalid_argument_exception(): void
    {
        $factory = new Neo4jClientFactory();

        $this->expectException(InvalidArgumentException::class);
        $factory->forProduct('UNKNOWN');
    }

    public function test_missing_credentials_returns_null_without_fallback(): void
    {
        config()->set('graph.neo4j', ['uri' => '', 'username' => '', 'password' => '', 'database' => 'neo4j']);
        config()->set('graph.neo4j_g2g', ['uri' => '', 'username' => '', 'password' => '', 'database' => 'neo4j']);
        config()->set('graph.neo4j_k12', ['uri' => '', 'username' => '', 'password' => '', 'database' => 'neo4j']);

        $factory = new Neo4jClientFactory();

        self::assertNull($factory->forProduct('EB'));
        self::assertNull($factory->forProduct('G2G'));
        self::assertNull($factory->forProduct('K-12'));
    }
}
