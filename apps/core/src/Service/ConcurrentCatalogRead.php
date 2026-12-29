<?php
namespace App\Service;

use Psr\Cache\CacheItemPoolInterface;

/** Shares only overlapping reads, never an earlier cached catalogue or a write. */
final class ConcurrentCatalogRead
{
    public function __construct(private readonly CacheItemPoolInterface $cache, private readonly float $waitSeconds = 1.5) {}

    public function read(string $identity, callable $load): array
    {
        $started = microtime(true);
        $key = 'KFlow360.inflight.'.hash('sha256', $identity);
        $lock = fopen(sys_get_temp_dir().'/'.$key.'.lock', 'c');
        if (!$lock) return $load();
        try {
            $deadline = microtime(true) + max(0, $this->waitSeconds);
            while (!flock($lock, LOCK_EX | LOCK_NB)) {
                if (microtime(true) >= $deadline) throw new \InvalidArgumentException('Uma consulta de produtos ainda está em andamento. A espera foi encerrada; tente novamente em alguns segundos.');
                usleep(50000);
            }
            $item = $this->cache->getItem($key);
            $shared = $item->isHit() ? $item->get() : null;
            // A normal later refresh must always perform a new ERP read.
            if (is_array($shared) && ($shared['completed'] ?? 0) >= $started && is_array($shared['response'] ?? null)) return $shared['response'];
            $response = $load();
            $this->cache->save($item->set(['completed'=>microtime(true), 'response'=>$response])->expiresAfter(180));
            return $response;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
