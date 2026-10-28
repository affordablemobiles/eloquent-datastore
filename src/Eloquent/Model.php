<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Eloquent;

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
     * The name of the "expire at" column.
     *
     * @var null|string
     */
    public const EXPIRE_AT = 'expire_at';

    /**
     * Indicates if the IDs are auto-incrementing.
     *
     * @var bool
     */
    public $incrementing = true;

    /**
     * The cache driver to be used.
     *
     * @var string
     */
    public $cacheDriver = 'array';

    /**
     * Indicates if the model was retrieved with a partial set of columns (projection).
     *
     * @var bool
     */
    public $isPartial = false;

    /**
     * Invalidate the cache automatically
     * upon update in the database.
     *
     * @var bool
     */
    protected static $flushCacheOnUpdate = true;

    /**
     * Set default connection to datastore.
     *
     * @var string
     */
    protected $connection = 'datastore';

    /**
     * The Datastore `namespace` to use for this model.
     *  null / unspecified means it'll be the default.
     *
     * @var null|string
     */
    protected $namespace;

    /**
     * A list of attributes to exclude from the default indexing strategy.
     *
     * @var array<int, string>
     */
    protected $excludeFromIndexes = [];

    /**
     * The primary key for the model.
     *
     * This property defines a user-friendly "alias" for the scalar (string or int)
     * identifier of the entity's true Datastore Key (`__key__`).
     *
     * By default, this is 'id'. You can override it (e.g., to 'uuid'),
     * and the driver will automatically handle the two-way mapping for all
     * Eloquent operations (find, where, save, hydrate, etc.).
     *
     * @var string
     */
    protected $primaryKey = 'id';

    /**
     * The "type" of the primary key ID.
     *
     * @var string
     */
    protected $keyType = 'int';

    /**
     * Create a new Eloquent model instance.
     *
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

        // Case 1: Model has a __key__ (from DB). Use it. It's definitive.
        if (isset($this->attributes['__key__'])) {
            return $this->attributes['__key__'];
        }

        $key = null;
        if ((!$this->exists) && $this->incrementing) {
            // Case 2: New model, auto-incrementing. Create incomplete key.
            $key = $this->getConnection()->getClient()->key(
                $this->getTable(),
                null,
                [
                    'identifierType' => Key::TYPE_ID,
                    'namespaceId'    => $this->namespace,
                ]
            );
        } else {
            // Case 3: Other. (Exists but no __key__, or New and not-incrementing)
            // Build key from the model's primary key attribute.
            $idValue = $this->attributes[$this->getKeyName()] ?? null;
            $hasId   = null !== $idValue && '' !== $idValue && false !== $idValue;

            $key = $this->getConnection()->getClient()->key(
                $this->getTable(),
                // Safely handle null $idValue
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
     * Get the table associated with the model.
     *
     * @return null|string
     */
    public function getNamespace()
    {
        return $this->namespace;
    }

    /**
     * Get all of the current attributes on the model.
     */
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
     * Destroy the models for the given IDs.
     *
     * @param array|BaseCollection|int|string $ids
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
        }

        // Rework to use events, like base Eloquent
        $count  = 0;
        // We need to find the models to call delete() on them individually
        // to fire events and clear caches.
        $models = (new static())->newQuery()->findMany($ids);

        foreach ($models as $model) {
            if ($model->delete()) { // This will fire events & clear caches
                ++$count;
            }
        }

        return $count;
    }

    /**
     * Store DateTime as a DateTime object (instead of converting to string).
     *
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
     * If there is no id attribute then make the key as key property.
     *
     * @param null|mixed $value
     */
    public function getKeyAttribute($value = null)
    {
        return $this->getDatastoreKeyIdentifier($value);
    }

    /**
     * Save the model to the database.
     *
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

        // If the "saving" event returns false we'll bail out of the save and return
        // false, indicating that the save failed. This provides a chance for any
        // listeners to cancel save operations if validations fail or whatever.
        if (false === $this->fireModelEvent('saving')) {
            return false;
        }

        // If the model already exists in the database we can just update our record
        // that is already in this database using the current IDs in this "where"
        // clause to only update this model. Otherwise, we'll just insert them.
        if ($this->exists) {
            $saved = $this->isDirty()
                        ? $this->performUpsert($query) : true;
        }

        // If the model is brand new, we'll insert it into our database and set the
        // ID attribute on the model to the value of the newly inserted row's ID
        // which is typically an auto-increment value managed by the database.
        else {
            $saved = $this->performInsert($query);

            if (!$this->getConnectionName()
                && $connection = $query->getConnection()) {
                $this->setConnection($connection->getName());
            }
        }

        // If the model is successfully saved, we need to do a few more things once
        // that is done. We will call the "saved" method here to run any actions
        // we need to happen after a model gets successfully saved right here.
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

        // If the updating event returns false, we will cancel the update operation so
        // developers can hook Validation systems into their models and cancel this
        // operation if the model does not pass validation. Otherwise, we update.
        if (false === $this->fireModelEvent('updating')) {
            return false;
        }

        // Once we have run the update operation, we will fire the "updated" event for
        // this model instance. This will allow developers to hook into these after
        // models are updated, giving them a chance to do any special processing.
        $dirty = $this->getDirty();

        if (\count($dirty) > 0) {
            // First we need to create a fresh query instance and touch the creation and
            // update timestamp on the model which are maintained by us for developer
            // convenience. Then we will just continue saving the model instances.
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

        // First we'll need to create a fresh query instance and touch the creation and
        // update timestamps on this model, which are maintained by us for developer
        // convenience. After, we will just continue saving these model instances.
        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        // If the model has an incrementing key, we can use the "insertGetId" method on
        // the query builder, which will give us back the final inserted ID for this
        // table from the database. Not all tables have to be incrementing though.
        $attributes = $this->getAttributesForInsert();

        if ($this->getIncrementing()) {
            return [
                'key'        => $this->getKey(),
                'attributes' => $attributes,
            ];
        }

        // If the table isn't incrementing we'll simply insert these attributes as they
        // are. These attribute arrays must contain an "id" column previously placed
        // there by the developer as the manually determined key for these models.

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
     * Set a given attribute on the model.
     *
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
            $this->getKeyName(), // The scalar alias (e.g., 'id', 'uuid')
            '__key__',           // The full Datastore Key object
            '__parent__',        // The ancestor key reference
        ];

        // If the model already exists and the user is trying to set one of the immutable keys...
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

        // We will go ahead and set the exists property to true, so that it is set when
        // the created event is fired, just in case the developer tries to update it
        // during the event. This will allow them to do so and run an update here.
        $this->exists = true;

        $this->wasRecentlyCreated = true;

        $this->fireModelEvent('created', false);

        $this->syncOriginal();

        return true;
    }

    /**
     * Get options for the DatastoreClient.
     */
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
     * Reload a fresh model instance from the database.
     *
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
            // Note: Datastore driver does not support eager loading relations.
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
     * Fill the model with an array of attributes.
     *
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
     * Reload the current model instance with fresh attributes from the database.
     *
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
            // Note: Datastore driver does not support eager loading relations.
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
     * Set the array of model attributes. No checking is done.
     *
     * This method is overridden to handle remapping the
     * Datastore query processor's hardcoded 'id' field
     * to the model's actual $primaryKey.
     *
     * @param bool $sync
     *
     * @return $this
     */
    public function setRawAttributes(array $attributes, $sync = false)
    {
        $keyName = $this->getKeyName();

        // If the query processor provided an 'id' and the model's primary
        // key is *not* 'id', remap the 'id' value to the correct
        // primary key attribute.
        if (isset($attributes['id']) && 'id' !== $keyName) {
            $attributes[$keyName] = $attributes['id'];
            unset($attributes['id']);
        }

        return parent::setRawAttributes($attributes, $sync);
    }

    /**
     * Update the creation and update timestamps.
     *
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
     * Set the value of the "expire at" attribute.
     *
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
     * Get the expiry interval for the record.
     *
     * @return null|CarbonInterval
     */
    public function getExpireAfterInterval()
    {
        return null;
    }

    /**
     * Get the name of the "expire at" column.
     *
     * @return null|string
     */
    public function getExpireAtColumn()
    {
        return static::EXPIRE_AT;
    }

    /**
     * Transform a raw model value using mutators, casts, etc.
     *
     * This is overridden to dynamically apply our primary key
     * accessor logic to whatever $primaryKey is set to.
     *
     * @param string $key
     * @param mixed  $value
     *
     * @return mixed
     */
    protected function transformModelValue($key, $value)
    {
        // Check if the attribute being accessed is the model's primary key
        if ($key === $this->getKeyName()) {
            // It is. Run our special key identifier logic.
            // This logic will use the $value if present (from $attributes)
            // or fall back to the '__key__' property.
            return $this->getDatastoreKeyIdentifier($value);
        }

        // If it's not our primary key, proceed with normal Eloquent logic
        // (which will check for other accessors, casts, dates, etc.)
        return parent::transformModelValue($key, $value);
    }

    /**
     * Get the identifier (name or ID) from the Datastore Key object.
     *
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
        // We must read from $this->attributes directly, as $this->getAttribute('__key__')
        // will call $this->getAttributes(), which strips '__key__' from the result.
        $key = $this->attributes['__key__'] ?? null;

        if ($key instanceof Key) {
            $path = $key->path();
            $end  = end($path);

            return $end['name'] ?? $end['id'] ?? null;
        }

        return null;
    }

    /**
     * Perform a model insert operation.
     *
     * @return bool
     */
    protected function performInsert(BaseBuilder $query)
    {
        if (false === $this->fireModelEvent('creating')) {
            return false;
        }

        // First we'll need to create a fresh query instance and touch the creation and
        // update timestamps on this model, which are maintained by us for developer
        // convenience. After, we will just continue saving these model instances.
        if ($this->usesTimestamps()) {
            $this->updateTimestamps();
        }

        $attributes = $this->getAttributesForInsert();

        // If the model has an incrementing key, we can use the "insertGetId" method on
        // the query builder, which will give us back the final inserted ID for this
        // table from the database. Not all tables have to be incrementing though.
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
        }

        // If the table isn't incrementing we'll simply insert these attributes as they
        // are. These attribute arrays must contain an "id" column previously placed
        // there by the developer as the manually determined key for these models.
        else {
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

        // We will go ahead and set the exists property to true, so that it is set when
        // the created event is fired, just in case the developer tries to update it
        // during the event. This will allow them to do so and run an update here.
        $this->exists = true;

        $this->wasRecentlyCreated = true;

        $this->fireModelEvent('created', false);

        return true;
    }

    /**
     * Insert the given attributes and set the ID on the model.
     *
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
     * Perform a model update operation.
     *
     * @param BaseBuilder $query
     *
     * @return bool
     */
    protected function performUpsert(Builder $query)
    {
        // If the updating event returns false, we will cancel the update operation so
        // developers can hook Validation systems into their models and cancel this
        // operation if the model does not pass validation. Otherwise, we update.
        if (false === $this->fireModelEvent('updating')) {
            return false;
        }

        // Once we have run the update operation, we will fire the "updated" event for
        // this model instance. This will allow developers to hook into these after
        // models are updated, giving them a chance to do any special processing.
        $dirty = $this->getDirty();

        if (\count($dirty) > 0) {
            // First we need to create a fresh query instance and touch the creation and
            // update timestamp on the model which are maintained by us for developer
            // convenience. Then we will just continue saving the model instances.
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
     * Set the keys for a select query.
     *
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
     * Get the primary key value for a select query.
     *
     * @return mixed
     */
    protected function getKeyForSelectQuery()
    {
        return $this->original['__key__'] ?? $this->getKey();
    }

    // {@inheritdoc}
    /* protected function newBaseQueryBuilder()
    {
        $connection = $this->getConnection();

        return new QueryBuilder($connection);
    } */
}
