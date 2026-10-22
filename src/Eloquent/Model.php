<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Eloquent;

use AffordableMobiles\EloquentDatastore\Eloquent\Builder as EloquentBuilder;
use AffordableMobiles\EloquentDatastore\Eloquent\Collection as DatastoreEloquentCollection;
use AffordableMobiles\EloquentDatastore\Query\Builder as QueryBuilder;
use Google\Cloud\Datastore\Key;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Database\Eloquent\Model as BaseModel;
use Illuminate\Database\Eloquent\Relations\Concerns\AsPivot;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection as BaseCollection;

abstract class Model extends BaseModel
{
    use Concerns\HasRelationships;
    use Concerns\QueriesRelationships;

    /**
     * @var null|string
     */
    public const EXPIRE_AT = 'expires_at';

    /**
     * @var bool
     */
    public $isPartial = false;

    /**
     * @var null|string
     */
    protected $connection = 'datastore';

    /**
     * @var null|string
     */
    protected $namespace;

    /**
     * @var array<string>|bool
     */
    protected $guarded = [
        '_key',
        '_keys',
        '__key__',
        '__parent__',
    ];

    /**
     * @var array<int, string>
     */
    protected $hidden = [
        '_key',
        '_keys',
        '__key__',
        '__parent__',
    ];

    /**
     * @var array<int, string>
     */
    protected $excludeFromIndexes = [];

    /**
     * @var bool
     */
    protected $autoExpires = false;

    /**
     * @var int
     */
    protected $expireTtl = 86400;

    public function getNamespace(): ?string
    {
        return $this->namespace;
    }

    /**
     * @return $this
     */
    public function setNamespace(?string $namespace)
    {
        $this->namespace = $namespace;

        return $this;
    }

    /**
     * @param mixed $id
     *
     * @return Key
     */
    public function getKey($id = false)
    {
        $options = [];
        if (null !== $this->getNamespace()) {
            $options['namespaceId'] = $this->getNamespace();
        }

        if (false !== $id && null !== $id && '' !== $id) {
            if ($id instanceof Key) {
                return $id;
            }

            $key = $this->getConnection()->getClient()->key(
                $this->getTable(),
                $this->incrementing ? (int) $id : (string) $id,
                $options
            );
        } elseif (isset($this->attributes['__key__']) && $this->attributes['__key__'] instanceof Key) {
            return $this->attributes['__key__'];
        } else {
            $keyName = $this->getKeyName();
            $idValue = $this->attributes[$keyName] ?? null;
            $hasId   = null !== $idValue && '' !== $idValue && false !== $idValue;

            $key = $this->getConnection()->getClient()->key(
                $this->getTable(),
                $this->incrementing
                    ? ($hasId ? (int) $idValue : null)
                    : ($hasId ? (string) $idValue : null),
                $options
            );
        }

        if (isset($this->attributes['__parent__']) && $this->attributes['__parent__'] instanceof Key) {
            $key->ancestorKey($this->attributes['__parent__']);
        }

        return $key;
    }

    /**
     * @return null|int|string
     */
    public function getDatastoreKeyIdentifier()
    {
        $path = $this->getKey()->path();
        $end  = end($path);

        return $end['name'] ?? $end['id'] ?? null;
    }

    public function getAttributes(): array
    {
        $this->mergeAttributesFromCachedCasts();

        return array_filter(
            $this->attributes,
            fn ($key) => !\in_array($key, ['_key', '_keys', '__key__', '__parent__', $this->getKeyName()], true),
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * @return null|bool
     *
     * @throws \LogicException
     */
    public function delete()
    {
        if (null === $this->getKeyName()) {
            throw new \LogicException('No primary key defined on model.');
        }

        if (!$this->exists) {
            return;
        }

        if (false === $this->fireModelEvent('deleting')) {
            return false;
        }

        $this->performDeleteOnModel();

        $this->exists = false;

        $this->fireModelEvent('deleted', false);

        return true;
    }

    /**
     * @param array|\Illuminate\Support\Collection|int|string $ids
     */
    public static function destroy($ids): int
    {
        if ($ids instanceof EloquentCollection) {
            $ids = $ids->modelKeys();
        }

        if ($ids instanceof BaseCollection) {
            $ids = $ids->all();
        }

        $ids = \is_array($ids) ? $ids : \func_get_args();

        if (0 === \count($ids)) {
            return 0;
        }

        $instance = new static();
        $count    = 0;
        $models   = $instance->newQuery()->findMany($ids);

        foreach ($models as $model) {
            if ($model->delete()) {
                ++$count;
            }
        }

        return $count;
    }

    /**
     * @param mixed $value
     */
    public function fromDateTime($value): ?\DateTimeInterface
    {
        return empty($value) ? null : $this->asDateTime($value);
    }

    /**
     * @param QueryBuilder $query
     *
     * @return EloquentBuilder|static
     */
    public function newEloquentBuilder($query)
    {
        return new EloquentBuilder($query);
    }

    public function newCollection(array $models = []): DatastoreEloquentCollection
    {
        return new DatastoreEloquentCollection($models);
    }

    /**
     * @return array|bool
     *
     * @throws \LogicException
     */
    public function prepareBulkUpsert()
    {
        $this->guardAgainstPrimaryKeyModification();
        $this->guardAgainstPartialUpdate();

        $this->mergeAttributesFromCachedCasts();

        if (false === $this->fireModelEvent('saving')) {
            return false;
        }

        if ($this->exists) {
            if (false === $this->isDirty()) {
                return [];
            }

            if (false === $this->fireModelEvent('updating')) {
                return false;
            }

            if ($this->usesTimestamps()) {
                $this->updateTimestamps();
            }

            if ($this->usesAutoExpire()) {
                $this->updateAutoExpire();
            }

            return [
                'key'        => $this->getKey(),
                'attributes' => $this->getAttributes(),
            ];
        }

        return $this->prepareBulkInsert();
    }

    /**
     * @return array|bool
     *
     * @throws MissingAttributeException
     */
    public function prepareBulkInsert()
    {
        if (false === $this->fireModelEvent('creating')) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        if ($this->usesAutoExpire()) {
            $this->updateAutoExpire();
        }

        $attributes = $this->getAttributesForInsert();

        if (!$this->getIncrementing()) {
            $keyName = $this->getKeyName();
            if (!isset($this->attributes[$keyName]) || '' === $this->attributes[$keyName]) {
                throw new MissingAttributeException($this, $keyName);
            }
        }

        return [
            'key'        => $this->getKey(),
            'attributes' => $attributes,
        ];
    }

    public function finishBulkUpsert(Key $key): bool
    {
        if ($this->exists) {
            $this->syncChanges();
            $this->fireModelEvent('updated', false);
        } else {
            $this->finishBulkInsert($key);
        }

        $this->finishSave([]);

        return true;
    }

    public function finishBulkInsert(Key $key): void
    {
        if ($this->getIncrementing()) {
            $this->setIdFromKey($key);
        } else {
            $this->setAttribute('__key__', $key);
        }

        $this->exists             = true;
        $this->wasRecentlyCreated = true;

        $this->fireModelEvent('created', false);
    }

    public function getQueryOptions(): array
    {
        return [
            'excludeFromIndexes' => array_values(array_filter([
                ...$this->excludeFromIndexes,
                $this->getExpireAtColumn(),
            ], static fn ($col) => null !== $col && '' !== $col)),
        ];
    }

    /**
     * @return bool
     *
     * @throws \LogicException
     */
    public function save(array $options = [])
    {
        $this->guardAgainstPrimaryKeyModification();
        $this->guardAgainstPartialUpdate();

        $this->mergeAttributesFromCachedCasts();

        $query = $this->newModelQuery();

        if (false === $this->fireModelEvent('saving')) {
            return false;
        }

        if ($this->exists) {
            $saved = $this->isDirty() ? $this->performUpsert($query) : true;
        } else {
            $saved = $this->performInsert($query);

            if (!$this->getConnectionName() && $connection = $query->getConnection()) {
                $this->setConnection($connection->getName());
            }
        }

        if ($saved) {
            $this->finishSave($options);
        }

        return $saved;
    }

    /**
     * @return $this
     */
    public function refresh()
    {
        if (!$this->exists) {
            return $this;
        }

        $query = $this->newModelQuery();
        if (\method_exists($query->toBase(), 'dontCache')) {
            $query->dontCache();
        }

        $rawAttributes = $query->toBase()->lookup($this->getKey());

        if (null !== $rawAttributes) {
            $this->setRawAttributes($rawAttributes);
            $this->isPartial = false;
        }

        $this->load(collect($this->relations)->reject(static fn ($relation) => $relation instanceof Pivot
                    || (\is_object($relation) && \in_array(AsPivot::class, class_uses_recursive($relation), true)))->keys()->all());

        $this->syncOriginal();

        return $this;
    }

    public function usesAutoExpire(): bool
    {
        return $this->autoExpires;
    }

    /**
     * @return $this
     */
    public function updateAutoExpire()
    {
        $expireAtColumn = $this->getExpireAtColumn();

        if (null !== $expireAtColumn && !$this->isDirty($expireAtColumn)) {
            $this->setExpireAt(Carbon::now()->addSeconds($this->expireTtl));
        }

        return $this;
    }

    /**
     * @param mixed $value
     *
     * @return $this
     */
    public function setExpireAt($value)
    {
        $this->{$this->getExpireAtColumn()} = $value;

        return $this;
    }

    public function getExpireAtColumn(): ?string
    {
        return static::EXPIRE_AT;
    }

    /**
     * @param EloquentBuilder $query
     *
     * @return EloquentBuilder
     */
    protected function setKeysForSaveQuery($query)
    {
        $query->where('__key__', '=', $this->getKeyForSaveQuery());

        return $query;
    }

    protected function performDeleteOnModel(): void
    {
        $this->setKeysForSaveQuery($this->newModelQuery())->toBase()->delete($this->getKey());

        $this->exists = false;
    }

    /**
     * @return bool
     *
     * @throws MissingAttributeException
     */
    protected function performInsert(EloquentBuilder $query)
    {
        if (false === $this->fireModelEvent('creating')) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        if ($this->usesAutoExpire()) {
            $this->updateAutoExpire();
        }

        $attributes = $this->getAttributesForInsert();

        if ($this->getIncrementing()) {
            $this->insertAndSetId(
                $query,
                array_merge(
                    [
                        '__key__' => $this->getKey(),
                    ],
                    $attributes
                )
            );
        } else {
            $keyName = $this->getKeyName();
            if (!isset($this->attributes[$keyName]) || '' === $this->attributes[$keyName]) {
                throw new MissingAttributeException($this, $keyName);
            }

            $key = $this->getKey();

            $query->insert(
                array_merge(
                    [
                        '__key__' => $key,
                    ],
                    $attributes
                ),
                $this->getQueryOptions()
            );

            $this->setAttribute('__key__', $key);
        }

        $this->exists             = true;
        $this->wasRecentlyCreated = true;

        $this->fireModelEvent('created', false);

        return true;
    }

    protected function performUpsert(EloquentBuilder $query): bool
    {
        if (false === $this->fireModelEvent('updating')) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        if ($this->usesAutoExpire()) {
            $this->updateAutoExpire();
        }

        $query->_upsert(
            $this->getAttributes(),
            $this->getKey(),
            $this->getQueryOptions(),
        );

        $this->syncChanges();

        $this->fireModelEvent('updated', false);

        return true;
    }

    /**
     * @param array $attributes
     */
    protected function insertAndSetId(EloquentBuilder $query, $attributes): void
    {
        $key = $query->insertGetId($attributes, $this->getKeyName(), $this->getQueryOptions());

        $this->setIdFromKey($key);
    }

    protected function setIdFromKey(Key $key): void
    {
        $path = $key->path();
        $end  = end($path);
        $id   = $end['name'] ?? $end['id'];

        $this->setAttribute($this->getKeyName(), $this->incrementing ? (int) $id : (string) $id);
        $this->setAttribute('__key__', $key);
    }

    protected function getCasts(): array
    {
        $casts = parent::getCasts();

        if ($this->usesAutoExpire() && null !== $this->getExpireAtColumn()) {
            $casts[$this->getExpireAtColumn()] = 'datetime';
        }

        return $casts;
    }

    /**
     * @throws \LogicException
     */
    protected function guardAgainstPrimaryKeyModification(): void
    {
        $keyName = $this->getKeyName();
        if ($this->exists && isset($this->original[$keyName]) && $this->attributes[$keyName] !== $this->original[$keyName]) {
            throw new \LogicException('Updating the primary key (id) is not supported in Datastore.');
        }
    }

    /**
     * @throws \LogicException
     */
    protected function guardAgainstPartialUpdate(): void
    {
        if ($this->isPartial) {
            throw new \LogicException('Cannot save a model that was loaded with a partial set of attributes (projection).');
        }
    }

    protected function newBaseQueryBuilder(): QueryBuilder
    {
        $connection = $this->getConnection();

        $builder = new QueryBuilder(
            $connection,
            $connection->getQueryGrammar(),
            $connection->getPostProcessor()
        );

        if (null !== $this->getNamespace()) {
            $builder->namespace($this->getNamespace());
        }

        return $builder;
    }
}
