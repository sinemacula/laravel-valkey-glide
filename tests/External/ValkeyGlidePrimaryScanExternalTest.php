<?php

declare(strict_types = 1);

namespace Tests\External;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use SineMacula\Valkey\Connections\ValkeyGlideConnection;
use SineMacula\Valkey\Connectors\ValkeyGlideConnector;
use Tests\External\Concerns\ConnectsToTestServers;

/**
 * External checks that the cache tag scans read the primary on a connection
 * that reads from replicas.
 *
 * @author      Ben Carey <bdmc@sinemacula.co.uk>
 * @copyright   2026 Sine Macula Limited.
 *
 * @internal
 */
#[CoversClass(ValkeyGlideConnection::class)]
#[Group('external')]
final class ValkeyGlidePrimaryScanExternalTest extends TestCase
{
    use ConnectsToTestServers;

    /** @var int Members of the scanned sorted set, enough for several pages. */
    private const int MEMBERS = 500;

    /** @var int The COUNT hint of each page. */
    private const int PAGE = 50;

    /**
     * Ensure extension preconditions are met before each external test.
     *
     * @return void
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->assertExtensionIsLoaded();
    }

    /**
     * Verify every page of both scans is one command sent to the primary, and
     * that together they give every member and the key.
     *
     * @return void
     *
     * @throws \Throwable
     */
    #[Test]
    public function scansReadThePrimaryWhateverTheReadFrom(): void
    {
        $connection = $this->connectReadingFromTheReplica();
        $primary    = $this->connectTo(self::STANDALONE);
        $key        = $this->uniqueName('primary-scan');

        foreach (range(1, self::MEMBERS) as $member) {
            $primary->command('zadd', [$key, $member, 'm' . $member]);
        }

        try {
            $before = self::callsTo($primary, 'zcard');

            $connection->command('zcard', [$key]);

            self::assertSame($before, self::callsTo($primary, 'zcard'), 'An ordinary read must go to the replica.');

            $before          = self::callsTo($primary, 'zscan');
            [$pages, $found] = self::scanAll(static fn (string $cursor): array => $connection->zscanOnPrimary($key, $cursor, self::PAGE));

            self::assertCount(self::MEMBERS, array_unique($found));
            self::assertGreaterThan(1, $pages);
            self::assertSame($pages, self::callsTo($primary, 'zscan') - $before);

            $before          = self::callsTo($primary, 'scan');
            [$pages, $found] = self::scanAll(static fn (string $cursor): array => $connection->scanOnPrimary($cursor, $key, self::PAGE, 'zset'));

            self::assertSame([$key], $found);
            self::assertSame($pages, self::callsTo($primary, 'scan') - $before);
        } finally {
            $primary->command('del', [$key]);
            $primary->disconnect();
            $connection->disconnect();
        }
    }

    /**
     * Connect to the standalone server and its replica, reading from the
     * replica, or skip the test when no replica is configured.
     *
     * @return \SineMacula\Valkey\Connections\ValkeyGlideConnection
     *
     * @throws \SineMacula\Valkey\Exceptions\ConnectionException
     */
    private function connectReadingFromTheReplica(): ValkeyGlideConnection
    {
        $host = getenv('VALKEY_GLIDE_TEST_REPLICA_HOST');
        $port = getenv('VALKEY_GLIDE_TEST_REPLICA_PORT');

        if (!is_string($host) || $host === '' || !is_string($port) || !is_numeric($port)) {
            self::markTestSkipped('Set VALKEY_GLIDE_TEST_REPLICA_HOST and VALKEY_GLIDE_TEST_REPLICA_PORT to run the replica cases.');
        }

        $config = $this->standaloneConfig();
        $config += ['addresses' => [['host' => $config['host'], 'port' => $config['port']], ['host' => $host, 'port' => (int) $port]], 'read_from' => 'prefer_replica'];

        return (new ValkeyGlideConnector)->connect($config, []);
    }

    /**
     * Scan from cursor '0' until it is '0' again, giving the pages read and
     * what they hold.
     *
     * @param  \Closure(string): array{string, array<int, string>}  $scan
     * @return array{int, list<string>}
     */
    private static function scanAll(\Closure $scan): array
    {
        $cursor = '0';
        $pages  = 0;
        $found  = [];

        do {
            [$cursor, $page] = $scan($cursor);
            $found           = [...$found, ...array_values($page)];
            $pages++;
        } while ($cursor !== '0');

        return [$pages, $found];
    }

    /**
     * Count the calls of a command the connection's server has run.
     *
     * @param  \SineMacula\Valkey\Connections\ValkeyGlideConnection  $connection
     * @param  string  $command
     * @return int
     *
     * @throws \Throwable
     */
    private static function callsTo(ValkeyGlideConnection $connection, string $command): int
    {
        $stats = $connection->executeRaw(['INFO', 'commandstats']);

        self::assertIsString($stats);

        return preg_match('/^cmdstat_' . $command . ':calls=(\d+)/m', $stats, $matches) === 1 ? (int) $matches[1] : 0;
    }
}
