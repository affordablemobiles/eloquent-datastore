<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Concerns;

use Illuminate\Support\LazyCollection;

trait BuildsQueries
{
    /**
     * Chunk the results of the query.
     *
     * @param int $count
     */
    public function chunk($count, callable $callback): bool
    {
        $cursor      = null;
        $page        = 1;
        $query       = \method_exists($this, 'getQuery') ? $this->getQuery() : $this;
        $hasAncestor = null !== $query->getAncestor();

        do {
            $previousCursor = $cursor;

            if (null !== $cursor) {
                $this->start($cursor);
            }

            $results      = $this->limit($count)->get();
            $cursor       = $this->lastCursor();
            $countResults = $results->count();

            if (0 === $countResults) {
                if ($hasAncestor && 1 === $count && !empty($cursor) && $cursor !== $previousCursor) {
                    unset($results);

                    continue;
                }

                break;
            }

            // On each chunk result set, we will pass them to the callback and then let the
            // developer take care of everything within the callback, which allows us to
            // keep the memory low for spinning through large result sets for working.
            if (false === $callback($results, $page)) {
                return false;
            }

            unset($results);

            ++$page;
        } while ($countResults === $count || ($hasAncestor && $countResults === $count - 1 && !empty($cursor) && $cursor !== $previousCursor));

        return true;
    }

    /**
     * Query lazily, by chunks of the given size.
     *
     * @param int $chunkSize
     *
     * @return LazyCollection
     *
     * @throws \InvalidArgumentException
     */
    public function lazy($chunkSize = 150)
    {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size should be at least 1');
        }

        return LazyCollection::make(function () use ($chunkSize) {
            $cursor      = null;
            $page        = 1;
            $query       = \method_exists($this, 'getQuery') ? $this->getQuery() : $this;
            $hasAncestor = null !== $query->getAncestor();

            while (true) {
                $previousCursor = $cursor;

                if (null !== $cursor) {
                    $this->start($cursor);
                }
                $results      = $this->limit($chunkSize)->get();
                $cursor       = $this->lastCursor();
                $countResults = $results->count();
                ++$page;

                if (0 === $countResults) {
                    if ($hasAncestor && 1 === $chunkSize && !empty($cursor) && $cursor !== $previousCursor) {
                        continue;
                    }

                    return;
                }

                foreach ($results as $result) {
                    yield $result;
                }

                if ($countResults < $chunkSize && !($hasAncestor && $countResults === $chunkSize - 1 && !empty($cursor) && $cursor !== $previousCursor)) {
                    return;
                }
            }
        });
    }

    public function chunkById($count, callable $callback, $column = null, $alias = null)
    {
        throw new \LogicException('Not Implemented');

        return false;
    }

    public function eachById(callable $callback, $count = 1000, $column = null, $alias = null)
    {
        throw new \LogicException('Not Implemented');

        return false;
    }

    public function lazyById($chunkSize = 1000, $column = null, $alias = null)
    {
        throw new \LogicException('Not Implemented');

        return false;
    }

    public function lazyByIdDesc($chunkSize = 1000, $column = null, $alias = null)
    {
        throw new \LogicException('Not Implemented');

        return false;
    }
}
