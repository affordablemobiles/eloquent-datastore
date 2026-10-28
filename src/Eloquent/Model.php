<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Eloquent;

use AffordableMobiles\EloquentDatastore\Query\Builder as QueryBuilder;
use Carbon\CarbonInterval;
use Google\Cloud\Datastore\Key;
use Illuminate\Database\Eloquent\Builder as BaseBuilder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\MissingAttributeException;
use Illuminate\Database\Eloquent\Model as BaseModel;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Collection as BaseCollection;

abstract class Model extends BaseModel
{
    use Concerns\HasRelationships;
    use Concerns\QueriesRelationships;
    use Concerns\QueryCacheable;

    /**
     * @var null|string
     */
    public const EXPIRE_AT = 'expire_at';

    /**
     * @var bool
     */
    public $incrementing = true;

    /**
     * @var string
     */
    public $cacheDriver = 'array';

    /**
     * @var bool
     */
    public $isPartial = false;

    /**
     * @var bool
     */
    protected static $flushCacheOnUpdate = true;

    /**
     * @var string
     */
    protected $connection = 'datastore';

    /**
     * @var null|string
     */
    protected $namespace;

    /**
     * @var array<int, string>
     */
    protected $excludeFromIndexes = [];

    /**
     * @var string
     */
    protected $primaryKey = 'id';

    /**
     * @var string
     */
    protected $keyType = 'int';

    /**
     * @param array<string, mixed> $attributes
     *
     * @throws \LogicException
     */
    public function __construct(array $attributes = [])
    {
        $keyName = $this->getKeyName();

        if (
            'id' !== $keyName
            && ($this->isFillable('id')
             || $this->hasCast('id')
             || $this->hasAnyGetMutator('id')
             || $this->hasSetMutator('id')
             || $this->hasAttributeSetMutator('id'))
        ) {
            throw new \LogicException(
                'The Eloquent Datastore driver uses a hardcoded "id" field for primary key remapping. '
                .'Your model ['.static::class.'] has a custom primary key "'.$keyName.'" '
                .'and also defines "id" as a fillable, castable, or mutated attribute. This is an unsupported conflict.'
            );
        }

        parent::__construct($attributes);
    }

    public function getKey($id = false)
    {
        if (false !== $id && null !== $id && '' !== $id) {
            if ($id instanceof Key) {
                return $id;
            }

            $key = $this->getConnection()->getClient()->key(
                $this->getTable(),
                $this->incrementing ? (int) $id : (string) $id,
                [
                    'identifierType' => $this->incrementing ? Key::TYPE_ID : Key::TYPE_NAME,
                    'namespaceId'    => $this->namespace,
                ]
            );

            if (isset($this->attributes['__parent__'])) {
                $key->ancestorKey($this->attributes['__parent__']);
            }

            return $key;
        }

        if (isset($this->attributes['__key__'])) {
            return $this->attributes['__key__'];
        }

        $key = null;
        if ((!$this->exists) && $this->incrementing) {
            $key = $this->getConnection()->getClient()->key(
                $this->getTable(),
                null,
                [
                    'identifierType' => Key::TYPE_ID,
                    'namespaceId'    => $this->namespace,
                ]
            );
        } else {
            $idValue = $this->attributes[$this->getKeyName()] ?? null;
            $hasId   = null !== $idValue && '' !== $idValue && false !== $idValue;

            $key = $this->getConnection()->getClient()->key(
                $this->getTable(),
                $this->incrementing ? ($hasId ? (int) $idValue : null) : ($hasId ? (string) $idValue : null),
                [
                    'identifierType' => $this->incrementing ? Key::TYPE_ID : Key::TYPE_NAME,
                    'namespaceId'    => $this->namespace,
                ]
            );
        }

        if (isset($this->attributes['__parent__'])) {
            $key->ancestorKey($this->attributes['__parent__']);
        }

        return $key;
    }

    /**
     * @return null|string
     */
    public function getNamespace()
    {
        return $this->namespace;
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

    public function delete(): bool
    {
        if (null === $this->getKeyName()) {
            throw new \LogicException('No primary key defined on model.');
        }

        if (!$this->exists) {
            return false;
        }

        if (false === $this->fireModelEvent('deleting')) {
            return false;
        }

        $this->newModelQuery()->getQuery()->delete($this->getKey());

        $this->exists = false;

        $this->fireModelEvent('deleted', false);

        return true;
    }

    /**
     * @param array|\Illuminate\Support\Collection|int|string $ids
     *
     * @return int
     */
    public static function destroy($ids)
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
        }\n
        $count  = 0;
        $models = (new static())->newQuery()->findMany($ids);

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
     * Determine if the new and old values for a given key are equivalent.
     *
     * Overridden because fromDateTime() returns DateTimeInterface objects rather than
     * formatted strings, so strict identity (===) on two Carbon instances in parent
     * would evaluate to false even when representing the exact same timestamp.
     *
     * @param string $key
     *
     * @return bool
     */
    public function originalIsEquivalent($key)
    {
        if (!\array_key_exists($key, $this->original)) {
            return false;
        }

        $attribute = $this->attributes[$key] ?? null;
        $original  = $this->original[$key]   ?? null;

        if ($attribute === $original) {
            return true;
        }

        if (null === $attribute) {
            return false;
        }

        if ($this->isDateAttribute($key) || $this->isDateCastableWithCustomFormat($key)) {
            if (null === $original) {
                return false;
            }

            $attributeDate = $this->fromDateTime($attribute);
            $originalDate  = $this->fromDateTime($original);

            if ($attributeDate instanceof \DateTimeInterface && $originalDate instanceof \DateTimeInterface) {
                return $attributeDate->format('U.u') === $originalDate->format('U.u');
            }

            return $attributeDate === $originalDate;
        }

        return parent::originalIsEquivalent($key);
    }

    /**
     * @param null|mixed $value
     */
    public function getKeyAttribute($value = null)
    {
        return $this->getDatastoreKeyIdentifier($value);
    }

    /**
     * @return bool
     */
    public function save(array $options = [])
    {
        if ($this->isPartial) {
            throw new \LogicException(
                'Cannot save a partial model. This entity was retrieved with a projection (select/keysOnly) '
                .'and saving it would overwrite the full entity with partial data, causing data loss. '
                .'Please retrieve the full entity using find() or get() without select() constraints before saving.'
            );
        }

        $this->mergeAttributesFromCachedCasts();

        $query = $this->newModelQuery();

        if (false === $this->fireModelEvent('saving')) {
            return false;
        }

        if ($this->exists) {
            $saved = $this->isDirty()
                        ? $this->performUpsert($query) : true;
        } else {
            $saved = $this->performInsert($query);

            if (!$this->getConnectionName()
                && $connection = $query->getConnection()) {
                $this->setConnection($connection->getName());
            }
        }

        if ($saved) {
            $this->finishSave($options);
        }

        return $saved;
    }

    public function newEloquentBuilder($query)
    {
        return new Builder($query);
    }

    public function newCollection(array $models = [])
    {
        return new Collection($models);
    }

    public function prepareBulkUpsert()
    {
        if ($this->isPartial) {
            throw new \LogicException(
                'Cannot save a partial model. This entity was retrieved with a projection (select/keysOnly) '
                .'and saving it would overwrite the full entity with partial data, causing data loss. '
                .'Please retrieve the full entity using find() or get() without select() constraints before saving.'
            );
        }

        if (!$this->exists) {
            return $this->prepareBulkInsert();
        }

        if (false === $this->fireModelEvent('updating')) {
            return false;
        }

        $dirty = $this->getDirty();

        if (\count($dirty) > 0) {
            if ($this->usesTimestamps()) {
                $this->updateTimestamps();
            }

            return [
                'key'        => $this->getKey(),
                'attributes' => $this->getAttributes(),
            ];
        }

        return [];
    }

    public function prepareBulkInsert()
    {
        if (false === $this->fireModelEvent('creating')) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $attributes = $this->getAttributesForInsert();

        if ($this->getIncrementing()) {
            return [
                'key'        => $this->getKey(),
                'attributes' => $attributes,
            ];
        }

        $keyName  = $this->getKeyName();
        $keyValue = $this->attributes[$keyName] ?? null;
        if (empty($attributes) && (null === $keyValue || '' === $keyValue || false === $keyValue)) {
            return [];
        }

        return [
            'key'        => $this->getKey(),
            'attributes' => $attributes,
        ];
    }

    public function finishBulkUpsert(?Key $key = null)
    {
        if (!$this->exists) {
            return $this->finishBulkInsert($key);
        }

        $dirty = $this->getDirty();

        if (\count($dirty) > 0) {
            $this->syncChanges();

            $this->fireModelEvent('updated', false);

            $this->syncOriginal();
        }

        return true;
    }

    /**
     * @param string $key
     * @param mixed  $value
     *
     * @return mixed
     *
     * @throws \LogicException
     */
    public function setAttribute($key, $value)
    {
        $immutableKeys = [
            $this->getKeyName(),
            '__key__',
            '__parent__',
        ];

        if ($this->exists && \in_array($key, $immutableKeys, true)) {
            throw new \LogicException(
                "Attempted to modify immutable key attribute '{$key}' on an existing model. Datastore keys cannot be changed."
            );
        }

        return parent::setAttribute($key, $value);
    }

    public function finishBulkInsert(?Key $key = null)
    {
        if ($key instanceof Key) {
            $this->attributes['__key__']           = $key;
            $this->attributes[$this->getKeyName()] = $this->getDatastoreKeyIdentifier();
        }

        $this->exists = true;

        $this->wasRecentlyCreated = true;

        $this->fireModelEvent('created', false);

        $this->syncOriginal();

        return true;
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
     * @param array|string $with
     * @param array|string $without
     *
     * @return ?static
     */
    public function fresh($with = [], $without = [])
    {
        if (!$this->exists) {
            return null;
        }

        if (!empty($with) || !empty($without)) {
            throw new \LogicException('$with or $without attribute unsupported');
        }

        $query = $this->newModelQuery();

        $query->toBase()->flushQueryCacheWithTag(
            $this->getCacheTagForFind()
        );

        return $query->find(
            $this->getKey()
        );
    }

    /**
     * @param array<string, mixed> $attributes
     *
     * @return $this
     *
     * @throws MassAssignmentException
     */
    public function fill(array $attributes)
    {
        $keyName = $this->getKeyName();

        if (isset($attributes[$keyName])) {
            $this->setAttribute($keyName, $attributes[$keyName]);

            unset($attributes[$keyName]);
        }

        return parent::fill($attributes);
    }

    /**
     * @param mixed $with
     * @param mixed $without
     *
     * @return $this
     */
    public function refresh($with = [], $without = [])
    {
        if (!$this->exists) {
            return $this;
        }

        if (!empty($with) || !empty($without)) {
            throw new \LogicException('$with or $without attribute unsupported');
        }

        $query = $this->newModelQuery()->toBase();
        $tag   = $this->getCacheTagForFind();

        $query->flushQueryCacheWithTag($tag);

        $rawAttributes = $query->cacheTags([$tag])->find(
            $this->getKey()
        );

        if (null === $rawAttributes) {
            throw (new ModelNotFoundException())->setModel(
                static::class,
                $this->getKeyAttribute()
            );
        }

        $this->setRawAttributes($rawAttributes);
        $this->isPartial = false;

        $this->syncOriginal();

        return $this;
    }

    /**
     * @param bool $sync
     *
     * @return $this
     */
    public function setRawAttributes(array $attributes, $sync = false)
    {
        $keyName = $this->getKeyName();

        if (isset($attributes['id']) && 'id' !== $keyName) {
            $attributes[$keyName] = $attributes['id'];
            unset($attributes['id']);
        }

        return parent::setRawAttributes($attributes, $sync);
    }

    /**
     * @return $this
     */
    public function updateTimestamps()
    {
        $expireAfter = $this->getExpireAfterInterval();

        if (null !== $expireAfter && $expireAfter instanceof CarbonInterval) {
            $time = $this->freshTimestamp()->add($expireAfter);

            $expireAtColumn = $this->getExpireAtColumn();

            if (null !== $expireAtColumn && !$this->isDirty($expireAtColumn)) {
                $this->setExpireAt($time);
            }
        }

        return parent::updateTimestamps();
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

    /**
     * @return null|CarbonInterval
     */
    public function getExpireAfterInterval()
    {
        return null;
    }

    /**
     * @return null|string
     */
    public function getExpireAtColumn()
    {
        return static::EXPIRE_AT;
    }

    /**
     * @param string $key
     * @param mixed  $value
     *
     * @return mixed
     */
    protected function transformModelValue($key, $value)
    {
        if ($key === $this->getKeyName()) {
            return $this->getDatastoreKeyIdentifier($value);
        }

        return parent::transformModelValue($key, $value);
    }

    /**
     * @param null|mixed $value
     *
     * @return mixed
     */
    protected function getDatastoreKeyIdentifier($value = null)
    {
        if (null !== $value) {
            return $value;
        }

        /** @var ?Key $key */
        $key = $this->attributes['__key__'] ?? null;

        if ($key instanceof Key) {
            $path = $key->path();
            $end  = end($path);

            return $end['name'] ?? $end['id'] ?? null;
        }

        return null;
    }

    /**
     * @return bool
     */
    protected function performInsert(BaseBuilder $query)
    {
        if (false === $this->fireModelEvent('creating')) {
            return false;
        }

        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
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
            $keyName  = $this->getKeyName();
            $keyValue = $this->attributes[$keyName] ?? null;
            if (null === $keyValue || '' === $keyValue || false === $keyValue) {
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

            $this->attributes['__key__'] = $key;
        }

        $this->exists = true;

        $this->wasRecentlyCreated = true;

        $this->fireModelEvent('created', false);

        return true;
    }

    /**
     * @param array $attributes
     */
    protected function insertAndSetId(BaseBuilder $query, $attributes): void
    {
        $keyName = $this->getKeyName();

        $key = $query->insertGetId($attributes, $keyName, $this->getQueryOptions());

        $this->attributes['__key__'] = $key;
        $this->attributes[$keyName]  = $this->getDatastoreKeyIdentifier();
    }

    /**
     * @param BaseBuilder $query
     *
     * @return bool
     */
    protected function performUpsert(Builder $query)
    {
        if (false === $this->fireModelEvent('updating')) {
            return false;
        }

        $dirty = $this->getDirty();

        if (\count($dirty) > 0) {
            if ($this->usesTimestamps()) {
                $this->updateTimestamps();
            }

            $query->_upsert($this->getAttributes(), $this->getKey(), $this->getQueryOptions());

            $this->syncChanges();

            $this->fireModelEvent('updated', false);

            $this->syncOriginal();
        }

        return true;
    }

    /**
     * @param BaseBuilder $query
     *
     * @return BaseBuilder
     */
    protected function setKeysForSelectQuery($query)
    {
        $query->where('__key__', '=', $this->getKeyForSelectQuery());

        return $query;
    }

    /**
     * @return mixed
     */
    protected function getKeyForSelectQuery()
    {
        return $this->original['__key__'] ?? $this->getKey();
    }
}
