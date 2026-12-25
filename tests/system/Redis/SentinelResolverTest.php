<?php

declare(strict_types=1);

/**
 * This file is part of CodeIgniter 4 framework.
 *
 * (c) CodeIgniter Foundation <admin@codeigniter.com>
 *
 * For the full copyright and license information, please view
 * the LICENSE file that was distributed with this source code.
 */

namespace CodeIgniter\Redis;

use CodeIgniter\Exceptions\CriticalError;
use CodeIgniter\Test\CIUnitTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use Predis\Client;
use Predis\Connection\Parameters;
use Predis\Connection\StreamConnection;
use RuntimeException;

/**
 * @internal
 */
final class SentinelResolverTest extends CIUnitTestCase
{
    public function testDiscoveryRejectsStalePrimaryAndSeparatesCredentials(): void
    {
        $config = [
            'host'       => 'unused',
            'username'   => 'app',
            'password'   => 'data-secret',
            'database'   => 2,
            'persistent' => true,
            'sentinel'   => [
                'service'  => 'cache',
                'hosts'    => ['one:26379', 'two:26380', 'three:26379'],
                'username' => 'monitor',
                'password' => 'discovery-secret',
                'timeout'  => 0.25,
            ],
        ];

        $first   = $this->sentinel(['old', '6379']);
        $second  = $this->sentinel(['new', '6380']);
        $replica = $this->node('slave');
        $primary = $this->node('master');
        $replica->expects($this->once())->method('disconnect');
        $primary->expects($this->never())->method('disconnect');

        $calls   = [];
        $clients = [$first, $replica, $second, $primary];
        $result  = SentinelResolver::connect($config, static function (array $options, bool $sentinel) use (&$calls, $clients): Client {
            $calls[] = [$sentinel, $options];

            return $clients[count($calls) - 1];
        });

        $this->assertSame($primary, $result);
        $this->assertSame([true, false, true, false], array_column($calls, 0));
        $this->assertSame(['one', 'old', 'two', 'new'], array_column(array_column($calls, 1), 'host'));
        $this->assertSame([
            'host'               => 'two',
            'port'               => 26380,
            'username'           => 'monitor',
            'password'           => 'discovery-secret',
            'timeout'            => 0.25,
            'read_write_timeout' => 0.25,
        ], $calls[2][1]);
        $this->assertSame([
            'host'       => 'new',
            'port'       => 6380,
            'username'   => 'app',
            'password'   => 'data-secret',
            'database'   => 2,
            'persistent' => true,
        ], $calls[3][1]);
    }

    public function testFormerPrimaryCanStillReportMasterAfterPromotion(): void
    {
        $server = $this->sentinel(['new', '6379']);
        $client = $this->node('master');
        $client->method('getConnection')->willReturn(new StreamConnection(new Parameters(['host' => 'old'])));

        $this->assertFalse(SentinelResolver::isCurrent(
            $client,
            ['service' => 'cache', 'hosts' => ['one:26379']],
            static fn (): Client => $server,
        ));
    }

    public function testPrimaryAddressIsUnknownWhenSentinelIsUnavailable(): void
    {
        $this->assertNull(SentinelResolver::isCurrent(
            $this->node('master'),
            ['service' => 'cache', 'hosts' => ['down:26379']],
            static fn (): never => throw new RuntimeException('Connection refused'),
        ));
    }

    public function testReplicaCannotBeReusedWhenSentinelIsUnavailable(): void
    {
        $this->assertFalse(SentinelResolver::isCurrent(
            $this->node('slave'),
            ['service' => 'cache', 'hosts' => ['down:26379']],
            fn (): never => $this->fail('A replica cannot be reused.'),
        ));
    }

    public function testEachEndpointTriedOnceWithoutInheritingRedisPassword(): void
    {
        $config = [
            'password' => 'private',
            'sentinel' => [
                'service' => 'cache',
                'hosts'   => ['down:26379', 'unknown:26379', 'invalid:26379', 'down:26379'],
            ],
        ];
        $hosts = [];

        try {
            SentinelResolver::connect($config, function (array $options, bool $sentinel) use (&$hosts): Client {
                $this->assertTrue($sentinel);
                $this->assertArrayNotHasKey('password', $options);
                $hosts[] = $options['host'];

                return match ($options['host']) {
                    'down'    => throw new RuntimeException('private'),
                    'unknown' => $this->sentinel(null),
                    'invalid' => $this->sentinel(['node', '70000']),
                    default   => self::fail('Unexpected Sentinel endpoint.'),
                };
            });
            $this->fail('Discovery should fail without a verified primary.');
        } catch (CriticalError $e) {
            $this->assertStringNotContainsString('private', $e->getMessage());
            $this->assertNull($e->getPrevious());
        }

        $this->assertSame(['down', 'unknown', 'invalid'], $hosts);
    }

    /**
     * @param array<string, mixed> $settings
     */
    #[DataProvider('provideInvalidSettingsFailBeforeConnecting')]
    public function testInvalidSettingsFailBeforeConnecting(array $settings): void
    {
        $this->expectException(InvalidArgumentException::class);

        SentinelResolver::connect(['sentinel' => $settings], static function (): Client {
            self::fail('Invalid configuration must not open a connection.');
        });
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function provideInvalidSettingsFailBeforeConnecting(): iterable
    {
        $valid = ['service' => 'cache', 'hosts' => ['one:26379']];

        yield 'no service' => [['service' => ' '] + $valid];

        yield 'no endpoints' => [['hosts' => []] + $valid];

        yield 'bad port' => [['hosts' => ['one:0']] + $valid];

        yield 'bad hostname' => [['hosts' => ['tcp://one:26379']] + $valid];

        yield 'no timeout' => [['timeout' => 0] + $valid];

        yield 'negative timeout' => [['timeout' => -1] + $valid];

        yield 'username without password' => [['username' => 'monitor'] + $valid];
    }

    /**
     * @param list<string>|null $reply
     */
    private function sentinel(?array $reply): Client
    {
        $client = $this->createMock(Client::class);
        $client->expects($this->once())->method('executeRaw')
            ->with(['SENTINEL', 'get-master-addr-by-name', 'cache'])->willReturn($reply);
        $client->expects($this->once())->method('disconnect');

        return $client;
    }

    private function node(string $role): Client&MockObject
    {
        $client = $this->createMock(Client::class);
        $client->method('isConnected')->willReturn(true);
        $client->expects($this->once())->method('executeRaw')->with(['ROLE'])->willReturn([$role]);

        return $client;
    }
}
