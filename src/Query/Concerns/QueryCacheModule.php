<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Query\Concerns;

use Google\Cloud\Datastore\Key;
use Illuminate\Support\Arr;
use Rennokki\QueryCache\Concerns\QueryCacheModule as ParentQueryCacheModule;

trait QueryCacheModule
{
    use ParentQueryCacheModule;

    /**
     * Lookup a single record or multiple records from the database by Key.
     *
     * @param array<int|Key|string>|int|Key|string $key
     * @param array                                $columns
     *
     * @return null|array<string, mixed>|\AffordableMobiles\EloquentDatastore\Collection
     */
    public function find($key, $columns = ['*'])
    {
        return $this->shouldAvoidCache()
            ? $this->lookup($key, $columns)
            : $this->getFromQueryCache('find', Arr::wrap($columns), $key);
    }

    /**
     * Get the cache from the current query.
     *
     * @param null|string $id
     *
     * @return array
     */
    public function getFromQueryCache(string $method = 'get', array $columns = ['*'], $id = null)
    {
        if (null === $this->columns) {
            $this->columns = $columns;
        }

        $key      = $this->getCacheKey($method, $id);
        $cache    = $this->getCache();
        $callback = $this->getQueryCacheCallback($method, $columns, $id);
        $time     = $this->getCacheFor();

        if ($time instanceof \DateTime || $time > 0) {
            return $cache->remember($key, $time, $callback);
        }

        return $cache->rememberForever($key, $callback);
    }

    /**
     * Set a specific key in the query cache for a 'find' query.
     *
     * @param Key   $id
     * @param mixed $value
     */
    public function recacheFindQuery($id, $value): bool
    {
        if (null === $this->columns) {
            $this->columns = ['*'];
        }

        $key   = $this->getCacheKey('find', $id);
        $cache = $this->getCache();
        $time  = $this->getCacheFor();

        if ($time instanceof \DateTime || $time > 0) {
            return $cache->put($key, $value, $time);
        }

        return $cache->forever($key, $value);
    }

    /**
     * Get the query cache callback.
     *
     * @param array|string $columns
     * @param null|string  $id
     *
     * @return \Closure
     */
    public function getQueryCacheCallback(string $method = 'get', $columns = ['*'], $id = null)
    {
        return function () use ($method, $columns, $id) {
            $this->avoidCache = true;

            if ('find' === $method) {
                return $this->lookup($id, $columns);
            }

            return $this->{$method}($columns);
        };
    }

    /**
     * Generate the plain unique cache key for the query.
     *
     * @param null|Key|string $id
     */
    public function generatePlainCacheKey(string $method = 'get', $id = null, ?string $appends = null): string
    {
        $name = $this->connection->getName();

        $keyIdentifierString = 'null';
        if (null !== $id) {
            $id                  = $this->getKey($id);
            $keyIdentifierString = json_encode($id->path());
        }

        $normalizedAncestor = null;
        if ($this->ancestor instanceof Key) {
            $normalizedAncestor = json_encode($this->ancestor->path());
        }

        // Count has no columns, so it passes true.
        if (\is_bool($this->columns)) {
            $this->columns = null;
        }

        return $name.':'.$method.':'.$keyIdentifierString.':'.serialize([
            $this->from,
            $this->columns,
            $this->offset,
            $this->limit,
            $this->keysOnly,
            $normalizedAncestor,
            $this->namespaceId,
            $this->startCursor,
            $this->distinct,
            // Note: Where clauses might contain Key objects, PHP's serialize should handle this okay
            $this->wheres,
            $this->orders,
        ]).serialize($this->getBindings()).$appends;
    }
}
