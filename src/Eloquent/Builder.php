<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Eloquent;

use AffordableMobiles\EloquentDatastore\Concerns\BuildsQueries;
use AffordableMobiles\EloquentDatastore\Query\Builder as QueryBuilder;
use Google\Cloud\Datastore\DatastoreClient;
use Google\Cloud\Datastore\Key;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class Builder extends EloquentBuilder
{
    use BuildsQueries;

    /**
     * Create a new Eloquent query builder instance.
     */
    public function __construct(QueryBuilder $query)
    {
        parent::__construct($query);
    }

    /**
     * Get Datastore Connection.
     *
     * @return ConnectionInterface
     */
    public function getConnection()
    {
        return $this->query->getConnection();
    }

    /**
     * Get Datastore client.
     *
     * @return DatastoreClient
     */
    public function getClient()
    {
        return $this->query->getConnection()->getClient();
    }

    /**
     * Set a model instance for the model being queried.
     *
     * @return $this
     */
    public function setModel(Model $model)
    {
        $this->model = $model;

        $this->query->from($model->getTable());

        $this->query->namespace($model->getNamespace());

        return $this;
    }

    /**
     * Return the end cursor from the last query.
     */
    public function lastCursor()
    {
        return $this->query->lastCursor();
    }

    /**
     * Set the columns to be selected.
     *
     * @param array|mixed $columns
     *
     * @return $this
     */
    public function select($columns = ['*'])
    {
        $columns = \is_array($columns) ? $columns : \func_get_args();

        // Translate the key alias before passing to the base builder
        $translatedColumns = $this->translateKeyAliasForColumns($columns);

        // Call the underlying Query\Builder's select
        $this->query->lastQueryColumns = null;
        $this->query->select($translatedColumns);

        return $this;
    }

    /**
     * Execute the query as a "select" statement.
     *
     * @param array|string $columns
     *
     * @return Collection|static[]
     */
    public function get($columns = ['*'])
    {
        $columns = \is_array($columns) ? $columns : \func_get_args();

        $builder = $this->applyScopes();

        $wheres = $builder->getQuery()->wheres;

        // OPTIMIZATION: Convert single Key lookup to find() (Cached)
        if (
            1            === \count($wheres)
            && 'Basic'   === $wheres[0]['type']
            && '__key__' === $wheres[0]['column']
            && \in_array(strtoupper((string) $wheres[0]['operator']), ['=', 'EQUAL'], true)
            && $wheres[0]['value'] instanceof Key
            && null === $builder->getQuery()->offset
            && (null === $builder->getQuery()->limit || $builder->getQuery()->limit >= 1)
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

            $effectiveColumns = (!empty($builder->getQuery()->columns) && \in_array('*', $columns, true))
                ? $builder->getQuery()->columns
                : $columns;

            $result = $cleanBuilder->find($key, $effectiveColumns);

            if ($result instanceof Model) {
                return $this->getModel()->newCollection([$result]);
            }

            return $this->getModel()->newCollection();
        }

        return parent::get($columns);
    }

    /**
     * Get the hydrated models without eager loading.
     *
     * @param array|string $columns
     *
     * @return Model[]|static[]
     */
    public function getModels($columns = ['*'])
    {
        $columns           = \is_array($columns) ? $columns : \func_get_args();
        $translatedColumns = $this->translateKeyAliasForColumns($columns);

        return $this->hydrate(
            $this->query->get($translatedColumns)->all()
        )->all();
    }

    /**
     * Get an array with the values of a given column, translating custom primary key aliases.
     *
     * @param string      $column
     * @param null|string $key
     *
     * @return \Illuminate\Support\Collection
     */
    public function pluck($column, $key = null)
    {
        [$translatedColumn] = $this->translateKeyAliasForColumns([$column]);
        $translatedKey      = null !== $key ? $this->translateKeyAliasForColumns([$key])[0] : null;

        $results = $this->toBase()->pluck($translatedColumn, $translatedKey);

        if (
            !$this->model->hasAnyGetMutator($column)
            && !$this->model->hasCast($column)
            && !\in_array($column, $this->model->getDates(), true)
        ) {
            return $results;
        }

        return $results->map(function ($value) use ($column) {
            return $this->model->newFromBuilder([$column => $value])->{$column};
        });
    }

    public function find($id, $columns = ['*'])
    {
        if (null === $id || '' === $id || false === $id) {
            return null;
        }

        $translatedColumns = $this->translateKeyAliasForColumns(
            \is_array($columns) ? $columns : [$columns]
        );

        $key = $this->model->getKey($id);

        $result = $this->query->cacheTags([
            $this->model->getCacheTagForFind($key),
        ])->find(
            $key,
            $translatedColumns,
        );

        if (null === $result) {
            return null;
        }

        return $this->hydrate([
            $result,
        ])->first();
    }

    /**
     * Find multiple models by their primary keys.
     *
     * @param array|Arrayable $ids
     * @param array           $columns
     *
     * @return Collection
     */
    public function findMany($ids, $columns = ['*'])
    {
        $ids = $ids instanceof Arrayable ? $ids->toArray() : $ids;

        if (empty($ids)) {
            return $this->model->newCollection();
        }

        return $this->lookup($ids, $columns);
    }

    public function insert(array $values, $options = [])
    {
        if (empty($options) && \method_exists($this->model, 'getQueryOptions')) {
            $options = $this->model->getQueryOptions();
        }

        return $this->query->insert($values, $options);
    }

    public function insertGetId(array $values, $sequence = null, $options = [])
    {
        if (empty($options) && \method_exists($this->model, 'getQueryOptions')) {
            $options = $this->model->getQueryOptions();
        }

        return $this->query->insertGetId($values, $sequence, $options);
    }

    public function _upsert(array $values, $keys, $options = [])
    {
        if (empty($options) && \method_exists($this->model, 'getQueryOptions')) {
            $options = $this->model->getQueryOptions();
        }

        return $this->query->_upsert($values, $keys, $options);
    }

    public function lookup($key, $columns = ['*'])
    {
        if (null === $key || '' === $key || false === $key) {
            return null;
        }

        if (empty($columns)) {
            $columns = ['*'];
        }

        $translatedColumns = $this->translateKeyAliasForColumns(
            \is_array($columns) ? $columns : [$columns]
        );

        if (\is_array($key)) {
            $key = array_values(array_filter(
                $key,
                static fn ($id) => null !== $id && '' !== $id && false !== $id
            ));

            if (empty($key)) {
                return $this->model->newCollection();
            }

            $key = array_map(fn ($id) => $id instanceof Key ? $id : $this->model->getKey($id), $key);

            $results = $this->query->lookup($key, $translatedColumns);

            return $this->hydrate($results);
        }

        $key = $key instanceof Key ? $key : $this->model->getKey($key);

        $result = $this->query->find(
            $key,
            $translatedColumns,
        );

        if (null === $result) {
            return null;
        }

        return $this->hydrate([
            $result,
        ])->first();
    }

    /**
     * Get the first record matching the attributes or instantiate it.
     *
     * @return Model|static
     */
    public function firstOrNew(array $attributes = [], \Closure|array $values = [])
    {
        if (null !== ($instance = $this->where($attributes)->first())) {
            return $instance;
        }

        return $this->newModelInstance(array_merge($attributes, value($values)));
    }

    /**
     * Get the first record matching the attributes or create it.
     *
     * @param (\Closure(): array)|array $values
     *
     * @return Model|static
     */
    public function firstOrCreate(array $attributes = [], \Closure|array $values = [])
    {
        if (null !== ($instance = $this->where($attributes)->first())) {
            return $instance;
        }

        return tap($this->newModelInstance(array_merge($attributes, value($values))), static function ($instance): void {
            $instance->save();
        });
    }

    /**
     * Add a basic where clause to the query.
     *
     * @param array|\Closure|string $column
     * @param mixed                 $operator
     * @param mixed                 $value
     * @param string                $boolean
     *
     * @return $this
     */
    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        if ($column instanceof \Closure && null === $operator) {
            if ('or' === strtolower($boolean)) {
                throw new \LogicException('Datastore does not support nested OR WHERE clauses.');
            }

            $column($this);

            return $this;
        }

        // Get the model's primary key name (e.g., 'id' or 'uuid')
        $keyName = $this->model->getKeyName();

        // Case 1: where(['uuid' => '123', 'name' => 'John']) or where([['uuid', '>', '123']])
        if (\is_array($column)) {
            foreach ($column as $key => $val) {
                if ($key === $keyName || '__key__' === $key) {
                    // Remap this part of the array query
                    $this->whereKey($val, $boolean);
                    unset($column[$key]);
                } elseif (\is_int($key) && \is_array($val)) {
                    $tupleValues = array_values($val);
                    if (2 === \count($tupleValues)) {
                        $this->where($tupleValues[0], '=', $tupleValues[1], $boolean);
                    } elseif (3 === \count($tupleValues)) {
                        $this->where($tupleValues[0], $tupleValues[1], $tupleValues[2], $boolean);
                    } elseif (\count($tupleValues) >= 4) {
                        $this->where($tupleValues[0], $tupleValues[1], $tupleValues[2], $tupleValues[3]);
                    }
                    unset($column[$key]);
                }
            }

            if (empty($column)) {
                return $this;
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

            return parent::where('__key__', $operator, $key, $boolean);
        }

        // Case 3: All other queries (e.g., where('name', ...))
        return parent::where($column, $operator, $value, $boolean);
    }

    /**
     * Add an "or where" clause to the query.
     *
     * @param array|\Closure|string $column
     * @param mixed                 $operator
     * @param mixed                 $value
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
     * Add a "where key" clause to the query.
     *
     * @param mixed $id
     * @param mixed $boolean
     *
     * @return $this
     */
    public function whereKey($id, $boolean = 'and')
    {
        if ($id instanceof Key) {
            $this->query->where('__key__', '=', $id, $boolean);

            return $this;
        }

        if (\is_array($id) || $id instanceof Arrayable) {
            $id = $id instanceof Arrayable ? $id->toArray() : $id;

            // Datastore does not support 'IN' queries on the key.
            // This is a limitation. We can only support a single key.
            if (\count($id) > 1) {
                throw new \LogicException('Datastore does not support WHERE KEY IN (...) queries. Use lookup() instead.');
            }

            if (empty($id)) {
                if ('or' === strtolower((string) $boolean)) {
                    throw new \LogicException('Datastore does not support OR WHERE clauses.');
                }

                // Emulate a "where 1=0" by adding a null key sentinel filter
                $this->query->wheres[] = [
                    'type'     => 'Basic',
                    'column'   => '__key__',
                    'operator' => '=',
                    'value'    => null,
                    'boolean'  => $boolean,
                ];

                return $this;
            }

            $id = head($id);
        }

        if (null === $id || '' === $id || false === $id) {
            if ('or' === strtolower((string) $boolean)) {
                throw new \LogicException('Datastore does not support OR WHERE clauses.');
            }

            $this->query->wheres[] = [
                'type'     => 'Basic',
                'column'   => '__key__',
                'operator' => '=',
                'value'    => null,
                'boolean'  => $boolean,
            ];

            return $this;
        }

        $key = $this->model->getKey($id);

        $this->query->where('__key__', '=', $key, $boolean);

        return $this;
    }

    /**
     * Create a collection of models from plain arrays.
     *
     * @return Collection<int, TModel>
     */
    public function hydrate(array $items)
    {
        $instance = $this->newModelInstance();

        $effectiveColumns = $this->query->lastQueryColumns ?? $this->query->columns;

        // Check if the query was a projection (partial load)
        // If columns is set and does not contain '*', it's partial.
        $isPartial = !empty($effectiveColumns) && !\in_array('*', (array) $effectiveColumns, true);

        // Also check if keysOnly mode was enabled on the underlying query builder
        if ($this->query instanceof QueryBuilder && $this->query->isKeysOnly()) {
            $isPartial = true;
        }

        return $instance->newCollection(array_map(static function ($item) use ($instance, $isPartial, $items) {
            $model = $instance->newFromBuilder($item);

            // Mark the model as partial so save() can block updates to prevent data loss
            if ($isPartial) {
                $model->isPartial = true;
            }

            if (\count($items) > 1) {
                $model->preventsLazyLoading = Model::preventsLazyLoading();
            }

            return $model;
        }, $items));
    }

    /**
     * Translates the dynamic $primaryKey alias (e.g., 'uuid') to the
     * base query builder's hardcoded 'id' alias.
     *
     * @return array
     */
    private function translateKeyAliasForColumns(array $columns)
    {
        // Get the model's dynamic primary key name (e.g., 'uuid')
        $modelKeyName = $this->model->getKeyName();

        // Get the model-agnostic hardcoded key name
        $baseKeyName = 'id';

        // If the names are the same, no translation is needed.
        if ($modelKeyName === $baseKeyName) {
            return $columns;
        }

        // Remap the dynamic key to the base key for the query
        return array_map(static function ($column) use ($modelKeyName, $baseKeyName) {
            if (\is_string($column) && $column === $modelKeyName) {
                return $baseKeyName;
            }

            return $column;
        }, $columns);
    }
}
