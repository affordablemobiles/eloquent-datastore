<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore;

use Illuminate\Support\Collection as BaseCollection;
use Illuminate\Support\Facades\DB;

/**
 * Custom Collection class to provide Datastore-specific helpers.
 */
class Collection extends BaseCollection
{
    /**
     * Delete all entities within the collection from Datastore.
     *
     * @return mixed
     */
    public function delete()
    {
        return DB::connection('datastore')->query()->delete($this->pluck('__key__')->all());
    }
}
