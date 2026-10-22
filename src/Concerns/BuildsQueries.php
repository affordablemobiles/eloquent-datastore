<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Concerns;

use Illuminate\Pagination\Paginator;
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
        $page        = 1;
        $hasAncestor = null !== $this->getQuery()->getAncestor();

        do {
            // Execute the query with the current limit and cursor
            $results = $this->limit($count)->get();

            $countResults = $results->count();

            if (0 === $countResults) {
                break;
            }

            // Pass the results to the user's callback
            if (false === $callback($results, $page)) {
                return false;
            }

            // Prepare the next query with the endCursor from the previous one
            $this->start($this->getQuery()->endCursor);

            unset($results);

            ++$page;
        } while ($countResults === $count || ($hasAncestor && $countResults === $count - 1 && !empty($this->getQuery()->endCursor)));

        return true;
    }

    /**
     * Query lazily, by chunks of the given size.
     *
     * @param int $chunkSize
     */
    public function lazy($chunkSize = 1000): LazyCollection
    {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('The chunk size should be at least 1');
        }

        return LazyCollection::make(function () use ($chunkSize) {
            $hasAncestor = null !== $this->getQuery()->getAncestor();

            while (true) {
                $results = $this->limit($chunkSize)->get();

                $countResults = $results->count();

                if (0 === $countResults) {
                    return;
                }

                foreach ($results as $result) {
                    yield $result;
                }

                if ($countResults < $chunkSize && !($hasAncestor && $countResults === $chunkSize - 1 && !empty($this->getQuery()->endCursor))) {
                    return;
                }

                // Prepare the next iteration with the cursor from the last query
                $this->start($this->getQuery()->endCursor);
            }
        });
    }
}
