<?php

namespace Articulate\Modules\EntityManager;

use Articulate\Attributes\Reflection\ReflectionEntity;
use Articulate\Attributes\Reflection\ReflectionManyToMany;
use Articulate\Attributes\Reflection\ReflectionMorphToMany;
use Articulate\Attributes\Reflection\ReflectionProperty as ArticulateReflectionProperty;
use Articulate\Attributes\Reflection\ReflectionRelation;

use Articulate\Collection\MappingItem;
use Articulate\Exceptions\ReadOnlyEntityException;
use Articulate\Exceptions\ScheduleConflictException;
use Articulate\Modules\EntityManager\Proxy\ProxyInterface;
use Articulate\Schema\EntityMetadataRegistry;
use Articulate\Schema\ManagedEntityStoreInterface;
use Articulate\Utils\ReflectionCache;

class UnitOfWork implements ManagedEntityStoreInterface {
    private IdentityMap $identityMap;

    private ChangeTrackingStrategy $changeTrackingStrategy;

    private EntityMetadataRegistry $metadataRegistry;

    /** @var \WeakMap<object, EntityState> */
    private \WeakMap $entityStates;

    /** @var array<int, object> */
    private array $scheduledInserts = [];

    /** @var array<int, object> */
    private array $scheduledUpdates = [];

    /** @var array<int, object> */
    private array $scheduledDeletes = [];

    /** @var array<int, object> Entities removed via soft-delete (UPDATE instead of DELETE) */
    private array $scheduledSoftDeletes = [];

    /** @var array<int, object> */
    private array $entitiesByOid = [];

    /** @var array<int, true> OIDs registered via persist() with an explicit ID (not loaded from DB) */
    private array $explicitPersistOids = [];

    private LifecycleCallbackManager $callbackManager;

    public function __construct(
        ?ChangeTrackingStrategy $changeTrackingStrategy = null,
        ?LifecycleCallbackManager $callbackManager = null,
        ?EntityMetadataRegistry $metadataRegistry = null,
    ) {
        $this->identityMap = new IdentityMap();
        $this->entityStates = new \WeakMap();
        $this->metadataRegistry = $metadataRegistry ?? new EntityMetadataRegistry();
        $this->changeTrackingStrategy = $changeTrackingStrategy ?? new DeferredImplicitStrategy($this->metadataRegistry);
        $this->callbackManager = $callbackManager ?? new LifecycleCallbackManager();
    }

    public function persist(object $entity): void
    {
        if ($this->isReadOnly($entity)) {
            throw $this->readOnlyViolation($entity);
        }

        $oid = spl_object_id($entity);
        $state = $this->getEntityState($entity);

        if ($state === EntityState::DETACHED) {
            throw new \InvalidArgumentException(sprintf(
                "Cannot persist detached entity '%s'. Load it again or create a new instance before persisting.",
                $entity::class
            ));
        }

        if ($state === EntityState::NEW) {
            // Call prePersist callbacks for new entities
            $this->callbackManager->invokeCallbacks($entity, 'prePersist');

            $id = $this->extractEntityId($entity);

            if ($id !== null && $id !== '') {
                $this->assertNoConflictingDelete($entity, $id);
                $this->explicitPersistOids[$oid] = true;
            }

            $this->scheduledInserts[$oid] = $entity;
            $this->entityStates[$entity] = EntityState::MANAGED;
            $this->entitiesByOid[$oid] = $entity;
            $this->changeTrackingStrategy->trackEntity($entity, []);
        } elseif ($state === EntityState::MANAGED) {
            // Call preUpdate callbacks for managed entities being updated
            $this->callbackManager->invokeCallbacks($entity, 'preUpdate');

            // Entity is already managed, ensure it's tracked for changes
            if (!isset($this->scheduledUpdates[$oid])) {
                $this->scheduledUpdates[$oid] = $entity;
            }
        }
    }

    public function remove(object $entity): void
    {
        if ($this->isReadOnly($entity)) {
            throw $this->readOnlyViolation($entity);
        }

        $oid = spl_object_id($entity);
        $state = $this->getEntityState($entity);

        $this->callbackManager->invokeCallbacks($entity, 'preRemove');

        if ($state === EntityState::MANAGED) {
            $softDeleteColumn = $this->getSoftDeleteColumn($entity);

            if ($softDeleteColumn !== null) {
                // Soft delete: set the delete field to now and schedule an UPDATE
                $this->setSoftDeleteField($entity, $softDeleteColumn);
                $this->scheduledSoftDeletes[$oid] = $entity;
            } else {
                $this->scheduledDeletes[$oid] = $entity;
            }

            $this->entityStates[$entity] = EntityState::REMOVED;
            unset($this->scheduledInserts[$oid], $this->scheduledUpdates[$oid]);
            unset($this->entitiesByOid[$oid]);
            $this->identityMap->remove($entity);

            $this->removeSiblingEntities($entity);
        } elseif ($state === EntityState::NEW) {
            unset($this->scheduledInserts[$oid]);
            unset($this->entityStates[$entity]);
            unset($this->entitiesByOid[$oid]);
        }
    }

    /**
     * Runs ahead of any preUpdate callback or write, so a violation leaves no side effects.
     */
    public function assertNoReadOnlyWrites(): void
    {
        foreach ($this->getManagedEntities() as $entity) {
            if (
                !isset($this->scheduledInserts[spl_object_id($entity)])
                && $this->isReadOnly($entity)
                && ($this->hasChanges($entity) || $this->hasDirtyCollection($entity))
            ) {
                throw $this->readOnlyViolation($entity);
            }
        }
    }

    public function computeChangeSets(): void
    {
        $this->assertNoReadOnlyWrites();

        // Compute changes for all managed entities that are not scheduled for insert
        // (entities scheduled for insert don't have meaningful change tracking yet)
        foreach ($this->entityStates as $entity => $state) {
            $oid = spl_object_id($entity);
            if ($state === EntityState::MANAGED && !isset($this->scheduledInserts[$oid])) {
                if ($entity && $this->hasChanges($entity)) {
                    // Another entity's preUpdate may have dirtied it after the check above.
                    if ($this->isReadOnly($entity)) {
                        throw $this->readOnlyViolation($entity);
                    }

                    if (!isset($this->scheduledUpdates[$oid])) {
                        // Detected dirty without an explicit persist() — invoke preUpdate now
                        // so callbacks like `updatedAt = now` are included in the change set.
                        $this->callbackManager->invokeCallbacks($entity, 'preUpdate');
                    }
                    $this->scheduledUpdates[$oid] = $entity;
                }
            }
        }
    }

    public function getEntityChangeSet(object $entity): array
    {
        return $this->changeTrackingStrategy->computeChangeSet($entity);
    }

    /**
     * Gets all pending changes without executing them.
     *
     * @return array{inserts: object[], updates: array{entity: object, changes: array}[], deletes: object[], softDeletes: object[]}
     */
    public function getChangeSets(): array
    {
        $this->computeChangeSets();

        return [
            'inserts' => array_values($this->scheduledInserts),
            'updates' => array_map(
                fn ($entity) => ['entity' => $entity, 'changes' => $this->changeTrackingStrategy->computeChangeSet($entity)],
                array_values($this->scheduledUpdates)
            ),
            'deletes' => array_values($this->scheduledDeletes),
            'softDeletes' => array_values($this->scheduledSoftDeletes),
        ];
    }

    /**
     * Adds the entities a successful flush inserted to the identity map. Only those still scheduled
     * here: a post-persist removal, or an entity scheduled after execution, must stay out.
     *
     * @param object[] $inserted
     */
    public function registerInserted(array $inserted): void
    {
        foreach ($inserted as $entity) {
            if (!isset($this->scheduledInserts[spl_object_id($entity)])) {
                continue;
            }

            $id = $this->extractEntityId($entity);

            // An ID the map cannot key must not throw once the row is committed.
            if (is_scalar($id) || is_array($id) || $id instanceof \Stringable) {
                $this->identityMap->add($entity, $id);
            }
        }
    }

    /**
     * Clears all pending changes after they have been processed.
     */
    public function clearChanges(): void
    {
        foreach ($this->scheduledInserts as $entity) {
            $this->changeTrackingStrategy->refreshSnapshot($entity);
        }
        // Refresh updates too: an UPDATE may have server-side-bumped a #[Version]
        // column beyond what the client set, so the pre-update snapshot no longer
        // matches. Without this, the next computeChangeSet() would see the bumped
        // property as a spurious dirty column and double-apply the increment.
        foreach ($this->scheduledUpdates as $entity) {
            $this->changeTrackingStrategy->refreshSnapshot($entity);
        }
        $this->scheduledInserts = [];
        $this->scheduledUpdates = [];
        $this->scheduledDeletes = [];
        $this->scheduledSoftDeletes = [];
        $this->explicitPersistOids = [];
    }

    /**
     * Executes post-operation callbacks for the given changes.
     * This should be called after the changes have been successfully executed.
     *
     * @param array{inserts: object[], updates: array{entity: object, changes: array}[], deletes: object[], softDeletes: object[]} $changes
     */
    public function executePostCallbacks(array $changes): void
    {
        // Call postPersist for inserted entities
        foreach ($changes['inserts'] as $entity) {
            $this->callbackManager->invokeCallbacks($entity, 'postPersist');
        }

        // Call postUpdate for updated entities
        foreach ($changes['updates'] as $update) {
            $this->callbackManager->invokeCallbacks($update['entity'], 'postUpdate');
        }

        // Call postRemove for hard-deleted entities
        foreach ($changes['deletes'] as $entity) {
            $this->callbackManager->invokeCallbacks($entity, 'postRemove');
        }

        // Call postRemove for soft-deleted entities
        foreach ($changes['softDeletes'] as $entity) {
            $this->callbackManager->invokeCallbacks($entity, 'postRemove');
        }
    }

    public function registerManaged(object $entity, array $data): void
    {
        $id = $this->extractEntityId($entity);
        $oid = spl_object_id($entity);

        $classForMap = $entity instanceof ProxyInterface
            ? $entity->getProxyEntityClass()
            : null;
        $this->identityMap->add($entity, $id, $classForMap);
        $this->entityStates[$entity] = EntityState::MANAGED;
        $this->entitiesByOid[$oid] = $entity;
        $this->changeTrackingStrategy->trackEntity($entity, $data);
    }

    /**
     * Registers an entity just hydrated from a row. The snapshot is taken from the object: raw row
     * values never compare equal to converted ones (DateTime, bool).
     *
     * @param array<string, mixed> $row
     */
    public function registerLoaded(object $entity, array $row): void
    {
        $this->registerManaged($entity, $row);

        if (!$entity instanceof ProxyInterface) {
            $this->changeTrackingStrategy->refreshSnapshot($entity);
        }
    }

    /**
     * For callers that may run after the hydrator already registered the entity. Snapshotting
     * again would absorb changes made by postLoad.
     *
     * @param array<string, mixed> $row
     */
    public function ensureLoaded(object $entity, array $row): void
    {
        if ($this->getEntityState($entity) !== EntityState::MANAGED) {
            $this->registerLoaded($entity, $row);
        }
    }

    public function tryGetById(string $class, mixed $id): ?object
    {
        return $this->identityMap->get($class, $id);
    }

    public function getEntityState(object $entity): EntityState
    {
        return $this->entityStates[$entity] ?? EntityState::NEW;
    }

    public function isInIdentityMap(object $entity): bool
    {
        $id = $this->extractEntityId($entity);
        if ($id === null) {
            return false;
        }

        $class = $entity instanceof ProxyInterface
            ? $entity->getProxyEntityClass()
            : $entity::class;

        return $this->identityMap->has($class, $id);
    }

    /**
     * Get scheduled updates (for testing purposes).
     * @return array<int, object>
     */
    public function getScheduledUpdates(): array
    {
        return $this->scheduledUpdates;
    }

    /**
     * @return object[]
     */
    public function getManagedEntities(): array
    {
        return array_values($this->entitiesByOid);
    }

    public function assertNoInvalidReferences(?callable $stateResolver = null): void
    {
        foreach ($this->getManagedEntities() as $entity) {
            $this->assertNoInvalidReferencesForEntity($entity, $stateResolver);
        }
    }

    public function detach(object $entity): void
    {
        $visited = [];
        $this->detachGraph($entity, $visited);
    }

    private function detachGraph(object $entity, array &$visited): void
    {
        $oid = spl_object_id($entity);
        if (isset($visited[$oid])) {
            return;
        }
        $visited[$oid] = true;

        $relatedEntities = $this->getInitializedRelatedEntities($entity);
        $this->detachSingle($entity);

        foreach ($relatedEntities as $relatedEntity) {
            $this->detachGraph($relatedEntity, $visited);
        }
    }

    private function detachSingle(object $entity): void
    {
        $oid = spl_object_id($entity);

        if ($this->getEntityState($entity) === EntityState::NEW) {
            return;
        }

        $this->identityMap->remove($entity);
        $this->changeTrackingStrategy->untrackEntity($entity);
        $this->entityStates[$entity] = EntityState::DETACHED;
        unset($this->entitiesByOid[$oid], $this->explicitPersistOids[$oid]);
        unset($this->scheduledInserts[$oid], $this->scheduledUpdates[$oid]);
        unset($this->scheduledDeletes[$oid], $this->scheduledSoftDeletes[$oid]);
    }

    /**
     * @return object[]
     */
    private function getInitializedRelatedEntities(object $entity): array
    {
        // Reading its properties would load it.
        if (ReflectionCache::getClass($entity::class)->isUninitializedLazyObject($entity)) {
            return [];
        }

        try {
            $metadata = $this->metadataRegistry->getMetadata($entity::class);
        } catch (\InvalidArgumentException) {
            return [];
        }

        $relatedEntities = [];

        foreach ($metadata->getRelations() as $relation) {
            $propertyName = $relation->getPropertyName();
            $reflectionProperty = ReflectionCache::getProperty($entity::class, $propertyName);
            $reflectionProperty->setAccessible(true);

            if (!$reflectionProperty->isInitialized($entity)) {
                continue;
            }

            $value = $reflectionProperty->getValue($entity);
            foreach ($this->extractRelatedObjects($value) as $relatedEntity) {
                $relatedEntities[spl_object_id($relatedEntity)] = $relatedEntity;
            }
        }

        return array_values($relatedEntities);
    }

    private function assertNoInvalidReferencesForEntity(object $entity, ?callable $stateResolver): void
    {
        // Reading its properties would load it.
        if (ReflectionCache::getClass($entity::class)->isUninitializedLazyObject($entity)) {
            return;
        }

        try {
            $metadata = $this->metadataRegistry->getMetadata($entity::class);
        } catch (\InvalidArgumentException) {
            return;
        }

        foreach ($metadata->getRelations() as $relation) {
            if (!$this->canWriteRelationReference($relation)) {
                continue;
            }

            $propertyName = $relation->getPropertyName();
            $reflectionProperty = ReflectionCache::getProperty($entity::class, $propertyName);
            $reflectionProperty->setAccessible(true);

            if (!$reflectionProperty->isInitialized($entity)) {
                continue;
            }

            foreach ($this->extractRelatedObjects($reflectionProperty->getValue($entity)) as $relatedEntity) {
                $relatedState = $stateResolver
                    ? $stateResolver($relatedEntity)
                    : $this->getEntityState($relatedEntity);
                if ($relatedState === EntityState::MANAGED) {
                    continue;
                }

                throw new \InvalidArgumentException(sprintf(
                    "Cannot flush '%s': relation '%s' references %s entity '%s'.",
                    $entity::class,
                    $propertyName,
                    strtolower($relatedState->name),
                    $relatedEntity::class,
                ));
            }
        }
    }

    private function canWriteRelationReference(object $relation): bool
    {
        if ($relation instanceof ReflectionManyToMany) {
            return $relation->isOwningSide();
        }

        if (!$relation instanceof ReflectionRelation || !$relation->isOwningSide()) {
            return false;
        }

        return $relation->isManyToOne()
            || $relation->isOneToOne()
            || $relation->isMorphTo();
    }

    /**
     * @return object[]
     */
    private function extractRelatedObjects(mixed $value): array
    {
        if ($value === null) {
            return [];
        }

        if ($value instanceof MappingItem) {
            return [$value->entity];
        }

        if ($value instanceof LazyCollection && !$value->isInitialized()) {
            return $this->extractRelatedObjects([
                ...$value->getAddedItems(),
                ...$value->getRemovedItems(),
            ]);
        }

        if (is_object($value) && !$value instanceof \Traversable) {
            return [$value];
        }

        if (!is_iterable($value)) {
            return [];
        }

        $relatedObjects = [];
        foreach ($value as $item) {
            foreach ($this->extractRelatedObjects($item) as $relatedObject) {
                $relatedObjects[spl_object_id($relatedObject)] = $relatedObject;
            }
        }

        return array_values($relatedObjects);
    }

    public function clear(): void
    {
        $trackedEntities = $this->entitiesByOid
            + $this->scheduledInserts
            + $this->scheduledUpdates
            + $this->scheduledDeletes
            + $this->scheduledSoftDeletes;

        foreach ($trackedEntities as $entity) {
            $this->changeTrackingStrategy->untrackEntity($entity);
            $this->entityStates[$entity] = EntityState::DETACHED;
        }

        $this->identityMap->clear();
        $this->entitiesByOid = [];
        $this->explicitPersistOids = [];
        $this->scheduledInserts = [];
        $this->scheduledUpdates = [];
        $this->scheduledDeletes = [];
        $this->scheduledSoftDeletes = [];
    }

    private function assertNoConflictingDelete(object $entity, mixed $id): void
    {
        try {
            $tableName = $this->metadataRegistry->getMetadata($entity::class)->getTableName();
        } catch (\InvalidArgumentException) {
            return;
        }

        $key = $this->identityMap->generateKey($id);

        foreach ($this->scheduledDeletes as $deleted) {
            try {
                $deletedTable = $this->metadataRegistry->getMetadata($deleted::class)->getTableName();
            } catch (\InvalidArgumentException) {
                continue;
            }

            if ($deletedTable !== $tableName) {
                continue;
            }

            if ($this->identityMap->generateKey($this->extractEntityId($deleted)) === $key) {
                throw new ScheduleConflictException(sprintf(
                    "Cannot persist '%s' with id '%s': a delete is already scheduled for the same row (table '%s'). Flush before persisting.",
                    $entity::class,
                    $key,
                    $tableName,
                ));
            }
        }
    }

    private function hasChanges(object $entity): bool
    {
        $changes = $this->changeTrackingStrategy->computeChangeSet($entity);

        return !empty($changes);
    }

    private function isReadOnly(object $entity): bool
    {
        // Lazy proxies extend the entity class but do not inherit its attributes.
        $class = $entity instanceof ProxyInterface
            ? $entity->getProxyEntityClass()
            : $entity::class;

        return (new ReflectionEntity($class))->isReadOnly();
    }

    private function readOnlyViolation(object $entity): ReadOnlyEntityException
    {
        $class = $entity instanceof ProxyInterface
            ? $entity->getProxyEntityClass()
            : $entity::class;

        return new ReadOnlyEntityException(
            sprintf("Entity '%s' is marked as read-only and cannot be written.", $class)
        );
    }

    /**
     * Mirrors what QueryExecutor::syncManyToMany() would write for a managed owner.
     */
    private function hasDirtyCollection(object $entity): bool
    {
        // Reading its properties would load it.
        if (ReflectionCache::getClass($entity::class)->isUninitializedLazyObject($entity)) {
            return false;
        }

        try {
            $metadata = $this->metadataRegistry->getMetadata($entity::class);
        } catch (\InvalidArgumentException) {
            return false;
        }

        foreach ($metadata->getRelations() as $propertyName => $relation) {
            if (
                (!$relation instanceof ReflectionManyToMany && !$relation instanceof ReflectionMorphToMany)
                || !$relation->isOwningSide()
            ) {
                continue;
            }

            $property = ReflectionCache::getProperty($entity::class, $propertyName);
            $property->setAccessible(true);

            if (!$property->isInitialized($entity)) {
                continue;
            }

            $value = $property->getValue($entity);

            if (is_object($value) && $value->isDirty()) {
                return true;
            }
        }

        return false;
    }

    private function extractEntityId(object $entity): mixed
    {
        // For proxies, get the identifier from the proxy interface
        if ($entity instanceof ProxyInterface) {
            return $entity->getProxyIdentifier();
        }

        $primaryKeyProperty = $this->findPrimaryKeyProperty($entity);
        if ($primaryKeyProperty !== null) {
            // Use metadata-driven property access instead of direct reflection
            return $primaryKeyProperty->getValue($entity);
        }

        return null;
    }

    private function extractEntitySnapshot(object $entity): array
    {
        $metadata = $this->metadataRegistry->getMetadata($entity::class);
        $snapshot = [];

        foreach ($metadata->getProperties() as $propertyName => $property) {
            $snapshot[$property->getColumnName()] = $property->getValue($entity);
        }

        return $snapshot;
    }

    /**
     * Mark all managed sibling entities (same table, same id) as REMOVED.
     * Does not add them to scheduledDeletes — the DB row is already covered by the primary entity's DELETE.
     */
    private function removeSiblingEntities(object $removed): void
    {
        try {
            $tableName = $this->metadataRegistry->getMetadata($removed::class)->getTableName();
        } catch (\InvalidArgumentException) {
            return;
        }

        $removedKey = $this->identityMap->generateKey($this->extractEntityId($removed));

        foreach (array_keys($this->entitiesByOid) as $siblingOid) {
            if (!array_key_exists($siblingOid, $this->entitiesByOid)) {
                continue;
            }

            $sibling = $this->entitiesByOid[$siblingOid];

            if ($this->getEntityState($sibling) !== EntityState::MANAGED) {
                continue;
            }

            try {
                $siblingTable = $this->metadataRegistry->getMetadata($sibling::class)->getTableName();
            } catch (\InvalidArgumentException) {
                continue;
            }

            if ($siblingTable !== $tableName) {
                continue;
            }

            if ($this->identityMap->generateKey($this->extractEntityId($sibling)) !== $removedKey) {
                continue;
            }

            if (array_key_exists($siblingOid, $this->explicitPersistOids)) {
                throw new ScheduleConflictException(sprintf(
                    "Cannot remove '%s': a persist is already scheduled for '%s' sharing the same row (table '%s', id '%s'). Flush before removing.",
                    $removed::class,
                    $sibling::class,
                    $tableName,
                    $removedKey,
                ));
            }

            $this->entityStates[$sibling] = EntityState::REMOVED;
            unset($this->scheduledInserts[$siblingOid], $this->scheduledUpdates[$siblingOid]);
            unset($this->entitiesByOid[$siblingOid]);
            $this->identityMap->remove($sibling);
        }
    }

    private function getSoftDeleteColumn(object $entity): ?string
    {
        try {
            $metadata = $this->metadataRegistry->getMetadata($entity::class);

            return $metadata->isSoftDeleteable() ? $metadata->getSoftDeleteColumn() : null;
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    private function setSoftDeleteField(object $entity, string $columnName): void
    {
        try {
            $metadata = $this->metadataRegistry->getMetadata($entity::class);
            $fieldName = $metadata->getSoftDeleteField();

            if ($fieldName === null) {
                return;
            }

            foreach ($metadata->getProperties() as $property) {
                if ($property->getColumnName() === $columnName) {
                    $property->setValue($entity, new \DateTimeImmutable());

                    return;
                }
            }
        } catch (\InvalidArgumentException) {
        }
    }

    private function findPrimaryKeyProperty(object $entity): ?ArticulateReflectionProperty
    {
        $reflectionEntity = new ReflectionEntity($entity::class);

        // First try to find primary key from entity metadata
        foreach (iterator_to_array($reflectionEntity->getEntityProperties()) as $property) {
            // Only check ReflectionProperty objects for primary key, not ReflectionRelation
            if ($property instanceof ArticulateReflectionProperty && $property->isPrimaryKey()) {
                return $property; // Return the metadata object directly
            }
        }

        return null;
    }
}
