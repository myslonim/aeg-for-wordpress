<?php
declare(strict_types=1);

namespace AEG\Entity;

/**
 * Collection of detected entities.
 *
 * Supports deduplication by normalized_name + entity_type
 * to prevent duplicate entities within a single publication.
 */
final class EntityCollection
{
    /**
     * Stored entities.
     *
     * @var Entity[]
     */
    private array $entities = [];

    /**
     * Add entity to collection.
     *
     * @param Entity $entity Entity object.
     *
     * @return void
     */
    public function add(Entity $entity): void
    {
        $this->entities[] = $entity;
    }

    /**
     * Get all entities.
     *
     * @return Entity[]
     */
    public function all(): array
    {
        return $this->entities;
    }

    /**
     * Get entities by type.
     *
     * Example:
     * Organization
     * Person
     * Place
     *
     * @param string $type Entity type.
     *
     * @return Entity[]
     */
    public function byType(string $type): array
    {
        return array_filter(
            $this->entities,
            static function (Entity $entity) use ($type): bool {
                return $entity->getType() === $type;
            }
        );
    }

    /**
     * Find entity by identity key.
     *
     * @param string $normalizedName Normalized name.
     * @param string $type           Entity type.
     *
     * @return Entity|null
     */
    public function findByIdentity(string $normalizedName, string $type): ?Entity
    {
        foreach ($this->entities as $entity) {
            if (
                $entity->getNormalizedName() === $normalizedName
                && $entity->getType() === $type
            ) {
                return $entity;
            }
        }

        return null;
    }

    /**
     * Remove duplicate entities within the collection.
     *
     * Deduplicates by normalized_name + entity_type.
     * Keeps the first occurrence of each unique entity.
     *
     * @return void
     */
    public function deduplicate(): void
    {
        $unique = [];

        foreach ($this->entities as $entity) {
            $key = $entity->getNormalizedName() . ':' . $entity->getType();

            if (! isset($unique[$key])) {
                $unique[$key] = $entity;
            }
        }

        $this->entities = array_values($unique);
    }

    /**
     * Count entities.
     *
     * @return int
     */
    public function count(): int
    {
        return count($this->entities);
    }

    /**
     * Check whether collection is empty.
     *
     * @return bool
     */
    public function isEmpty(): bool
    {
        return empty($this->entities);
    }

    /**
     * Convert collection to array.
     *
     * @return array<int,array<string,mixed>>
     */
    public function toArray(): array
    {
        return array_map(
            static function (Entity $entity): array {
                return $entity->toArray();
            },
            $this->entities
        );
    }
} 