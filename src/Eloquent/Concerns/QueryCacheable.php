<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Eloquent\Concerns;

use AffordableMobiles\EloquentDatastore\Eloquent\Concerns\FlushQueryCacheObserver as CustomFlushQueryCacheObserver;
use Google\Cloud\Datastore\Key;
use Rennokki\QueryCache\Traits\QueryCacheable as ParentQueryCacheable;

trait QueryCacheable
{
    use ParentQueryCacheable;

    /**
     * Get the observer class name that will observe the changes
     * and will invalidate the cache upon database change.
     *
     * @return string
     */
    protected static function getFlushQueryCacheObserver()
    {
        return CustomFlushQueryCacheObserver::class;
    }

    /**
     * Flush the cache for a specific 'find' query by its Key.
     *
     * @param null|int|Key|string $id
     */
    public function flushQueryCacheForFind($id = null): bool
    {
        return $this->newModelQuery()->flushQueryCache([
            $this->getCacheTagForFind($id),
        ]);
    }

    /**
     * Flush the general model query cache (for 'get', 'count', etc.).
     */
    public function flushQueryCacheForModel(): bool
    {
        return $this->newModelQuery()->flushQueryCache([
            $this->getCacheTagForModel(),
        ]);
    }

    /**
     * Generate the unique cache tag for a single entity's 'find' query.
     *
     * @param null|int|Key|string $id the scalar ID or full Key object
     */
    public function getCacheTagForFind(int|Key|string|null $id = null): string
    {
        if ($id instanceof Key) {
            $keyObject = $id;
        } elseif (null !== $id) {
            $keyObject = $this->getKey($id);
        } else {
            $keyObject = $this->getKey();
        }

        return (string) $this->getConnectionName().':find:'.$this->getTable().':'.json_encode($keyObject->path());
    }

    /**
     * Generate the general cache tag for all queries on this model's Kind.
     */
    public function getCacheTagForModel(): string
    {
        return (string) $this->getConnectionName().':model:'.$this->getTable();
    }

    /**
     * Re-caches the result of a 'find' query for the current model instance.
     */
    public function recacheFindQuery(): bool
    {
        $query = $this->newModelQuery();

        if (!$this->exists) {
            return false;
        }

        $keyObject = $this->getKey();

        return $query->cacheTags([
            $this->getCacheTagForFind($keyObject),
        ])->recacheFindQuery(
            $keyObject,
            array_merge($this->attributes, ['id' => $this->getDatastoreKeyIdentifier()]),
        );
    }

    /**
     * Set the base cache tags that will be present
     * on all queries.
     */
    protected function getCacheBaseTags(): array
    {
        return [
            $this->getCacheTagForModel(),
        ];
    }

    /**
     * When invalidating automatically on update, you can specify
     * which tags to invalidate.
     *
     * @param null|string                                   $relation
     * @param null|\Illuminate\Database\Eloquent\Collection $pivotedModels
     */
    public function getCacheTagsToInvalidateOnUpdate($relation = null, $pivotedModels = null): array
    {
        return [
            $this->getCacheTagForFind(),
            $this->getCacheTagForModel(),
        ];
    }

    /**
     * Override the default Eloquent Builder with our own, which doesn't
     * apply the parent's QueryCacheModule trait.
     *
     * @param \Illuminate\Database\Query\Builder $query
     *
     * @return \Illuminate\Database\Eloquent\Builder|static
     */
    public function newEloquentBuilder($query)
    {
        return new \AffordableMobiles\EloquentDatastore\Eloquent\Builder($query);
    }
}
