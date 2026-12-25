<?php

namespace Articulate\Modules\EntityManager;

use Articulate\Attributes\Reflection\ReflectionProperty;
use Articulate\Attributes\Reflection\ReflectionRelation;
use Articulate\Modules\EntityManager\Proxy\ProxyInterface;
use Articulate\Schema\EntityMetadataRegistry;
use Articulate\Utils\ReflectionCache;

class DeferredImplicitStrategy implements ChangeTrackingStrategy {
    private array $originalData = [];

    public function __construct(
        private readonly EntityMetadataRegistry $metadataRegistry
    ) {
    }

    public function trackEntity(object $entity, array $originalData): void
    {
        $oid = spl_object_id($entity);
        $this->originalData[$oid] = $originalData;
    }

    public function untrackEntity(object $entity): void
    {
        unset($this->originalData[spl_object_id($entity)]);
    }

    public function refreshSnapshot(object $entity): void
    {
        if (ReflectionCache::getClass($entity::class)->isUninitializedLazyObject($entity)) {
            return;
        }

        $this->originalData[spl_object_id($entity)] = $this->extractEntityData($entity);
    }

    public function computeChangeSet(object $entity): array
    {
        $oid = spl_object_id($entity);

        if (!isset($this->originalData[$oid])) {
            return []; // No original data to compare against
        }

        // Uninitialized proxies have no loaded data — skip to avoid accidental lazy-load
        // during flush and false positives from comparing against an empty snapshot.
        if ($entity instanceof ProxyInterface && !$entity->isProxyInitialized()) {
            return [];
        }

        if (ReflectionCache::getClass($entity::class)->isUninitializedLazyObject($entity)) {
            return [];
        }

        $originalData = $this->originalData[$oid];
        $currentData = $this->extractEntityData($entity);

        return $this->calculateDifferences($originalData, $currentData);
    }

    private function extractEntityData(object $entity): array
    {
        $entityClass = $this->getEntityClass($entity);
        $metadata = $this->metadataRegistry->getMetadata($entityClass);

        $data = [];

        // Only extract data for properties defined in entity metadata (#[Property] attributes)
        foreach ($metadata->getProperties() as $property) {
            $propertyName = $property->getFieldName();
            $columnName = $property->getColumnName();

            // Get the current value from the entity
            $currentValue = $this->getPropertyValue($entity, $property);

            // Store by column name for database operations
            $data[$columnName] = $currentValue;
        }

        foreach ($metadata->getRelations() as $propertyName => $relation) {
            if (!$relation instanceof ReflectionRelation || !$relation->isOwningSide()) {
                continue;
            }

            $property = ReflectionCache::getProperty($entity::class, $propertyName);
            $property->setAccessible(true);

            if (!$property->isInitialized($entity)) {
                continue;
            }

            $related = $property->getValue($entity);

            if ($relation->isMorphTo()) {
                $data[$relation->getMorphTypeColumnName()] = $related === null ? null : $this->getEntityClass($related);
                $data[$relation->getMorphIdColumnName()] = $this->getReferenceValue($related);
            } elseif ($relation->isForeignKeyRequired()) {
                $data[$relation->getColumnName()] = $this->getReferenceValue($related);
            }
        }

        return $data;
    }

    private function getEntityClass(object $entity): string
    {
        return $entity instanceof ProxyInterface ? $entity->getProxyEntityClass() : $entity::class;
    }

    private function getReferenceValue(?object $related): mixed
    {
        if ($related === null) {
            return null;
        }

        if ($related instanceof ProxyInterface) {
            return $related->getProxyIdentifier();
        }

        $metadata = $this->metadataRegistry->getMetadata($related::class);
        $primaryKey = $metadata->getPrimaryKeyColumns()[0] ?? null;
        $propertyName = $primaryKey === null ? null : $metadata->getPropertyNameForColumn($primaryKey);
        $id = $propertyName === null ? null : $metadata->getProperties()[$propertyName]->getValue($related);

        return $id ?? new PendingReference($related);
    }

    private function getPropertyValue(object $entity, ReflectionProperty $property): mixed
    {
        $value = $property->getValue($entity);

        // Normalize enum values to their scalar representation so snapshot comparisons
        // are DB-format-to-DB-format (avoids false positives when DB stores 'active' but
        // the hydrated property holds the ProductStatus::Active enum object).
        if ($value instanceof \BackedEnum) {
            return $value->value;
        }
        if ($value instanceof \UnitEnum) {
            return $value->name;
        }

        // Copied so that changing a mutable object in place still differs from the snapshot.
        if (is_object($value) && (new \ReflectionObject($value))->isCloneable()) {
            return clone $value;
        }

        return $value;
    }

    public function clear(): void
    {
        $this->originalData = [];
    }

    private function calculateDifferences(array $original, array $current): array
    {
        $changes = [];

        // Compare current data with original data
        // Both arrays should have column names as keys
        foreach ($current as $column => $value) {
            if (!array_key_exists($column, $original) || !$this->isSameValue($original[$column], $value)) {
                $changes[$column] = $value;
            }
        }

        return $changes;
    }

    private function isSameValue(mixed $original, mixed $current): bool
    {
        // Objects (DateTime, UUID/Point value objects, ...) rarely keep identity across
        // reassignment; compare by value here, keep === for scalars to avoid type-juggling.
        // == ignores the time zone, which changes what gets written.
        if ($original instanceof \DateTimeInterface && $current instanceof \DateTimeInterface) {
            return $original->format('Y-m-d H:i:s.uP') === $current->format('Y-m-d H:i:s.uP');
        }

        if (is_object($original) && is_object($current)) {
            return $original == $current;
        }

        return $original === $current;
    }
}
