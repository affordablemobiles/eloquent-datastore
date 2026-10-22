<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Query;

use Google\Cloud\Datastore\Key;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Database\Query\Grammars\Grammar as BaseGrammar;
use Illuminate\Database\Query\Processors\Processor as BaseProcessor;

class Builder extends BaseBuilder
{
    use Concerns\QueriesDatastore;
    use Concerns\QueryCacheModule;

    public $readTime;
    public $keysOnly = false;
    public $ancestor;
    public $namespaceId;
    public $startCursor;
    public $endCursor;

    public $operators = [
        '=', '<', '>', '<=', '>=',
        'EQUAL', 'LESS_THAN', 'GREATER_THAN', 'LESS_THAN_OR_EQUAL', 'GREATER_THAN_OR_EQUAL',
    ];

    /**
     * Create a new query builder instance.
     */
    public function __construct(
        ConnectionInterface $connection,
        ?BaseGrammar $grammar = null,
        ?BaseProcessor $processor = null
    ) {
        $this->connection = $connection;
        $this->grammar    = $grammar ?: $connection->getQueryGrammar();
        $this->processor  = $processor ?: $connection->getPostProcessor();
    }

    public function getClient()
    {
        return $this->connection->getClient();
    }

    /**
     * Add an "order by" clause to the query.
     *
     * @param \Closure|\Illuminate\Database\Eloquent\Builder|BaseBuilder|\Illuminate\Database\Query\Expression|string $column
     * @param string                                                                                                  $direction
     *
     * @throws \InvalidArgumentException
     */
    public function orderBy($column, $direction = 'asc'): self
    {
        $direction = strtolower((string) $direction);

        if (!\in_array($direction, ['asc', 'desc'], true)) {
            throw new \InvalidArgumentException('Order direction must be "asc" or "desc".');
        }

        $this->orders[] = [
            'column'    => $column,
            'direction' => $direction,
        ];

        return $this;
    }

    public function readTime($readTime): self
    {
        $this->readTime = $readTime;

        return $this;
    }

    public function keys(): self
    {
        return $this->keysOnly();
    }

    public function keysOnly(): self
    {
        $this->keysOnly = true;

        return $this;
    }

    public function isKeysOnly(): bool
    {
        return $this->keysOnly;
    }

    public function hasAncestor(Key $key): self
    {
        $this->ancestor = $key;

        return $this;
    }

    public function getAncestor(): ?Key
    {
        return $this->ancestor;
    }

    public function namespace(string $namespaceId): self
    {
        return $this->namespaceId($namespaceId);
    }

    public function namespaceId(string $namespaceId): self
    {
        $this->namespaceId = $namespaceId;

        return $this;
    }

    /**
     * Add a basic where clause to the query.
     *
     * @param array|\Closure|\Illuminate\Contracts\Database\Query\Expression|string $column
     * @param mixed                                                                 $operator
     * @param mixed                                                                 $value
     * @param string                                                                $boolean
     *
     * @return $this
     */
    public function where($column, $operator = null, $value = null, $boolean = 'and')
    {
        // Only intercept if the column is explicitly the string 'id'.
        // Everything else (arrays, closures, other columns) goes to parent.
        if (\is_string($column) && 'id' === $column) {
            [$value, $operator] = $this->prepareValueAndOperator(
                $value,
                $operator,
                2 === \func_num_args()
            );

            $key = $this->getKey($value);

            return parent::where('__key__', $operator, $key, $boolean);
        }

        return parent::where(...\func_get_args());
    }

    /**
     * Add a nested where statement to the query.
     *
     * @param string $boolean
     *
     * @return $this
     */
    public function whereNested(\Closure $callback, $boolean = 'and')
    {
        if ('or' === strtolower($boolean)) {
            throw new \LogicException('Datastore does not support nested OR WHERE clauses.');
        }

        $callback($query = $this->forNestedWhere());

        return $this->addNestedWhereQuery($query, $boolean);
    }

    /**
     * Merge an array of where clauses and bindings.
     *
     * @param array $wheres
     * @param array $bindings
     *
     * @return $this
     */
    public function addNestedWhereQuery($query, $boolean = 'and')
    {
        if (isset($query->wheres)) {
            $this->mergeWheres($query->wheres, $query->getBindings());
        }

        return $this;
    }

    public function start($cursor): self
    {
        $this->startCursor = $cursor;

        return $this;
    }

    public function cursorPaginate($perPage = 15, $columns = ['*'], $cursorName = 'cursor', $cursor = null)
    {
        return $this->paginateUsingCursor($perPage, $columns, $cursorName, $cursor);
    }
}
