<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Eloquent;

use Illuminate\Database\Eloquent\Collection as BaseCollection;

class Collection extends BaseCollection
{
    /**
     * Reload a fresh model instance from the database for all the entities.
     *
     * @param array<array-key, string>|string $with
     * @param mixed                           $without
     */
    public function fresh($with = [], $without = []): static
    {
        if ($this->isEmpty()) {
            return new static();
        }

        if (!empty($with) || !empty($without)) {
            throw new \LogicException('Datastore driver does not support $with or $without on fresh()');
        }

        $model = $this->prepareBulkQuery();

        return $model->newQueryWithoutScopes()
            ->lookup($this->modelKeys())
        ;
    }

    /**
     * Update all entities in the DB.
     */
    public function save()
    {
        if ($this->isEmpty()) {
            return true;
        }

        $model = $this->prepareBulkQuery();

        // Prepare the models for update...
        $entities = $this->map(static fn ($entity) => $entity->prepareBulkUpsert())->toArray();

        // Remove any empty entries (not dirty)...
        $rEntities = array_values(array_filter($entities));

        if (empty($rEntities)) {
            return true;
        }

        $resultKeys = $model->newQueryWithoutScopes()->_upsert(
            array_map(static fn ($entity) => $entity['attributes'], $rEntities),
            array_map(static fn ($entity) => $entity['key'], $rEntities),
            $model->getQueryOptions(),
        );

        $upsertedIndex = 0;
        // Finish up by applying any returned auto-generated numeric keys
        //  to the models in the collection...
        // This looks complicated as the array of records we actually upserted
        //  in the query might not match our source collection (shorter array length),
        //  as we're only inserting ones that are dirty.
        $this->map(static function ($entity, $index) use (&$upsertedIndex, $entities, $resultKeys): void {
            if (false === $entities[$index]) {
                return;
            }

            $key = null;

            if (!empty($entities[$index])) {
                $key = $resultKeys[$upsertedIndex];
                ++$upsertedIndex;
            }

            $entity->finishBulkUpsert($key);
        });

        return true;
    }

    /**
     * Update all entities in the DB:
     *  Alias for $collection->save().
     */
    public function update()
    {
        return $this->save();
    }

    /**
     * Delete the whole collection.
     */
    public function delete()
    {
        if ($this->isEmpty()) {
            return true;
        }

        $model     = $this->prepareBulkQuery();
        $baseQuery = $model->newModelQuery()->toBase();

        // Iterate over the models and get their full Key object,
        // which includes the necessary ancestor path for descendants.
        $keys = $this->map(static fn ($model) => $model->getKey())->all();

        $baseQuery->delete($keys);

        $tagsToFlush = [];
        $this->each(static function ($item) use (&$tagsToFlush): void {
            if (\method_exists($item, 'getCacheTagsToInvalidateOnUpdate')) {
                foreach ($item->getCacheTagsToInvalidateOnUpdate() as $tag) {
                    $tagsToFlush[(string) $tag] = true;
                }
            }
            $item->exists = false;
        });

        foreach (array_keys($tagsToFlush) as $tag) {
            $baseQuery->flushQueryCacheWithTag($tag);
        }

        return true;
    }

    protected function prepareBulkQuery()
    {
        $model = $this->first();

        if (!$model) {
            throw new \LogicException('Unable to create query for empty collection.');
        }

        $class = $model::class;

        $this->each(static function ($item) use ($class): void {
            if (!$item instanceof $class) {
                throw new \LogicException('Unable to create query for collection with mixed types.');
            }
        });

        return $model;
    }
}
