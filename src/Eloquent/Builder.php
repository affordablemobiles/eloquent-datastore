<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Eloquent;

use AffordableMobiles\EloquentDatastore\Concerns\BuildsQueries;
use Google\Cloud\Datastore\Key;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\Eloquent\Builder as BaseBuilder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;

class Builder extends BaseBuilder
{
    use BuildsQueries;

    /**
     * The methods that should be returned from query builder.
     *
     * @var array<int, string>
     */
    protected $passthru = [
        'insert', 'insertGetId', 'getBindings', 'toSql',
        'exists', 'count', 'min', 'max', 'avg', 'sum', 'getConnection',
        '_upsert', 'lookup', 'getCache', 'getCacheKey',
    ];

    /**
     * Get the first record matching the attributes or instantiate it.
     *
     * @return \AffordableMobiles\EloquentDatastore\Eloquent\Model|static
     */
    public function firstOrNew(array $attributes = [], \Closure|array $values = [])
    {
        if (null !== ($instance = $this->where($attributes)->first())) {
            return $instance;
        }

        return $this->newModelInstance(array_merge($attributes, value($values)));
    }

    /**
     * Get the first record matching the attributes. If the record is not found, create it.
     *
     * @return \AffordableMobiles\EloquentDatastore\Eloquent\Model|static
     */
    public function firstOrCreate(array $attributes = [], \Closure|array $values = [])
    {
        if (null === ($instance = (clone $this)->where($attributes)->first())) {
            $instance = $this->create(array_merge($attributes, value($values)));
        }

        return $instance;
    }

    /**
     * Create or update a record matching the attributes, and fill it with values.
     *
     * @return \AffordableMobiles\EloquentDatastore\Eloquent\Model|static
     */
    public function updateOrCreate(array $attributes, \Closure|array $values = [])
    {
        return tap($this->firstOrNew($attributes), static function ($instance) use ($values): void {
            $instance->fill(value($values))->save();
        });
    }

    /**
     * Save a new model and return the instance.
     *
     * @return \AffordableMobiles\EloquentDatastore\Eloquent\Model|$this
     */
    public function create(array $attributes = [])
    {
        return tap($this->newModelInstance($attributes), static function ($instance): void {
            $instance->save();
        });
    }

    /**
     * Execute the query as a "select" statement.
     *
     * @param array|string $columns
     *
     * @return \AffordableMobiles\EloquentDatastore\Eloquent\Collection|static[]
     */
    public function get($columns = ['*'])
    {
        $builder = $this->applyScopes();

        $wheres = $builder->getQuery()->wheres ?? [];

        // OPTIMIZATION: Convert single Key lookup to find() (Cached)
        if (
            1            === \count($wheres)
            && 'Basic'   === $wheres[0]['type']
            && '__key__' === $wheres[0]['column']
            && '='       === $wheres[0]['operator']
            && $wheres[0]['value'] instanceof Key
        ) {
            $ancestor = $builder->getQuery()->getAncestor();
            $key      = $wheres[0]['value'];

            $cleanBuilder = $this->getModel()->newQuery();

            if ($ancestor) {
                $cleanBuilder->hasAncestor($ancestor);
            }
            if ($builder->getQuery()->isKeysOnly()) {
                $cleanBuilder->keys();
            }

            $effectiveColumns = (!empty($builder->getQuery()->columns) && ['*'] === $columns)
                ? $builder->getQuery()->columns
                : $columns;

            $result = $cleanBuilder->find($key, $effectiveColumns);

            if (null === $result) {
                return $this->getModel()->newCollection();
            }

            return $this->getModel()->newCollection([$result]);
        }

        // Standard execution
        $models = $builder->getModels($columns);

        if ($builder->getQuery()->isKeysOnly()) {
            return $models;
        }

        if (\count($models) > 0) {
            $models = $builder->eagerLoadRelations($models);
        }

        return $builder->getModel()->newCollection($models);
    }

    /**
     * Find a model by its primary key.
     *
     * @param mixed $id
     * @param array $columns
     *
     * @return null|\AffordableMobiles\EloquentDatastore\Eloquent\Collection|\AffordableMobiles\EloquentDatastore\Eloquent\Model|static|static[]
     */
    public function find($id, $columns = ['*'])
    {
        if (\is_array($id) || $id instanceof Arrayable) {
            return $this->findMany($id, $columns);
        }

        // Ensure a full Key is constructed, respecting any ancestors set on the query.
        $key = $this->model->getKey($id);
        if (!empty($this->query->ancestor) && !isset($key->path()[1])) {
            $key->ancestorKey($this->query->ancestor);
        }

        $result = $this->query->find($key, $columns);

        if (null === $result) {
            return null;
        }

        if ($this->query->isKeysOnly()) {
            return $result['__key__'];
        }

        return $this->hydrate([$result])->first();
    }

    /**
     * Find multiple models by their primary keys.
     *
     * @param Arrayable|array $ids
     * @param array           $columns
     *
     * @return \AffordableMobiles\EloquentDatastore\Eloquent\Collection
     */
    public function findMany($ids, $columns = ['*'])
    {
        $ids = $ids instanceof Arrayable ? $ids->toArray() : $ids;

        if (empty($ids)) {
            return $this->model->newCollection();
        }

        // Ensure full Keys are constructed for all IDs.
        $keys = array_map(function ($id) {
            $key = $this->model->getKey($id);
            if (!empty($this->query->ancestor) && !isset($key->path()[1])) {
                $key->ancestorKey($this->query->ancestor);
            }

            return $key;
        }, $ids);

        $results = $this->query->lookup($keys, $columns);

        if ($this->query->isKeysOnly()) {
            return $results;
        }

        return $this->hydrate($results->all());
    }

    /**
     * Find a model by its primary key or throw an exception.
     *
     * @param mixed $id
     * @param array $columns
     *
     * @return \AffordableMobiles\EloquentDatastore\Eloquent\Collection|\AffordableMobiles\EloquentDatastore\Eloquent\Model|static|static[]
     *
     * @throws ModelNotFoundException
     */
    public function findOrFail($id, $columns = ['*'])
    {
        $result = $this->find($id, $columns);

        $id = $id instanceof Arrayable ? $id->toArray() : $id;

        if (\is_array($id)) {
            if (\count($result) === \count(array_unique($id))) {
                return $result;
            }
        } elseif (null !== $result) {
            return $result;
        }

        throw (new ModelNotFoundException())->setModel(
            \get_class($this->model),
            $id
        );
    }

    /**
     * Add a basic where clause to the query, remapping the model's primary key
     * to a Datastore Key lookup.
     *
     * @param array|\Closure|\Illuminate\Database\Query\Expression|string $column
     * @param mixed                                                       $operator
     * @param mixed                                                       $value
     * @param string                                                      $boolean
     *
     * @return $this
     */
    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        $keyName = $this->model->getKeyName();

        // Case 1: where(['uuid' => '123', 'name' => 'John'])
        if (\is_array($column)) {
            foreach ($column as $key => $val) {
                if ($key === $keyName) {
                    // Remap this part of the array query
                    $this->whereKey($val, $boolean);
                    unset($column[$keyName]);
                }
            }

            // Let the parent handle the rest of the array (e.g., 'name' => 'John')
            return parent::where($column, $operator, $value, $boolean);
        }

        // Case 2: where('uuid', '123') or where('uuid', '=', '123') or where('uuid', '>', '123')
        if (\is_string($column) && ($column === $keyName || '__key__' === $column)) {
            [$value, $operator] = $this->query->prepareValueAndOperator(
                $value,
                $operator,
                2 === \func_num_args()
            );

            if (null === $operator || '=' === $operator || 'EQUAL' === strtoupper((string) $operator)) {
                return $this->whereKey($value, $boolean);
            }

            $key = $value instanceof Key ? $value : $this->model->getKey($value);
            if (!empty($this->query->ancestor) && !isset($key->path()[1])) {
                $key->ancestorKey($this->query->ancestor);
            }

            $this->query->where('__key__', $operator, $key, $boolean);

            return $this;
        }

        // Case 3: Standard column ('name', 'John') or Closure
        return parent::where(...\func_get_args());
    }

    /**
     * Add an "or where" clause to the query.
     *
     * @param array|\Closure|\Illuminate\Database\Query\Expression|string $column
     * @param mixed                                                       $operator
     * @param mixed                                                       $value
     *
     * @return $this
     */
    public function orWhere($column, $operator = null, $value = null)
    {
        [$value, $operator] = $this->query->prepareValueAndOperator(
            $value,
            $operator,
            2 === \func_num_args()
        );

        return $this->where($column, $operator, $value, 'or');
    }

    /**
     * Add a where clause on the primary key to the query.
     *
     * @param mixed  $id
     * @param string $boolean
     *
     * @return $this
     */
    public function whereKey($id, $boolean = 'and')
    {
        if ($id instanceof Model) {
            $id = $id->getKey();
        }

        if (\is_array($id) || $id instanceof Arrayable) {
            $ids  = $id instanceof Arrayable ? $id->toArray() : $id;
            $keys = array_map(function ($singleId) {
                if ($singleId instanceof Model) {
                    $singleId = $singleId->getKey();
                }

                $key = $this->model->getKey($singleId);
                if (!empty($this->query->ancestor) && !isset($key->path()[1])) {
                    $key->ancestorKey($this->query->ancestor);
                }

                return $key;
            }, $ids);

            $this->query->whereIn('__key__', $keys, $boolean);

            return $this;
        }

        $key = $this->model->getKey($id);
        if (!empty($this->query->ancestor) && !isset($key->path()[1])) {
            $key->ancestorKey($this->query->ancestor);
        }

        $this->query->where('__key__', '=', $key, $boolean);

        return $this;
    }

    /**
     * Create a collection of models from plain arrays.
     *
     * @return \AffordableMobiles\EloquentDatastore\Eloquent\Collection
     */
    public function hydrate(array $items)
    {
        $instance = $this->newModelInstance();

        $effectiveColumns = $this->query->columns ?? $this->query->lastQueryColumns;
        $isPartial        = !empty($effectiveColumns) && ['*'] !== $effectiveColumns;

        return $instance->newCollection(array_map(function ($item) use ($instance, $isPartial) {
            $model = $instance->newFromBuilder($item);

            if ($isPartial) {
                $model->isPartial = true;
            }

            return $model;
        }, $items));
    }

    /**
     * Get the hydrated models without eager loading.
     *
     * @param array|string $columns
     *
     * @return \AffordableMobiles\EloquentDatastore\Eloquent\Model[]|static[]
     */
    public function getModels($columns = ['*'])
    {
        $results = $this->query->get($columns);

        if ($this->query->isKeysOnly()) {
            return $results->all();
        }

        return $this->hydrate($results->all())->all();
    }
}
