<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Query\Concerns;

use AffordableMobiles\EloquentDatastore\Collection;
use Google\Cloud\Datastore\Entity;
use Google\Cloud\Datastore\Key;
use Google\Cloud\Datastore\PropertyMask;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Arr;
use Illuminate\Support\LazyCollection;

trait QueriesDatastore
{
    /**
     * The columns used by the most recent lookup/get execution.
     *
     * @var null|array
     */
    public $lastQueryColumns;

    /**
     * Lookup a single record or multiple records from the database by Key.
     *
     * @param array<int|Key|string>|int|Key|string $key
     * @param array                                $columns
     *
     * @return null|array<string, mixed>|Collection
     */
    public function lookup($key, $columns = ['*'])
    {
        $this->lastQueryColumns = $this->columns ?? Arr::wrap($columns);

        $result = $this->onceWithColumns(Arr::wrap($columns), function () use ($key) {
            $keys = [];
            if (\is_array($key)) {
                if (empty($key)) {
                    return [];
                }
                if ($key[array_key_first($key)] instanceof Key) {
                    $keys = array_values($key);
                } else {
                    foreach ($key as $id) {
                        $keys[] = $this->getKey($id);
                    }
                }
            } elseif ($key instanceof Key) {
                $keys = [$key];
            } else {
                $keys = [$this->getKey($key)];
            }

            $options = [
                'className' => Entity::class,
                'ReadTime'  => $this->readTime,
            ];

            if (!empty($this->columns) && ['*'] !== $this->columns) {
                $options['propertyMask'] = new PropertyMask($this->columns);
            }

            $results = $this->getClient()->lookupBatch($keys, $options);

            if (!isset($results['found'])) {
                return [];
            }

            return $this->processor->processResults($this, $results);
        });

        if (!\is_array($key)) {
            return $result[0] ?? null;
        }

        if ($this->keysOnly) {
            return (new Collection($result))->pluck('__key__');
        }

        return new Collection($result);
    }

    /**
     * Find a model by its primary key.
     * Alias for lookup().
     *
     * @param mixed $key
     * @param array $columns
     *
     * @return null|array<string, mixed>|Collection
     */
    public function find($key, $columns = ['*'])
    {
        return $this->lookup($key, $columns);
    }

    /**
     * Execute the query as a "select" statement.
     *
     * @param array|string $columns
     *
     * @return Collection
     */
    public function get($columns = ['*'])
    {
        $this->lastQueryColumns = $this->columns ?? Arr::wrap($columns);

        $results = $this->onceWithColumns(Arr::wrap($columns), function () {
            $options = [
                'className'   => Entity::class,
                'namespaceId' => $this->namespaceId,
                'ReadTime'    => $this->readTime,
            ];

            $query = $this->getClient()->query($options);

            $query->kind($this->from);

            if (null !== $this->columns && ['*'] !== $this->columns) {
                $query->projection($this->columns);
            }

            if ($this->distinct) {
                if (!\is_array($this->columns) || ['*'] === $this->columns) {
                    throw new \LogicException('Must specify columns to use distinct');
                }
                $query->distinctOn($this->columns);
            }

            if (\is_array($this->wheres) && \count($this->wheres)) {
                foreach ($this->wheres as $filter) {
                    if ('or' === strtolower($filter['boolean'] ?? 'and')) {
                        throw new \LogicException('Datastore does not support OR WHERE clauses.');
                    }

                    if ('Basic' === $filter['type']) {
                        $query->filter($filter['column'], $filter['operator'], $filter['value']);
                    } else {
                        throw new \LogicException('Filter type "'.$filter['type'].'" not implemented');
                    }
                }
            }

            if (\is_array($this->orders) && \count($this->orders)) {
                foreach ($this->orders as $order) {
                    $query->order(
                        $order['column'],
                        'DESC' === strtoupper($order['direction'])
                            ? $query::ORDER_DESCENDING
                            : $query::ORDER_ASCENDING
                    );
                }
            }

            if (null !== $this->offset) {
                $query->offset($this->offset);
            }

            if (null !== $this->limit) {
                $query->limit($this->limit);
            }

            if ($this->keysOnly) {
                $query->keys();
            }

            if (null !== $this->ancestor) {
                $query->hasAncestor($this->ancestor);
            }

            if (null !== $this->startCursor) {
                $query->start($this->startCursor);
            }

            $results = $this->getClient()->runQuery($query, $options);

            return $this->processor->processResults($this, $results, $this->ancestor);
        });

        if ($this->keysOnly) {
            return (new Collection($results))->pluck('__key__');
        }

        return new Collection($results);
    }

    /**
     * Get a collection instance containing the values of a given column.
     *
     * @param string      $column
     * @param null|string $key
     *
     * @return \Illuminate\Support\Collection
     */
    public function pluck($column, $key = null)
    {
        // First, we will need to select the results of the query accounting for the
        // given columns / key. Once we have the results, we will be able to take
        // the results and get the exact data that was requested for the query.
        $queryResult = $this->onceWithColumns(
            null === $key ? [$column] : [$column, $key],
            function () {
                return $this->get();
            }
        );

        if ($queryResult->isEmpty()) {
            return collect();
        }

        $firstRow = $queryResult->first();

        return \is_array($firstRow)
                    ? $this->pluckFromArrayColumn($queryResult, $column, $key)
                    : $this->pluckFromObjectColumn($queryResult, $column, $key);
    }

    /**
     * Execute a query for a single record by ID, or execute the query and get the first result.
     *
     * @param array $columns
     *
     * @return null|array<string, mixed>|mixed
     */
    public function first($columns = ['*'])
    {
        return $this->take(1)->get($columns)->first();
    }

    /**
     * Delete records from the database.
     *
     * @param mixed $key
     *
     * @return int
     */
    public function delete($key = null)
    {
        if (null === $key) {
            $keys = $this->keys()->get()->pluck('__key__')->toArray();
        } else {
            if ($key instanceof Arrayable) {
                $key = $key->toArray();
            }

            if (\is_array($key) && empty($key)) {
                return 0;
            }

            if ($key instanceof Key || (\is_array($key) && reset($key) instanceof Key) || empty($this->from)) {
                $keys = Arr::wrap($key);
            } else {
                $keys = [];
                foreach (Arr::wrap($key) as $id) {
                    $keys[] = $this->getKey($id);
                }
            }
        }

        if (empty($keys)) {
            return 0;
        }

        return $this->getClient()->deleteBatch(array_values($keys));
    }

    /**
     * Insert a new record into the database.
     *
     * @param array $options
     *
     * @return bool
     */
    public function insert(array $values, $options = [])
    {
        if (empty($this->from)) {
            throw new \LogicException('No kind specified');
        }

        // Since every insert gets treated like a batch insert, we will make sure the
        // bindings are structured in a way that is convenient when building these
        // inserts statements by verifying these elements are actually an array.
        if (empty($values)) {
            return true;
        }

        if (!$this->isBatchValuesArray($values)) {
            $values = [$values];
        } else {
            $values = array_values($values);
        }

        $options = array_merge($options, [
            'className' => Entity::class,
        ]);

        $entities = [];
        foreach ($values as $value) {
            if (isset($value['id'])) {
                unset($value['id']);
            }

            if (isset($value['__key__']) && $value['__key__'] instanceof Key) {
                $key = $value['__key__'];
                unset($value['__key__']);
            } else {
                $key = $this->getKey();
            }

            $entities[] = $this->getClient()->entity($key, $value, $options);
        }

        // Finally, we will run this query against the database connection and return
        // the results. We will have to also Flatten these bindings before running
        // the query so they are all in one huge, flattened array for execution.
        return !empty($this->getClient()->insertBatch($entities));
    }

    /**
     * Insert a new record and get the value of the primary key.
     *
     * @param null|string $sequence
     * @param array       $options
     *
     * @return Key
     */
    public function insertGetId(array $values, $sequence = null, $options = [])
    {
        if (empty($this->from)) {
            throw new \LogicException('No kind specified');
        }

        $options = array_merge($options, [
            'className' => Entity::class,
        ]);

        if (isset($values['id'])) {
            unset($values['id']);
        }

        if (isset($values['__key__']) && $values['__key__'] instanceof Key) {
            $key = $values['__key__'];
            unset($values['__key__']);
        } else {
            $key = $this->getKey();
        }

        $entity = $this->getClient()->entity($key, $values, $options);

        return $this->getClient()->insert($entity);
    }

    /**
     * Update a record in the database, or insert it if it doesn't exist.
     *
     * @param array<Key>|Key $keys
     * @param array          $options
     *
     * @return array<Key>|bool
     */
    public function _upsert(array $values, $keys, $options = [])
    {
        if (empty($this->from)) {
            throw new \LogicException('No kind specified');
        }

        if (!\is_array($keys)) {
            if (null === $keys) {
                return true;
            }

            $keys   = [$keys];
            $values = [$values];
        } else {
            if (empty($keys) && empty($values)) {
                return true;
            }

            if (!$this->isBatchValuesArray($values)) {
                $values = [$values];
            }

            $keys   = array_values($keys);
            $values = array_values($values);
        }

        if (\count($keys) !== \count($values)) {
            throw new \LogicException('key count mismatch');
        }

        $options = array_merge($options, [
            'className' => Entity::class,
        ]);

        $entities = [];
        foreach ($values as $index => $value) {
            if (isset($value['id'])) {
                unset($value['id']);
            }

            $key = $keys[$index];

            if (!($key instanceof Key)) {
                throw new \LogicException('not instance of key');
            }

            $entities[] = $this->getClient()->entity($key, $value, $options);
        }

        return $this->getClient()->upsertBatch($entities);
    }

    /**
     * Paginate the given query into a simple paginator using cursor pagination.
     *
     * @param int      $perPage
     * @param array    $columns
     * @param string   $cursorName
     * @param null|int $cursor
     *
     * @return \Illuminate\Contracts\Pagination\CursorPaginator
     */
    public function cursorPaginate($perPage = 15, $columns = ['*'], $cursorName = 'cursor', $cursor = null)
    {
        throw new \LogicException('NEED TO IMPLEMENT');
    }

    /**
     * Paginate the given query into a simple paginator.
     *
     * @param int      $perPage
     * @param array    $columns
     * @param string   $pageName
     * @param null|int $page
     *
     * @return \Illuminate\Contracts\Pagination\Paginator
     */
    public function simplePaginate($perPage = 15, $columns = ['*'], $pageName = 'page', $page = null)
    {
        $page = $page ?: Paginator::resolveCurrentPage($pageName);

        $this->skip(($page - 1) * $perPage)->take($perPage + 1);

        return $this->simplePaginator($this->get($columns), $perPage, $page, [
            'path'     => Paginator::resolveCurrentPath(),
            'pageName' => $pageName,
        ]);
    }

    /**
     * Retrieve the "count" result of the query.
     *
     * @param string $columns
     *
     * @return int
     */
    public function count($columns = '*')
    {
        return $this->clone()->keysOnly()->get($columns)->count();
    }

    /**
     * Determine if any rows exist for the current query.
     *
     * @return bool
     */
    public function exists()
    {
        return $this->count() > 0;
    }

    /**
     * Execute a query for a single record by ID.
     *
     * @param mixed $id
     *
     * @return Key
     */
    public function getKey($id = false)
    {
        if ($id instanceof Key) {
            return $id;
        }

        $options = [
            'namespaceId' => $this->namespaceId,
        ];

        $identifier = (false !== $id && null !== $id && '' !== $id) ? $id : null;

        $key = $this->getClient()->key(
            $this->from,
            $identifier,
            $options
        );

        if (!empty($this->ancestor)) {
            $key->ancestorKey($this->ancestor);
        }

        return $key;
    }

    /**
     * Determine whether the given values array represents a batch of entity attribute maps.
     */
    protected function isBatchValuesArray(array $values): bool
    {
        if (empty($values)) {
            return false;
        }

        foreach ($values as $key => $value) {
            if (!\is_int($key) || !\is_array($value)) {
                return false;
            }
        }

        return true;
    }
}
