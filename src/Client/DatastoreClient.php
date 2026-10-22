<?php

declare(strict_types=1);

namespace AffordableMobiles\EloquentDatastore\Client;

use Google\Cloud\Core\ArrayTrait;
use Google\Cloud\Datastore\Connection\ConnectionInterface;
use Google\Cloud\Datastore\DatastoreClient as BaseDatastoreClient;
use Google\Cloud\Datastore\Entity;
use Google\Cloud\Datastore\EntityInterface;
use Google\Cloud\Datastore\EntityMapper;
use Google\Cloud\Datastore\Key;
use Google\Cloud\Datastore\Operation;
use Google\Cloud\Datastore\PropertyMask;
use Google\Cloud\Datastore\Query\QueryInterface;
use Google\Cloud\Datastore\ReadOnlyTransaction;
use Google\Cloud\Datastore\Transaction;

/**
 * Custom DatastoreClient to extend functionality and provide missing features
 * such as PropertyMask support.
 */
class DatastoreClient extends BaseDatastoreClient
{
    use ArrayTrait;

    /**
     * Create a Datastore client.
     *
     * @param array $config [optional] {
     *                      Configuration options.
     *
     * @see BaseDatastoreClient::__construct() for full configuration options.
     *                                         }
     */
    public function __construct(array $config = [])
    {
        parent::__construct($config);

        $namespaceId = $config['namespaceId'] ?? null;
        $databaseId  = $config['databaseId']  ?? '';

        $entityMapper = new EntityMapper(
            $this->projectId,
            true === ($config['returnInt64AsObject'] ?? false),
            $databaseId
        );

        // Create an anonymous class that extends Operation in-place to add PropertyMask support.
        // This avoids the need for a separate CustomOperation.php file.
        $this->operation = new class($this->connection, $this->projectId, $namespaceId, $entityMapper, $databaseId) extends Operation {
            private ConnectionInterface $internalConnection;
            private string $internalProjectId;
            private string $internalDatabaseId;

            public function __construct(
                ConnectionInterface $connection,
                $projectId,
                $namespaceId,
                EntityMapper $entityMapper,
                $databaseId = ''
            ) {
                parent::__construct($connection, $projectId, $namespaceId, $entityMapper, $databaseId);
                $this->internalConnection = $connection;
                $this->internalProjectId  = $projectId;
                $this->internalDatabaseId = $databaseId;
            }

            /**
             * Lookup records by key, with added support for PropertyMask.
             *
             * @see Operation::lookup()
             */
            public function lookup(array $keys, array $options = [])
            {
                if (isset($options['propertyMask']) && $options['propertyMask'] instanceof PropertyMask) {
                    $options['propertyMask'] = $options['propertyMask']->toArray();
                }

                return parent::lookup($keys, $options);
            }

            /**
             * Run a query and return entities, with added support for PropertyMask.
             *
             * @see Operation::runQuery()
             */
            public function runQuery(QueryInterface $query, array $options = [])
            {
                if (isset($options['propertyMask']) && $options['propertyMask'] instanceof PropertyMask) {
                    $options['propertyMask'] = $options['propertyMask']->toArray();
                }

                return parent::runQuery($query, $options);
            }

            /**
             * Commit a list of mutations.
             */
            public function commit(array $mutations, array $options = [])
            {
                return $this->internalConnection->commit($options + [
                    'projectId'     => $this->internalProjectId,
                    'databaseId'    => $this->internalDatabaseId,
                    'mode'          => 'NON_TRANSACTIONAL',
                    'mutations'     => $mutations,
                    'transaction'   => $options['transaction'] ?? null,
                    'singleUse'     => null,
                ]);
            }
        };
    }

    /**
     * Insert an entity.
     *
     * Overrides the base insert method to handle key allocation manually,
     * returning the new Key object instead of a mutation result string.
     *
     * @param array $options [optional] Configuration options
     *
     * @return null|Key the key of the inserted entity
     */
    public function insert(EntityInterface $entity, array $options = [])
    {
        $keys = $this->insertBatch([$entity], $options);

        return $keys[0] ?? null;
    }

    /**
     * Insert multiple entities.
     *
     * Overrides the base insertBatch method to return an array of newly
     * allocated Key objects.
     *
     * @param EntityInterface[] $entities the entities to insert
     * @param array             $options  [optional] Configuration options
     *
     * @return Key[] the keys of the inserted entities
     */
    public function insertBatch(array $entities, array $options = [])
    {
        $mutations = [];
        foreach ($entities as $entity) {
            $mutations[] = $this->operation->mutation('insert', $entity, Entity::class);
        }

        $result = $this->operation->commit($mutations, $options);

        return $this->handleMutationResult($entities, $result);
    }

    /**
     * Update an entity.
     *
     * @param array $options [optional] Configuration options
     *
     * @return null|Key
     */
    public function update(EntityInterface $entity, array $options = [])
    {
        $keys = $this->updateBatch([$entity], $options);

        return $keys[0] ?? null;
    }

    /**
     * Update multiple entities.
     *
     * @param EntityInterface[] $entities the entities to update
     * @param array             $options  [optional] Configuration options
     *
     * @return Key[]
     */
    public function updateBatch(array $entities, array $options = [])
    {
        $options['allowOverwrite'] = $options['allowOverwrite'] ?? false;
        $this->operation->checkOverwrite($entities, $options['allowOverwrite']);

        $mutations = [];
        foreach ($entities as $entity) {
            $mutations[] = $this->operation->mutation('update', $entity, Entity::class);
        }

        $result = $this->operation->commit($mutations, $options);

        return $this->handleMutationResult($entities, $result);
    }

    /**
     * Upsert an entity.
     *
     * @param array $options [optional] Configuration options
     *
     * @return null|Key
     */
    public function upsert(EntityInterface $entity, array $options = [])
    {
        $keys = $this->upsertBatch([$entity], $options);

        return $keys[0] ?? null;
    }

    /**
     * Upsert multiple entities.
     *
     * Overrides the base upsertBatch to differentiate between incomplete keys (inserts)
     * and named keys (upserts), and returns an array of final Key objects.
     *
     * @param EntityInterface[] $entities the entities to upsert
     * @param array             $options  [optional] Configuration options
     *
     * @return Key[]
     */
    public function upsertBatch(array $entities, array $options = [])
    {
        $options['allowOverwrite'] = $options['allowOverwrite'] ?? true;
        $this->operation->checkOverwrite($entities, $options['allowOverwrite']);

        $mutations = [];
        foreach ($entities as $entity) {
            if (Key::STATE_INCOMPLETE === $entity->key()->state()) {
                $mutations[] = $this->operation->mutation('insert', $entity, Entity::class);
            } else {
                $mutations[] = $this->operation->mutation('upsert', $entity, Entity::class);
            }
        }

        $result = $this->operation->commit($mutations, $options);

        return $this->handleMutationResult($entities, $result);
    }

    /**
     * Delete multiple entities by key.
     *
     * @param Key[] $keys    the keys to delete
     * @param array $options [optional] Configuration options
     *
     * @return int the number of deleted keys
     */
    public function deleteBatch(array $keys, array $options = [])
    {
        $mutations = [];
        foreach ($keys as $key) {
            $mutations[] = $this->operation->mutation('delete', $key, Key::class);
        }

        $this->operation->commit($mutations, $options);

        return \count($keys);
    }

    /**
     * Processes the result of a commit operation to update entity keys and return them.
     *
     * @param EntityInterface[] $entities
     *
     * @return Key[]
     */
    private function handleMutationResult(array $entities, array $result): array
    {
        $keys = [];

        foreach ($entities as $index => $entity) {
            if (Key::STATE_INCOMPLETE === $entity->key()->state()) {
                $key = $result['mutationResults'][$index]['key'];

                $end = end($key['path']);
                $id  = $end['id'];

                $entity->key()->setLastElementIdentifier($id);
            }

            $keys[] = $entity->key();
        }

        return $keys;
    }
}
