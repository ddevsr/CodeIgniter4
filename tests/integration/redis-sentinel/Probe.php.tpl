<?php

declare(strict_types=1);

namespace App\Controllers;

use CodeIgniter\Boot;
use CodeIgniter\Cache\CacheFactory;
use CodeIgniter\Cache\Handlers\DummyHandler;
use CodeIgniter\HTTP\ResponseInterface;
use CodeIgniter\Session\Handlers\RedisHandler;
use Config\Cache;
use Config\Session;
use Predis\CommunicationException;
use Psr\Log\NullLogger;
use RedisException;

/**
 * Test route copied into the temporary Worker Mode application.
 */
final class Probe extends BaseController
{
    public function run(string $phase): ResponseInterface
    {
        static $workerToken;
        static $originalCache;

        $cache          = service('cache');
        $workerToken   ??= bin2hex(random_bytes(12));
        $originalCache ??= $cache;

        if ($phase === 'interrupt') {
            try {
                $cache->increment('interrupted-counter');
            } catch (RedisException|CommunicationException) {
                return $this->response->setJSON(['worker' => $workerToken, 'interrupted' => true]);
            }

            return $this->response->setJSON(['worker' => $workerToken, 'interrupted' => false]);
        }

        $session        = service('session');
        $cacheValue     = $cache->get('probe');
        $sessionValue   = $session->get('probe');
        $rejected       = [];

        if ($phase === 'seed') {
            foreach (['sentinel', 'redis'] as $server) {
                $config = new Cache();

                // Swap the two ACL identities so each server must reject the other account.
                if ($server === 'sentinel') {
                    $config->redis['sentinel']['username'] = $config->redis['username'];
                    $config->redis['sentinel']['password'] = $config->redis['password'];
                } else {
                    $config->redis['username'] = $config->redis['sentinel']['username'];
                    $config->redis['password'] = $config->redis['sentinel']['password'];
                }

                $rejected[$server . '_cache'] = CacheFactory::getHandler($config, $config->handler, 'dummy') instanceof DummyHandler;

                $sessionConfig        = new Session();
                $sessionConfig->redis = $config->redis;
                $handler              = new RedisHandler($sessionConfig, '127.0.0.1');
                $handler->setLogger(new NullLogger());
                $rejected[$server . '_session'] = ! $handler->open('', 'probe');
            }
        }

        $saved = $cache->save('probe', $phase, 120);
        $session->set('probe', $phase);

        return $this->response->setJSON([
            'worker'      => $workerToken,
            'mode'        => Boot::isWorkerMode(),
            'sapi'        => PHP_SAPI,
            'handler'     => $cache::class,
            'sameCache'   => $originalCache === $cache,
            'cache'       => $cacheValue,
            'session'     => $sessionValue,
            'sessionId'   => $session->session_id,
            'saved'       => $saved,
            'rejected'    => $rejected,
        ]);
    }
}
