<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Relations;

use AffordableMobiles\EloquentDatastore\Eloquent\Collection;
use AffordableMobiles\EloquentDatastore\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Relations\Relation;

class HasManyDescendants extends Relation
{
    /**
     * Create a new has many descendants relationship instance.
     */
    public function __construct(Builder $query, Model $parent)
    {
        parent::__construct($query, $parent);
    }

    /**
     * Find a model by its primary key or return new instance of the related model.
     *
     * @param mixed $id
     * @param array $columns
     *
     * @return \Illuminate\Database\Eloquent\Model|\Illuminate\Support\Collection
     */
    public function findOrNew($id, $columns = ['*'])
    {
        if (null === ($instance = $this->find($id, $columns))) {
            $instance = $this->make();
        }

        return $instance;
    }

    /**
     * Get the first related model record matching the attributes or instantiate it.
     *
     * @return \Illuminate\Database\Eloquent\Model
     */
    public function firstOrNew(array $attributes = [], \Closure|array $values = [])
    {
        if (null === ($instance = $this->where($attributes)->first())) {
            $instance = $this->make(array_merge($attributes, value($values)));
        }

        return $instance;
    }

    /**
     * Get the first related record matching the attributes or create it.
     *
     * @return \Illuminate\Database\Eloquent\Model
     */
    public function firstOrCreate(array $attributes = [], \Closure|array $values = [])
    {
        if (null === ($instance = $this->where($attributes)->first())) {
            $instance = $this->create(array_merge($attributes, value($values)));
        }

        return $instance;
    }

    /**
     * Create or update a related record matching the attributes, and fill it with values.
     *
     * @return \Illuminate\Database\Eloquent\Model
     */
    public function updateOrCreate(array $attributes, \Closure|array $values = [])
    {
        return tap($this->firstOrNew($attributes), function ($instance) use ($values): void {
            $instance->fill(value($values));

            $this->save($instance);
        });
    }

    /**
     * Attach a model instance to the parent model.
     *
     * @return false|\Illuminate\Database\Eloquent\Model
     */
    public function save(Model $model)
    {
        $this->setForeignAttributesForCreate($model);

        return $model->save() ? $model : false;
    }

    /**
     * Attach a collection of models to the parent instance.
     *
     * @param iterable $models
     *
     * @return iterable
     */
    public function saveMany($models)
    {
        if ($models instanceof EloquentCollection) {
            $models = $models->all();
        } elseif (is_iterable($models) && !\is_array($models)) {
            $models = iterator_to_array($models);
        } else {
            $models = (array) $models;
        }

        foreach ($models as $index => $model) {
            $models[$index] = $this->GetModelWithKey($model);
        }

        return (new Collection($models))->save();
    }

    /**
     * Create a new instance of the related model. Allow mass-assignment.
     *
     * @return \Illuminate\Database\Eloquent\Model
     */
    public function make(array $attributes = [])
    {
        return tap($this->related->newInstance($attributes), function ($instance): void {
            $this->setForeignAttributesForCreate($instance);
        });
    }

    /**
     * Create a new instance of the related model.
     *
     * @return \Illuminate\Database\Eloquent\Model
     */
    public function create(array $attributes = [])
    {
        return tap($this->related->newInstance($attributes), function ($instance): void {
            $this->save($instance);
        });
    }

    /**
     * Create a Collection of new instances of the related model.
     *
     * @param iterable $records
     *
     * @return Collection
     */
    public function createMany($records)
    {
        $instances = $this->related->newCollection();

        foreach ($records as $record) {
            $instances->push($this->make($record));
        }

        return $instances->save();
    }

    /**
     * Set the base constraints on the relation query.
     */
    public function addConstraints(): void
    {
        if (static::$constraints) {
            $this->query->hasAncestor($this->parent->getKey());
        }
    }

    /**
     * Set the constraints for an eager load of the relation.
     */
    public function addEagerConstraints(array $models): void
    {
        throw new \LogicException('Eager loading is not directly supported for HasManyDescendants via a single query due to Datastore limitations. Eager load will run one query per parent.');
    }

    /**
     * Initialize the relation on a set of models.
     *
     * @param string $relation
     *
     * @return array
     */
    public function initRelation(array $models, $relation)
    {
        foreach ($models as $model) {
            $model->setRelation($relation, $this->related->newCollection());
        }

        return $models;
    }

    /**
     * Match the eagerly loaded results to their parents.
     *
     * @param string $relation
     *
     * @return array
     */
    public function match(array $models, EloquentCollection $results, $relation)
    {
        if ($results->isEmpty()) {
            return $models;
        }

        // Group the descendants by their parent's key (serialized as JSON path)
        $dictionary = $results->groupBy(static function (Model $descendant) {
            $parentKey = $descendant->getAttribute('__parent__');

            return $parentKey ? json_encode($parentKey->path()) : '';
        })->all();

        // Match the grouped descendants back to their parent models
        foreach ($models as $model) {
            $key = json_encode($model->getKey()->path());
            if (isset($dictionary[$key])) {
                $model->setRelation(
                    $relation,
                    $this->related->newCollection($dictionary[$key]->all())
                );
            }
        }

        return $models;
    }

    /**
     * Get the results of the relationship.
     *
     * @param array $columns
     *
     * @return mixed
     */
    public function getResults($columns = ['*'])
    {
        return $this->query->get($columns);
    }

    /**
     * Execute the query as a "select" statement.
     *
     * @param array $columns
     *
     * @return EloquentCollection
     */
    public function get($columns = ['*'])
    {
        return $this->getResults($columns);
    }

    /**
     * Get the results for a batch of parent models (for eager loading).
     */
    public function getEager(): EloquentCollection
    {
        $results = $this->related->newCollection();

        // Since Datastore doesn't support a "WHERE ANCESTOR IN (...)" query,
        // we must run a separate query for each parent model.
        foreach ($this->query->getEagerLoads() as $name => $constraints) {
            if ($name === $this->relationName) {
                // Temporarily disable constraints to manually loop
                static::noConstraints(function () use (&$results): void {
                    foreach ($this->parent as $parentModel) {
                        $descendants = $parentModel->{$this->relationName}()->get();
                        $results     = $results->merge($descendants);
                    }
                });
            }
        }

        return $results;
    }

    /**
     * Set the foreign ID for creating a related model.
     */
    protected function setForeignAttributesForCreate(Model $model): void
    {
        $model->setAttribute('__parent__', $this->parent->getKey());
    }

    /**
     * Prepare a model instance with its ancestor key set.
     */
    protected function GetModelWithKey(Model $model): Model
    {
        $this->setForeignAttributesForCreate($model);

        return $model;
    }
}
