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
use InvalidArgumentException;
use Redis;
use RedisException;
use SensitiveParameter;

/**
 * @internal
 */
final class PhpRedisConnection
{
    /**
     * @param array<string, mixed> $config
     */
    public static function connect(#[SensitiveParameter] array $config): Redis
    {
        if (array_key_exists('sentinel', $config)) {
            return SentinelResolver::connect($config, self::open(...));
        }

        if (! is_string($config['host'] ?? null) || trim($config['host']) === '') {
            throw new InvalidArgumentException('Redis requires a host or Sentinel settings.');
        }

        SentinelResolver::validateOptions($config);

        return self::open($config);
    }

    /**
     * @param array<string, mixed> $sentinel
     */
    public static function isCurrent(Redis $client, #[SensitiveParameter] array $sentinel): ?bool
    {
        return SentinelResolver::isCurrent($client, $sentinel, self::open(...));
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function open(#[SensitiveParameter] array $config, bool $sentinel = false): Redis
    {
        $redis = new Redis();
        $host  = $config['host'];
        $port  = $host[0] === '/' ? 0 : (int) ($config['port'] ?? 6379);

        if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
            $host = '[' . $host . ']';
        }

        if (isset($config['scheme'])) {
            $host = $config['scheme'] . '://' . $host;
        }

        $persistent = ($config['persistent'] ?? false) === true;
        $method     = $persistent ? 'pconnect' : 'connect';
        $id         = $persistent ? hash('sha256', serialize($config)) : null;

        try {
            if (! $redis->{$method}($host, $port, (float) ($config['timeout'] ?? 0), $id, 0, (float) ($config['read_write_timeout'] ?? 0))) {
                throw new CriticalError('Redis connection failed.');
            }

            // A lost Sentinel-managed connection must be resolved again.
            if (defined('Redis::OPT_MAX_RETRIES')) {
                $redis->setOption(Redis::OPT_MAX_RETRIES, 0);
            }

            if (isset($config['password'])) {
                $auth = isset($config['username']) ? [$config['username'], $config['password']] : $config['password'];

                if (! $redis->auth($auth)) {
                    throw new CriticalError('Redis authentication failed.');
                }
            }

            if (! $sentinel && ! $redis->select((int) ($config['database'] ?? 0))) {
                throw new CriticalError('Redis database selection failed.');
            }

            return $redis;
        } catch (CriticalError|RedisException) {
            if ($redis->isConnected()) {
                $redis->close();
            }

            throw new CriticalError('Redis connection or authentication failed.');
        }
    }
}
