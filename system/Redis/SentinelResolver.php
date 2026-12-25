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
use Exception;
use Generator;
use InvalidArgumentException;
use Predis\Client;
use Redis;
use SensitiveParameter;

/**
 * @internal
 */
final class SentinelResolver
{
    /**
     * The connector receives only the settings for the server it is opening.
     *
     * @template T of Client|Redis
     *
     * @param array<string, mixed>                    $config
     * @param callable(array<string, mixed>, bool): T $connect
     *
     * @return T
     */
    public static function connect(#[SensitiveParameter] array $config, callable $connect): Client|Redis
    {
        self::validateOptions($config);
        $addresses = self::addresses($config['sentinel'], $connect);
        unset($config['sentinel']);

        foreach ($addresses as [$host, $port]) {
            try {
                $client = $connect(['host' => $host, 'port' => $port] + $config, false);

                if (self::isPrimary($client)) {
                    return $client;
                }
            } catch (Exception) {
                // Another Sentinel may have a newer view of the primary.
            }

            if (isset($client)) {
                self::close($client);
                unset($client);
            }
        }

        throw new CriticalError('Redis Sentinel: Unable to locate a verified primary.');
    }

    /**
     * A promoted replica may be published before the former primary is demoted.
     * A null result means the server still reports primary but Sentinel could not verify its address.
     *
     * @param array<string, mixed>                                 $sentinel
     * @param callable(array<string, mixed>, bool): (Client|Redis) $connect
     */
    public static function isCurrent(Client|Redis $client, #[SensitiveParameter] array $sentinel, callable $connect): ?bool
    {
        if (! self::isPrimary($client)) {
            return false;
        }

        foreach (self::addresses($sentinel, $connect) as [$host, $port]) {
            if ($client instanceof Redis) {
                $currentHost = preg_replace('#^\w+://#', '', $client->getHost());

                return trim($currentHost, '[]') === $host && $client->getPort() === $port;
            }

            $parameters = $client->getConnection()->getParameters();

            return $parameters->host === $host && (int) $parameters->port === $port;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $config
     */
    public static function validateOptions(#[SensitiveParameter] array $config): void
    {
        if ((isset($config['username']) && (! is_string($config['username']) || $config['username'] === '' || ! isset($config['password'])))
            || (isset($config['password']) && ! is_string($config['password']))) {
            throw new InvalidArgumentException('Redis requires a password when using an ACL username.');
        }

        if (isset($config['timeout']) && (! is_numeric($config['timeout']) || ! is_finite((float) $config['timeout']) || $config['timeout'] < 0)) {
            throw new InvalidArgumentException('Redis timeout must be a non-negative number.');
        }

        if (isset($config['port']) && ! self::validPort($config['port'])) {
            throw new InvalidArgumentException('Invalid Redis port.');
        }

        if (isset($config['database']) && (! is_int($config['database']) || $config['database'] < 0)) {
            throw new InvalidArgumentException('Invalid Redis database.');
        }
    }

    /**
     * @param callable(array<string, mixed>, bool): (Client|Redis) $connect
     *
     * @return Generator<int, array{string, int}>
     */
    private static function addresses(#[SensitiveParameter] mixed $sentinel, callable $connect): Generator
    {
        if (! is_array($sentinel) || ! is_string($sentinel['service'] ?? null) || trim($sentinel['service']) === ''
                                  || ! is_array($sentinel['hosts'] ?? null) || $sentinel['hosts'] === []) {
            throw new InvalidArgumentException('Redis Sentinel requires a service name and a non-empty list of hosts.');
        }

        self::validateOptions($sentinel);

        $hosts   = [];
        $service = $sentinel['service'];
        $timeout = $sentinel['timeout'] ?? 1.0;

        if ($timeout <= 0) {
            throw new InvalidArgumentException('Redis Sentinel timeout must be positive.');
        }

        foreach ($sentinel['hosts'] as $endpoint) {
            if (! is_string($endpoint) || ! preg_match('/^(\[[0-9a-f:]+\]|[a-z0-9._-]+):([0-9]{1,5})$/iD', $endpoint, $matches)
                                       || ! self::validAddress([$matches[1], $matches[2]])) {
                throw new InvalidArgumentException('Redis Sentinel hosts must use host:port format.');
            }

            $hosts[$endpoint] = [trim($matches[1], '[]'), (int) $matches[2]];
        }

        $options                       = array_intersect_key($sentinel, array_flip(['username', 'password', 'scheme', 'ssl']));
        $options['timeout']            = (float) $timeout;
        $options['read_write_timeout'] = (float) $timeout;

        foreach ($hosts as [$host, $port]) {
            try {
                $server = $connect(['host' => $host, 'port' => $port] + $options, true);

                try {
                    $address = $server instanceof Redis
                        ? $server->rawcommand('SENTINEL', 'get-master-addr-by-name', $service)
                        : $server->executeRaw(['SENTINEL', 'get-master-addr-by-name', $service]);
                } finally {
                    self::close($server);
                }

                if (self::validAddress($address)) {
                    yield [trim($address[0], '[]'), (int) $address[1]];
                }
            } catch (Exception) {
                // Continue to the next endpoint on a connection or lookup failure.
            }
        }
    }

    private static function isPrimary(Client|Redis $client): bool
    {
        if (! $client->isConnected()) {
            return false;
        }

        $role = $client instanceof Redis ? $client->rawcommand('ROLE') : $client->executeRaw(['ROLE']);

        return is_array($role) && ($role[0] ?? null) === 'master';
    }

    private static function validAddress(mixed $address): bool
    {
        return is_array($address) && count($address) === 2 && is_string($address[0] ?? null)
            && (preg_match('/^[a-z0-9._-]+$/iD', $address[0]) || filter_var(trim($address[0], '[]'), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6))
            && self::validPort($address[1] ?? null);
    }

    private static function validPort(mixed $port): bool
    {
        return (is_int($port) || (is_string($port) && ctype_digit($port))) && $port > 0 && $port <= 65535;
    }

    private static function close(Client|Redis $client): void
    {
        if ($client instanceof Redis) {
            $client->close();
        } else {
            $client->disconnect();
        }
    }
}
