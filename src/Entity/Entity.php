<?php
declare(strict_types=1);

namespace AEG\Entity;

/**
 * Entity domain model.
 *
 * Represents a semantic entity with identity, lifecycle,
 * and external references.
 *
 * Domain fields (persisted to wp_aeg_entities):
 *   type, name, description, same_as, status, properties.
 *
 * Computed fields (derived from name):
 *   normalized_name — identity key per ENTITY-STORAGE-DESIGN.md §2;
 *   slug            — URL-safe identifier.
 *
 * Detection context (not persisted to wp_aeg_entities):
 *   confidence, source — belong to the detection result,
 *   stored in wp_aeg_entity_links / wp_aeg_relations.
 *
 * Storage fields (repository layer only):
 *   id — populated by Repository after save();
 *   created_at, updated_at, merged_into_entity_id —
 *   managed by the storage layer, not part of domain model.
 *
 * @package AEG
 * @since   1.0.0-alpha1
 */
final class Entity
{
    /**
     * Storage identifier.
     *
     * Populated by Repository after save().
     * Not part of entity identity.
     *
     * @var int|null
     */
    private ?int $id;

    /**
     * Entity type.
     *
     * Example: Person, Organization, Place, Event.
     *
     * @var string
     */
    private string $type;

    /**
     * Entity name.
     *
     * @var string
     */
    private string $name;

    /**
     * Optional description.
     *
     * @var string|null
     */
    private ?string $description;

    /**
     * External identifiers (Wikidata, Wikipedia, etc.).
     *
     * Array of absolute URLs.
     *
     * @var array<string>
     */
    private array $same_as;

    /**
     * Lifecycle status.
     *
     * Values: detected, proposed, verified, merged, deprecated.
     *
     * @var string
     */
    private string $status;

    /**
     * Confidence score.
     *
     * Detection context — not persisted to wp_aeg_entities.
     *
     * @var float
     */
    private float $confidence;

    /**
     * Detection source.
     *
     * Example: regex, wordpress, wikidata, llm, manual.
     *
     * Detection context — not persisted to wp_aeg_entities.
     *
     * @var string
     */
    private string $source;

    /**
     * Additional entity properties.
     *
     * Persisted to metadata JSON column in wp_aeg_entities.
     *
     * @var array<string,mixed>
     */
    private array $properties;

    /**
     * Constructor.
     *
     * Backward compatible with OrganizationDetector:
     * first two positional arguments are type and name.
     *
     * @param string      $type        Entity type.
     * @param string      $name        Entity name.
     * @param string|null $description Description.
     * @param array       $same_as     External identifiers.
     * @param string      $status      Lifecycle status.
     * @param float       $confidence  Detection confidence.
     * @param string      $source      Detection source.
     * @param array       $properties  Additional properties.
     */
    public function __construct(
        string $type,
        string $name,
        ?string $description = null,
        array $same_as = [],
        string $status = 'detected',
        float $confidence = 1.0,
        string $source = 'manual',
        array $properties = []
    ) {
        $this->id          = null;
        $this->type        = $type;
        $this->name        = $name;
        $this->description = $description;
        $this->same_as     = $same_as;
        $this->status      = $status;
        $this->confidence  = $confidence;
        $this->source      = $source;
        $this->properties  = $properties;
    }

    /**
     * Get storage identifier.
     *
     * @return int|null
     */
    public function getId(): ?int
    {
        return $this->id;
    }

    /**
     * Set storage identifier.
     *
     * Called by Repository after save().
     *
     * @param int $id Storage identifier.
     *
     * @return void
     */
    public function setId(int $id): void
    {
        $this->id = $id;
    }

    /**
     * Get entity type.
     *
     * @return string
     */
    public function getType(): string
    {
        return $this->type;
    }

    /**
     * Get entity name.
     *
     * @return string
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Get entity description.
     *
     * @return string|null
     */
    public function getDescription(): ?string
    {
        return $this->description;
    }

    /**
     * Get external identifiers.
     *
     * @return array<string>
     */
    public function getSameAs(): array
    {
        return $this->same_as;
    }

    /**
     * Set external identifiers.
     *
     * @param array<string> $urls External identifier URLs.
     *
     * @return void
     */
    public function setSameAs(array $urls): void
    {
        $this->same_as = $urls;
    }

    /**
     * Add external identifier.
     *
     * Prevents duplicates.
     *
     * @param string $url External identifier URL.
     *
     * @return void
     */
    public function addSameAs(string $url): void
    {
        if (! in_array($url, $this->same_as, true)) {
            $this->same_as[] = $url;
        }
    }

    /**
     * Get lifecycle status.
     *
     * @return string
     */
    public function getStatus(): string
    {
        return $this->status;
    }

    /**
     * Set lifecycle status.
     *
     * @param string $status Lifecycle status.
     *
     * @return void
     */
    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    /**
     * Get confidence score.
     *
     * @return float
     */
    public function getConfidence(): float
    {
        return $this->confidence;
    }

    /**
     * Get detection source.
     *
     * @return string
     */
    public function getSource(): string
    {
        return $this->source;
    }

    /**
     * Get additional properties.
     *
     * @return array<string,mixed>
     */
    public function getProperties(): array
    {
        return $this->properties;
    }

    /**
     * Set additional properties.
     *
     * @param array<string,mixed> $properties Properties.
     *
     * @return void
     */
    public function setProperties(array $properties): void
    {
        $this->properties = $properties;
    }

    /**
     * Get normalized name for identity matching.
     *
     * Computed deterministically from name
     * per ENTITY-STORAGE-DESIGN.md §2.
     *
     * Algorithm:
     * 1. trim
     * 2. mb_strtolower (UTF-8)
     * 3. collapse whitespace
     * 4. remove invisible characters
     * 5. remove edge punctuation
     * 6. do NOT transliterate
     *
     * @return string
     */
    public function getNormalizedName(): string
    {
        return $this->normalizeName($this->name);
    }

    /**
     * Get URL-safe slug.
     *
     * Computed from name using transliteration.
     * Used for future UI/URL, not for identity matching.
     *
     * @return string
     */
    public function getSlug(): string
    {
        return $this->generateSlug($this->name);
    }

    /**
     * Convert entity to array.
     *
     * Includes computed fields for serialization.
     *
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'id'              => $this->id,
            'type'            => $this->type,
            'name'            => $this->name,
            'description'     => $this->description,
            'same_as'         => $this->same_as,
            'status'          => $this->status,
            'confidence'      => $this->confidence,
            'source'          => $this->source,
            'properties'      => $this->properties,
            'normalized_name' => $this->getNormalizedName(),
            'slug'            => $this->getSlug(),
        ];
    }

    /**
     * Normalize name for identity matching.
     *
     * @param string $name Original name.
     *
     * @return string Normalized name.
     */
    private function normalizeName(string $name): string
    {
        // 1. trim
        $normalized = trim($name);

        // 2. mb_strtolower (UTF-8)
        $normalized = mb_strtolower($normalized, 'UTF-8');

        // 3. collapse whitespace
        $normalized = preg_replace('/\s+/', ' ', $normalized);

        // 4. remove invisible characters (zero-width space, NBSP, BOM)
        $normalized = preg_replace('/[\x{200B}\x{00A0}\x{FEFF}]/u', '', $normalized);

        // 5. remove edge punctuation (only at start and end)
        $normalized = preg_replace('/^[^\p{L}\p{N}]+|[^\p{L}\p{N}]+$/u', '', $normalized);

        return $normalized;
    }

    /**
     * Generate URL-safe slug.
     *
     * @param string $name Original name.
     *
     * @return string URL-safe slug.
     */
    private function generateSlug(string $name): string
    {
        // Try transliteration if intl extension is available
        if (function_exists('transliterator_transliterate')) {
            $slug = transliterator_transliterate('Any-Latin; Latin-ASCII; Lower()', $name);
        } else {
            // Fallback: remove non-Latin characters
            $slug = mb_strtolower($name, 'UTF-8');
            $slug = preg_replace('/[^\p{Latin}\p{N}\s]/u', '', $slug);
        }

        // Replace spaces and special characters with hyphens
        $slug = preg_replace('/[^a-z0-9]+/', '-', $slug);

        // Remove leading/trailing hyphens
        $slug = trim($slug, '-');

        return $slug;
    }
} 