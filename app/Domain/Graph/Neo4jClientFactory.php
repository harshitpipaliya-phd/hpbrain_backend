<?php

declare(strict_types=1);

namespace App\Domain\Graph;

use InvalidArgumentException;
use Laudis\Neo4j\Authentication\Authenticate;
use Laudis\Neo4j\ClientBuilder;
use Laudis\Neo4j\Contracts\ClientInterface;
use Throwable;

/**
 * Centralized, lazy Neo4j ClientInterface factory for EB, G2G, and K-12.
 *
 * Never falls back to another product's credentials when a product's
 * configuration is missing.
 */
final class Neo4jClientFactory
{
    /** @var array<string, string> */
    private const PRODUCT_CONFIG_MAP = [
        'EB' => 'graph.neo4j',
        'G2G' => 'graph.neo4j_g2g',
        'K-12' => 'graph.neo4j_k12',
    ];

    /** @var array<string, ClientInterface> */
    private array $clients = [];

    /**
     * Resolve a lazy Neo4j client for the given product ('EB', 'G2G', 'K-12').
     *
     * Returns null if required credentials are missing or client creation fails.
     *
     * @throws InvalidArgumentException when an unknown product is requested
     */
    public function forProduct(?string $product): ?ClientInterface
    {
        $key = $product ?? 'EB';
        if (! isset(self::PRODUCT_CONFIG_MAP[$key])) {
            throw new InvalidArgumentException(sprintf('Unsupported product "%s". Expected one of: EB, G2G, K-12.', $key));
        }

        if (isset($this->clients[$key])) {
            return $this->clients[$key];
        }

        $configPath = self::PRODUCT_CONFIG_MAP[$key];
        $cfg = function_exists('config') ? config($configPath, []) : [];
        if (! is_array($cfg)) {
            return null;
        }

        $uri = (string) ($cfg['uri'] ?? '');
        $username = (string) ($cfg['username'] ?? '');
        $password = (string) ($cfg['password'] ?? '');

        if ($uri === '' || $username === '' || $password === '') {
            return null;
        }

        try {
            $client = ClientBuilder::create()
                ->withDriver('bolt', $uri, Authenticate::basic($username, $password))
                ->build();

            $this->clients[$key] = $client;

            return $client;
        } catch (Throwable) {
            return null;
        }
    }
}
