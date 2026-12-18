<?php

declare(strict_types=1);

namespace App\Domain\DatabaseConnector;

/**
 * SSRF defence for database connection setup.
 *
 * A "database host" field is an instruction to open a TCP connection from OUR
 * server. Unchecked, it turns the connector into a port scanner for the internal
 * network and a reader of cloud-metadata endpoints. So:
 *
 *  1. The host must look like a hostname or an IP literal (no URL, no userinfo).
 *  2. It is RESOLVED HERE, and EVERY returned address must be public. One private
 *     answer among several public ones is still a rejection — the resolver, not
 *     the attacker, picks which address the driver would use.
 *  3. The caller connects to the address validated here, not to the name again,
 *     which is what defeats DNS rebinding (the name resolving public for the
 *     check and private for the connect).
 *  4. Private destinations are reachable only through an OPERATOR allowlist
 *     (config / env), never through a request field. Link-local (cloud
 *     metadata), unspecified and multicast ranges are never allowable.
 */
final class NetworkGuard
{
    /** Never reachable, allowlist or not. */
    private const ALWAYS_BLOCKED = [
        '0.0.0.0/8', '169.254.0.0/16', '224.0.0.0/4', '240.0.0.0/4', '255.255.255.255/32',
        '::/128', 'fe80::/10', 'ff00::/8', 'fd00:ec2::/32', '64:ff9b::/96', '2002::/16',
    ];

    /** Private / internal — reachable only through the operator allowlist. */
    private const PRIVATE = [
        '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16', '100.64.0.0/10', '192.0.0.0/24',
        '192.0.2.0/24', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24',
        'fc00::/7', '2001:db8::/32', '::/96',
    ];

    private const LOOPBACK = ['127.0.0.0/8', '::1/128'];

    /** @var (callable(string): array<int, string>)|null test seam: replaces DNS (never set in production code) */
    private $resolver;

    /** @param (callable(string): array<int, string>)|null $resolver */
    public function __construct(?callable $resolver = null)
    {
        $this->resolver = $resolver;
    }

    /**
     * @return string the validated IP address to connect to
     *
     * @throws ConnectorException
     */
    public function assertAllowed(string $host, int $port): string
    {
        $host = trim($host);

        if (! $this->looksLikeHost($host)) {
            throw new ConnectorException('invalid_host', 'The host must be a plain hostname or IP address.');
        }

        if ($port < 1 || $port > 65535 || in_array($port, (array) config('brain.db_connector.blocked_ports', []), true)) {
            throw new ConnectorException('invalid_port', 'That port is not allowed for a database connection.');
        }

        $ips = $this->resolve($host);

        if ($ips === []) {
            throw new ConnectorException('host_unresolvable', 'The host name could not be resolved.');
        }

        foreach ($ips as $ip) {
            $this->assertPublicOrAllowed($ip, $host);
        }

        return $ips[0];
    }

    /** @return array<int, string> */
    private function resolve(string $host): array
    {
        $literal = trim($host, '[]');

        if (filter_var($literal, FILTER_VALIDATE_IP)) {
            return [$this->unwrapMapped($literal)];
        }

        if ($this->resolver !== null) {
            return array_values(array_unique(array_map(fn ($ip) => $this->unwrapMapped((string) $ip), (array) ($this->resolver)($host))));
        }

        $ips = [];

        foreach (@dns_get_record($host, DNS_A | DNS_AAAA) ?: [] as $record) {
            $ip = $record['ip'] ?? $record['ipv6'] ?? null;

            if (is_string($ip)) {
                $ips[] = $this->unwrapMapped($ip);
            }
        }

        if ($ips === []) {
            // dns_get_record is unavailable on some platforms; fall back to A records.
            foreach (@gethostbynamel($host) ?: [] as $ip) {
                $ips[] = $ip;
            }
        }

        return array_values(array_unique($ips));
    }

    private function assertPublicOrAllowed(string $ip, string $host): void
    {
        if ($this->inAny($ip, self::ALWAYS_BLOCKED)) {
            throw new ConnectorException('host_blocked', 'That destination is a reserved or metadata address and can never be used.');
        }

        $hostAllowed = in_array(strtolower($host), array_map('strtolower', (array) config('brain.db_connector.allowed_hosts', [])), true);
        $cidrAllowed = $this->inAny($ip, (array) config('brain.db_connector.allowed_cidrs', []));

        if ($this->inAny($ip, self::LOOPBACK)) {
            if (config('brain.db_connector.allow_loopback') === true || $hostAllowed || $cidrAllowed) {
                return;
            }

            throw new ConnectorException('host_blocked', 'Loopback destinations are not allowed.');
        }

        if ($this->inAny($ip, self::PRIVATE)) {
            if ($hostAllowed || $cidrAllowed) {
                return;
            }

            throw new ConnectorException(
                'host_private',
                'Private-network destinations are not allowed from this server. Ask your administrator to allowlist the network (see the deployment guide) or expose the database through a public, firewalled endpoint.',
            );
        }

        // Anything that is neither private nor reserved is public. Reserved
        // blocks not listed above are caught by the PHP range filter.
        if (! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_RES_RANGE) && ! $hostAllowed && ! $cidrAllowed) {
            throw new ConnectorException('host_blocked', 'That destination is a reserved address.');
        }
    }

    private function looksLikeHost(string $host): bool
    {
        if ($host === '' || strlen($host) > 253) {
            return false;
        }

        if (filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            return true;
        }

        // RFC-1123 labels only: no scheme, path, port, userinfo, whitespace, quotes.
        return (bool) preg_match('/^(?=.{1,253}$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/i', $host);
    }

    /** ::ffff:10.0.0.1 is 10.0.0.1 — never let the mapped form slip past the v4 ranges. */
    private function unwrapMapped(string $ip): string
    {
        $packed = @inet_pton($ip);

        if ($packed !== false && strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return inet_ntop(substr($packed, 12)) ?: $ip;
        }

        return $ip;
    }

    /** @param array<int, string> $cidrs */
    private function inAny(string $ip, array $cidrs): bool
    {
        foreach ($cidrs as $cidr) {
            if ($this->inCidr($ip, trim((string) $cidr))) {
                return true;
            }
        }

        return false;
    }

    private function inCidr(string $ip, string $cidr): bool
    {
        if ($cidr === '') {
            return false;
        }

        [$net, $bits] = array_pad(explode('/', $cidr, 2), 2, null);
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton((string) $net);

        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }

        $bits = $bits === null ? strlen($ipBin) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        $rest = $bits % 8;

        if ($bytes > 0 && substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }

        if ($rest === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $rest)) & 0xFF;

        return (ord($ipBin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask);
    }
}
