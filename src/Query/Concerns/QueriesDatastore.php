<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Query\Concerns;

use AffordableMobiles\EloquentDatastore\Client\DatastoreClient;
use AffordableMobiles\EloquentDatastore\Collection;
use Google\Cloud\Core\ExponentialBackoff;
use Google\Cloud\Datastore\Key;
use Google\Cloud\Datastore\Query\Query;
use Google\Cloud\Datastore\V1\PropertyMask;
use Illuminate\Contracts\Pagination\CursorPaginator;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Pagination\Cursor;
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
     * Retrieve a single entity using key.
     *
     * @param mixed $key
     * @param mixed $columns
     */
    public function lookup($key, $columns = ['*'])
    {
        $wrappedColumns         = Arr::wrap($columns);
        $this->lastQueryColumns = $this->columns ?? $wrappedColumns;

        if (null === $key) {
            return null;
        }

        if (\is_array($key) && empty($key)) {
            return [];
        }

        return $this->onceWithColumns($wrappedColumns, function () use ($key) {
            if (\in_array('*', $this->columns, true)) {
                $this->columns = [];
            }

            $clientOptions = [];

            if ($this->keysOnly) {
                $clientOptions['propertyMask'] = (new PropertyMask())
                    ->setPaths(['__key__'])
                ;
            } elseif (!empty($this->columns)) {
                $properties = array_values(array_filter(
                    $this->columns,
                    static fn ($col) => !\in_array($col, ['id', '_key', '_keys', '__key__', '__parent__'], true)
                ));

                $clientOptions['propertyMask'] = (new PropertyMask())
                    ->setPaths(!empty($properties) ? $properties : ['__key__'])
                ;
            }

            $logQuery    = 'datastore:lookup'.(\is_array($key) ? 'Batch' : '');
            $logBindings = [
                'keys'    => \is_array($key) ? array_map(static fn (Key $k) => $k->path(), $key) : $key->path(),
                'options' => $clientOptions,
            ];

            return $this->connection->runWithLogging($logQuery, $logBindings, function () use ($key, $clientOptions) {
                if (\is_array($key)) {
                    $found = [];

                    foreach (array_chunk(array_values($key), 1000) as $chunk) {
                        $result = (new ExponentialBackoff(6, [DatastoreClient::class, 'shouldRetry']))->execute(
                            [$this->getClient(), 'lookupBatch'],
                            [$chunk, $clientOptions],
                        );

                        foreach ($result['found'] ?? [] as $res) {
                            $found[] = $this->processor->processSingleResult($this, $res);
                        }
                    }

                    return $found;
                }

                $result = (new ExponentialBackoff(6, [DatastoreClient::class, 'shouldRetry']))->execute(
                    [$this->getClient(), 'lookup'],
                    [$key, $clientOptions],
                );

                if (!$result || empty($result)) {
                    return null;
                }

                return $this->processor->processSingleResult($this, $result);
            });
        });
    }

    public function get($columns = ['*'])
    {
        $wrappedColumns         = Arr::wrap($columns);
        $this->lastQueryColumns = $this->columns ?? $wrappedColumns;

        return $this->onceWithColumns($wrappedColumns, function () {
            if (\in_array('*', $this->columns, true)) {
                $this->columns = [];
            }

            if (null !== $this->limit && $this->limit <= 0) {
                $this->endCursor = null;

                return new Collection();
            }

            $projectionColumns  = [];
            $keysOnlyProjection = false;

            if (!empty($this->columns)) {
                $projectionColumns = array_values(array_filter(
                    $this->columns,
                    static fn ($col) => !\in_array($col, ['id', '_key', '_keys', '__key__', '__parent__'], true)
                ));

                if (empty($projectionColumns)) {
                    $keysOnlyProjection = true;
                }
            }

            if (true === $this->distinct) {
                if (empty($projectionColumns)) {
                    throw new \LogicException('must specify columns for distinct query');
                }
            } elseif (\is_array($this->distinct)) {
                $distinctColumns = array_values(array_filter(
                    $this->distinct,
                    static fn ($col) => !\in_array($col, ['id', '_key', '_keys', '__key__', '__parent__'], true)
                ));
                if (empty($distinctColumns)) {
                    throw new \LogicException('must specify columns for distinct query');
                }
                if (empty($projectionColumns) && !$keysOnlyProjection) {
                    $projectionColumns      = $distinctColumns;
                    $this->lastQueryColumns = $distinctColumns;
                }
            }

            $query = $this->getClient()->query()->kind($this->from)
                ->projection($projectionColumns)
                ->offset($this->offset)
                ->limit($this->limit)
            ;

            if ($this->keysOnly || $keysOnlyProjection) {
                $query->keysOnly();
            }

            if ($this->ancestor instanceof Key) {
                $query->hasAncestor($this->ancestor);
            }

            if (false !== $this->startCursor && null !== $this->startCursor) {
                $query->start($this->startCursor);
            }

            if (true === $this->distinct) {
                $query->distinctOn($projectionColumns);
            } elseif (\is_array($this->distinct)) {
                $query->distinctOn($distinctColumns);
            }

            if (\is_array($this->wheres) && \count($this->wheres)) {
                foreach ($this->wheres as $filter) {
                    if ('or' === strtolower($filter['boolean'] ?? 'and')) {
                        throw new \LogicException('Datastore does not support OR WHERE clauses.');
                    }

                    if ('Basic' === $filter['type']) {
                        if ('__key__' === $filter['column'] && null === $filter['value']) {
                            $this->endCursor = null;

                            return new Collection();
                        }

                        $operator = match (strtoupper((string) $filter['operator'])) {
                            'EQUAL'                 => Query::OP_EQUALS,
                            'LESS_THAN'             => Query::OP_LESS_THAN,
                            'GREATER_THAN'          => Query::OP_GREATER_THAN,
                            'LESS_THAN_OR_EQUAL'    => Query::OP_LESS_THAN_OR_EQUAL,
                            'GREATER_THAN_OR_EQUAL' => Query::OP_GREATER_THAN_OR_EQUAL,
                            default                 => $filter['operator'],
                        };
                        $query->filter(
                            $filter['column'],
                            $operator,
                            $this->normalizeDatastoreValue($filter['value'])
                        );
                    } else {
                        throw new \LogicException('Filter type "'.$filter['type'].'" not implemented');
                    }
                }
            }

            if (\is_array($this->orders) && \count($this->orders)) {
                foreach ($this->orders as $order) {
                    $direction = 'DESC' === strtoupper($order['direction']) ? Query::ORDER_DESCENDING : Query::ORDER_ASCENDING;
                    $query->order($order['column'], $direction);
                }
            }

            $logQuery    = 'datastore:runQuery';
            $logBindings = [
                'kind'       => $this->from,
                'projection' => $projectionColumns,
                'wheres'     => $this->wheres,
                'orders'     => $this->orders,
                'limit'      => $this->limit,
                'offset'     => $this->offset,
                'ancestor'   => $this->ancestor instanceof Key ? $this->ancestor->path() : false,
                'keysOnly'   => $this->keysOnly || $keysOnlyProjection,
                'distinctOn' => $this->distinct,
                'options'    => $this->getClientOptions(),
            ];

            $results = $this->connection->runWithLogging($logQuery, $logBindings, fn () => (new ExponentialBackoff(6, [DatastoreClient::class, 'shouldRetry']))->execute(
                [$this->getClient(), 'runQuery'],
                [$query, $this->getClientOptions()]
            ));

            $results         = $this->processor->processResults($this, $results, $this->ancestor);
            $this->endCursor = $results['cursor'];

            return $results['results'];
        });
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
        $queryResult = $this->get(null === $key ? [$column] : [$column, $key]);

        if (empty($queryResult)) {
            return collect();
        }
        if ($queryResult instanceof Collection && $queryResult->isEmpty()) {
            return collect();
        }

        $firstRow = $queryResult instanceof Collection ? $queryResult->first() : reset($queryResult);

        return \is_array($firstRow)
                    ? $this->pluckFromArrayColumn($queryResult, $column, $key)
                    : $this->pluckFromObjectColumn($queryResult, $column, $key);
    }

    /**
     * Key Only Query.
     */
    public function getKeys()
    {
        return $this->keys()->get()->pluck('__key__');
    }

    /**
     * Key Only Query.
     */
    public function keysOnly()
    {
        return $this->keys();
    }

    public function delete($key = null)
    {
        if (null === $key) {
            $keys = $this->keys()->get()->pluck('__key__')->toArray();

            if (empty($keys)) {
                return 0;
            }
        } else {
            if (\is_array($key) && empty($key)) {
                return 0;
            }

            if ($key instanceof Key || (\is_array($key) && reset($key) instanceof Key) || empty($this->from)) {
                $keys = Arr::wrap($key);
            } else {
                if (\is_array($key)) {
                    $keys = array_map(fn ($id) => $this->getKey($id), $key);
                } else {
                    $keys = [$this->getKey($key)];
                }
            }
        }

        $logQuery    = 'datastore:deleteBatch';
        $logBindings = [
            'keys' => array_map(static fn (Key $k) => $k->path(), $keys),
        ];

        return $this->connection->runWithLogging($logQuery, $logBindings, function () use ($keys) {
            $lastResult = null;

            foreach (array_chunk(array_values($keys), 500) as $chunk) {
                $lastResult = (new ExponentialBackoff(6, [DatastoreClient::class, 'shouldRetry']))->execute(
                    [$this->getClient(), 'deleteBatch'],
                    [$chunk]
                );
            }

            return $lastResult;
        });
    }

    public function insert(array $values, $options = [])
    {
        if (empty($this->from)) {
            throw new \LogicException('No kind/table specified');
        }

        if (empty($values)) {
            return true;
        }

        if (!$this->isBatchValuesArray($values)) {
            $values = [$values];
        } else {
            $values = array_values($values);
            foreach ($values as $skey => $svalue) {
                ksort($svalue);
                $values[$skey] = $svalue;
            }
        }

        $this->applyBeforeQueryCallbacks();

        $entities = [];

        foreach ($values as $index => $value) {
            $key = null;

            if (isset($value['id'])) {
                $key = $this->getKey($value['id'], [
                    'identifierType' => Key::TYPE_NAME,
                ]);
                unset($value['id']);
            } elseif (isset($value['__key__'])) {
                $key = $value['__key__'] instanceof Key ? $value['__key__'] : null;
                unset($value['__key__']);
            }

            if (null === $key) {
                $key = $this->getKey(null);
            }

            $entities[] = $this->getClient()->entity($key, $this->normalizeDatastoreValue($value), $options);
        }

        $logQuery    = 'datastore:insertBatch';
        $logBindings = [
            'count' => \count($entities),
            'keys'  => array_map(static fn ($e) => $e->key()->path(), $entities),
        ];

        $result = $this->connection->runWithLogging(
            $logQuery,
            $logBindings,
            fn () => $this->getClient()->insertBatch($entities)
        );

        return false !== $result;
    }

    /**
     * Insert a new record and get the value of the primary key.
     *
     * @param null|string $sequence
     * @param mixed       $options
     */
    public function insertGetId(array $values, $sequence = null, $options = []): Key
    {
        if (empty($this->from)) {
            throw new \LogicException('No kind/table specified');
        }

        $key = null;

        if (isset($values['id'])) {
            throw new \LogicException('insertGetId with key set');
        }
        if (isset($values['__key__'])) {
            $key = $values['__key__'] instanceof Key ? $values['__key__'] : null;
            unset($values['__key__']);
        }

        if (null === $key) {
            $key = $this->getKey(null);
        }

        $entity = $this->getClient()->entity($key, $this->normalizeDatastoreValue($values), $options);

        $logQuery    = 'datastore:insert';
        $logBindings = [
            'key' => $entity->key()->path(),
        ];

        return $this->connection->runWithLogging(
            $logQuery,
            $logBindings,
            fn () => $this->getClient()->insert($entity)
        );
    }

    public function _upsert(array $values, $keys, $options = [])
    {
        if (empty($this->from)) {
            throw new \LogicException('No kind/table specified');
        }

        if (!\is_array($keys)) {
            if (empty($values) && null === $keys) {
                return true;
            }
            $keys = [$keys];
        } elseif (empty($values) && empty($keys)) {
            return true;
        }

        if (!$this->isBatchValuesArray($values)) {
            $values = [$values];
            $keys   = array_values($keys);
        } else {
            if (!empty(array_diff_key($values, $keys))) {
                $keys   = array_values($keys);
                $values = array_values($values);
            }

            foreach ($values as $skey => $svalue) {
                ksort($svalue);
                $values[$skey] = $svalue;
            }
        }

        if (\count($keys) !== \count($values)) {
            throw new \LogicException('key count mismatch');
        }

        $entities = [];

        foreach ($values as $index => $value) {
            if (isset($value['id'])) {
                unset($value['id']);
            }

            $key = $keys[$index] ?? null;

            if ($key instanceof Key) {
                $entities[] = $this->getClient()->entity($key, $this->normalizeDatastoreValue($value), $options);
            } else {
                throw new \LogicException('invalid key');
            }
        }

        $logQuery    = 'datastore:upsertBatch';
        $logBindings = [
            'count' => \count($entities),
            'keys'  => array_map(static fn ($e) => $e->key()->path(), $entities),
        ];

        return $this->connection->runWithLogging(
            $logQuery,
            $logBindings,
            fn () => $this->getClient()->upsertBatch($entities)
        );
    }

    /**
     * @param null|int           $perPage
     * @param array              $columns
     * @param string             $cursorName
     * @param null|Cursor|string $cursor
     *
     * @return CursorPaginator
     */
    public function cursorPaginate($perPage = 15, $columns = ['*'], $cursorName = 'cursor', $cursor = null)
    {
        throw new \LogicException('NEED TO IMPLEMENT');
    }

    /**
     * @return LazyCollection
     */
    public function cursor()
    {
        return $this->lazy();
    }

    /**
     * @return bool
     */
    public function exists()
    {
        $limit = $this->ancestor instanceof Key ? 2 : 1;

        return $this->clone()->keysOnly()->take($limit)->get('*')->count() > 0;
    }

    /**
     * @param string $columns
     *
     * @return int
     */
    public function count($columns = '*')
    {
        return $this->clone()->keysOnly()->get($columns)->count();
    }

    /**
     * @param string $boolean
     * @param mixed  $callback
     *
     * @return $this
     */
    public function whereNested($callback, $boolean = 'and')
    {
        if ('or' === strtolower($boolean)) {
            throw new \LogicException('Datastore does not support nested OR WHERE clauses.');
        }

        $callback($this);

        return $this;
    }

    public function selectSub($query, $as): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function selectRaw($expression, array $bindings = []): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function fromSub($query, $as): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function fromRaw($expression, $bindings = []): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function join($table, $first, $operator = null, $second = null, $type = 'inner', $where = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function joinWhere($table, $first, $operator, $second, $type = 'inner'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function joinSub($query, $as, $first, $operator = null, $second = null, $type = 'inner', $where = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function leftJoin($table, $first, $operator = null, $second = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function leftJoinWhere($table, $first, $operator, $second): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function leftJoinSub($query, $as, $first, $operator = null, $second = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function rightJoin($table, $first, $operator = null, $second = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function rightJoinWhere($table, $first, $operator, $second): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function rightJoinSub($query, $as, $first, $operator = null, $second = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function crossJoin($table, $first = null, $operator = null, $second = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function crossJoinSub($query, $as): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereRaw($sql, $bindings = [], $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereRaw($sql, $bindings = []): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereIn($column, $values, $boolean = 'and', $not = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereIn($column, $values): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereNotIn($column, $values, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereNotIn($column, $values): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereIntegerInRaw($column, $values, $boolean = 'and', $not = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereIntegerInRaw($column, $values): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereIntegerNotInRaw($column, $values, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereIntegerNotInRaw($column, $values): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereNull($columns, $boolean = 'and', $not = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereNull($column): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereNotNull($columns, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereBetween($column, iterable $values, $boolean = 'and', $not = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereBetweenColumns($column, array $values, $boolean = 'and', $not = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereBetween($column, iterable $values): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereBetweenColumns($column, array $values): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereNotBetween($column, iterable $values, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereNotBetweenColumns($column, array $values, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereNotBetween($column, iterable $values): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereNotBetweenColumns($column, array $values): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereNotNull($column): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereDate($column, $operator, $value = null, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereDate($column, $operator, $value = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereTime($column, $operator, $value = null, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereTime($column, $operator, $value = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereDay($column, $operator, $value = null, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereDay($column, $operator, $value = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereMonth($column, $operator, $value = null, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereMonth($column, $operator, $value = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereYear($column, $operator, $value = null, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereYear($column, $operator, $value = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function forNestedWhere(): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function addNestedWhereQuery($query, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereExists($callback, $boolean = 'and', $not = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereExists($callback, $not = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereNotExists($callback, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereNotExists($callback): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function addWhereExistsQuery(BaseBuilder $query, $boolean = 'and', $not = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereRowValues($columns, $operator, $values, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereRowValues($columns, $operator, $values): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereJsonContains($column, $value, $boolean = 'and', $not = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereJsonContains($column, $value): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereJsonDoesntContain($column, $value, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereJsonDoesntContain($column, $value): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereJsonLength($column, $operator, $value = null, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereJsonLength($column, $operator, $value = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function dynamicWhere($method, $parameters): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function whereFullText($columns, $value, array $options = [], $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orWhereFullText($columns, $value, array $options = []): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function groupBy(...$groups): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function groupByRaw($sql, array $bindings = []): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function having($column, $operator = null, $value = null, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orHaving($column, $operator = null, $value = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function havingNested($callback, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function addNestedHavingQuery($query, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function havingNull($columns, $boolean = 'and', $not = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orHavingNull($column): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function havingNotNull($columns, $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orHavingNotNull($column): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function havingBetween($column, iterable $values, $boolean = 'and', $not = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function havingRaw($sql, array $bindings = [], $boolean = 'and'): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orHavingRaw($sql, array $bindings = []): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function inRandomOrder($seed = ''): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function orderByRaw($sql, $bindings = []): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function union($query, $all = false): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function unionAll($query): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function lock($value = true): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function lockForUpdate(): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function sharedLock(): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function toSql(): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function getCountForPagination($columns = ['*']): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function existsOr($callback): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function doesntExistOr($callback): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function min($column): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function max($column): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function sum($column): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function avg($column): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function average($column): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function aggregate($function, $columns = ['*']): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function numericAggregate($function, $columns = ['*']): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function insertOrIgnore(array $values): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function insertUsing(array $columns, $query): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function update(array $values): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function updateFrom(array $values): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function updateOrInsert(array $attributes, array|callable $values = []): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function upsert(array $values, $uniqueBy, $update = null): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function increment($column, $amount = 1, array $extra = []): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function decrement($column, $amount = 1, array $extra = []): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function truncate(): void
    {
        throw new \LogicException('Not Implemented');
    }

    public function raw($value): void
    {
        throw new \LogicException('Not Implemented');
    }

    protected function getKey($id = null, array $options = []): Key
    {
        if ($id instanceof Key) {
            return $id;
        }

        $key = $this->getClient()->key($this->from, $id, $this->getClientOptions() + $options);

        if ($this->ancestor instanceof Key) {
            $key->ancestorKey($this->ancestor);
        }

        return $key;
    }

    protected function getClientOptions(): array
    {
        return [
            'namespaceId' => $this->namespaceId,
        ];
    }

    protected function createSub($query): void
    {
        throw new \LogicException('Not Implemented');
    }

    /**
     * Normalize values before passing them to Google Cloud Datastore.
     * Unwraps PHP BackedEnum and UnitEnum instances recursively.
     */
    protected function normalizeDatastoreValue(mixed $value): mixed
    {
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }

        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        if (\is_array($value)) {
            foreach ($value as $k => $v) {
                $value[$k] = $this->normalizeDatastoreValue($v);
            }
        }

        return $value;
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

            foreach (array_keys($value) as $attributeKey) {
                if (!\is_string($attributeKey)) {
                    return false;
                }
            }
        }

        return true;
    }
}
