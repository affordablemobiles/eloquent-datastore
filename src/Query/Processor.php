<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Query;

use Google\Cloud\Datastore\EntityInterface;
use Google\Cloud\Datastore\Key;
use Illuminate\Database\Query\Builder as BaseBuilder;
use Illuminate\Database\Query\Processors\Processor as BaseProcessor;

class Processor extends BaseProcessor
{
    /**
     * Process the results of a "select" query.
     *
     * @param iterable  $results
     * @param null|Key  $excludeKey
     *
     * @return array
     */
    public function processResults(BaseBuilder $query, $results, $excludeKey = null)
    {
        $entities = [];

        if (isset($results['found'])) {
            foreach ($results['found'] as $result) {
                $entities[] = $this->processSingleResult($query, $result, $excludeKey);
            }
            if (isset($results['cursor'])) {
                $query->endCursor = $results['cursor'];
            }
        } elseif (is_iterable($results)) {
            $nextPageCursor = null;

            foreach ($results as $result) {
                $nextPageCursor = $result->cursor();
                $entities[]     = $this->processSingleResult($query, $result, $excludeKey);
            }

            $query->endCursor = $nextPageCursor;
        }

        return array_values(array_filter($entities));
    }

    /**
     * Process a single entity result from a query.
     *
     * @param null|Key $excludeKey
     *
     * @return array
     */
    public function processSingleResult(BaseBuilder $query, EntityInterface $result, $excludeKey = null)
    {
        if ($excludeKey instanceof Key) {
            if ($result->key() == $excludeKey) {
                return [];
            }
        }

        $path = $result->key()->path();
        $end  = end($path);

        if ($query->keysOnly) {
            $entity = [];
        } else {
            $entity = $result->get();
        }

        if (isset($end['name'])) {
            $entity['id'] = $end['name'];
        } elseif (isset($end['id'])) {
            $entity['id'] = $end['id'];
        }

        $entity['_key']  = $end;
        $entity['_keys'] = $path;

        $entity['__key__'] = $query->getKey($result->key());

        $parentKey            = null;
        $parentPath           = \array_slice($path, 0, -1);
        $lastAncestorElement  = end($parentPath);

        if ($lastAncestorElement && isset($lastAncestorElement['kind']) && (isset($lastAncestorElement['id']) || isset($lastAncestorElement['name']))) {
            $parentKey = $query->getClient()->key($lastAncestorElement['kind'], $lastAncestorElement['id'] ?? $lastAncestorElement['name']);
            if (\count($parentPath) > 1) {
                $grandParentPath = \array_slice($parentPath, 0, -1);
                foreach (array_reverse($grandParentPath) as $part) {
                    if (isset($part['kind']) && (isset($part['id']) || isset($part['name']))) {
                        $ancestor = $query->getClient()->key($part['kind'], $part['id'] ?? $part['name']);
                        $parentKey->ancestorKey($ancestor);
                    }
                }
            }
        }
        $entity['__parent__'] = $parentKey;

        return $entity;
    }
}
