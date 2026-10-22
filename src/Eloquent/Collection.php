<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Eloquent;

use Illuminate\Database\Eloquent\Collection as BaseCollection;

/**
 * Custom Eloquent Collection to provide bulk Datastore operations.
 */
class Collection extends BaseCollection
{
    /**
     * Save all models in the collection in a single batch operation.
     *
     * @return $this
     *
     * @throws \LogicException
     */
    public function save()
    {
        if ($this->isEmpty()) {
            return $this;
        }

        $model = $this->prepareBulkQuery();

        // Check if any saving events are cancelled...
        $entities = $this->map(static fn ($entity) => $entity->prepareBulkUpsert())->toArray();

        if (\in_array(false, $entities, true)) {
            return $this;
        }

        // Remove any empty entries (not dirty) and re-index sequentially...
        $rEntities = array_values(array_filter($entities));

        if (!empty($rEntities)) {
            $resultKeys = $model->newQueryWithoutScopes()->_upsert(
                array_map(static fn ($entity) => $entity['attributes'], $rEntities),
                array_map(static fn ($entity) => $entity['key'], $rEntities),
                $model->getQueryOptions(),
            );
        } else {
            $resultKeys = [];
        }

        // Finish processing the models (events, syncOriginal, etc)...
        $empty = 0;
        foreach ($this->items as $index => $item) {
            if (empty($entities[$index])) {
                ++$empty;
                $item->finishSave([]);
            } else {
                $item->finishBulkUpsert($resultKeys[$index - $empty]);
            }
        }

        return $this;
    }

    /**
     * Delete all models in the collection in a single batch operation.
     *
     * @return bool
     */
    public function delete()
    {
        if ($this->isEmpty()) {
            return true;
        }

        $model = $this->prepareBulkQuery();

        $keys = $this->map(static fn ($model) => $model->getKey())->all();

        $model->newModelQuery()->toBase()->delete($keys);

        foreach ($this->items as $item) {
            $item->exists = false;

            if (\method_exists($item, 'flushQueryCacheForModel')) {
                $item->flushQueryCacheForModel();
            }

            if (\method_exists($item, 'flushQueryCacheForFind')) {
                $item->flushQueryCacheForFind($item->getKey());
            }
        }

        return true;
    }

    /**
     * Validates that all models in the collection are of the same type
     * and returns the first model to build a query from.
     *
     * @return Model
     *
     * @throws \LogicException
     */
    protected function prepareBulkQuery()
    {
        $types = $this->map(static fn ($model) => \get_class($model))->unique();

        if ($types->count() > 1) {
            throw new \LogicException('Unable to create query for collection with mixed types.');
        }

        return $this->first();
    }
}
