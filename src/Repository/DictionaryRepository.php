<?php
/**
 * M10.6: Dictionary Repository.
 *
 * CRUD operations for wp_aeg_dictionary table.
 *
 * @package AEG\Repository
 * @since   1.0.0-alpha17
 */
declare(strict_types=1);

/*
 * Justified exceptions (SECURITY-AUDIT.md §8), checked by hand:
 * - direct queries: the plugin's own aeg_* tables and set-based reads of core tables that the
 *   WordPress API cannot express; results are used once per request or batch, not cached;
 * - interpolated SQL: only table names ($wpdb->prefix . 'aeg_*', $wpdb->posts, ...) and
 *   placeholder lists built as implode(',', array_fill(..., '%s')); every value goes through
 *   $wpdb->prepare(), so the placeholder-count sniffs misread the spread arguments.
 */
// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, PluginCheck.Security.DirectDB.UnescapedDBParameter

namespace AEG\Repository;

use AEG\Support\Logger;

final class DictionaryRepository
{
    /**
     * Find all active dictionary entries by entity type.
     *
     * alpha26: $includeDeprecated = true returns every entry, active first
     * (the Dictionary screen lists and edits deprecated entries too); entity
     * detection keeps the default and uses active entries only.
     *
     * @param string $entityType        Person|Organization|Place
     * @param bool   $includeDeprecated Also return deprecated entries.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findAllByType(string $entityType, bool $includeDeprecated = false): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'aeg_dictionary';

        $sql = $includeDeprecated
            ? "SELECT * FROM {$table} WHERE entity_type = %s ORDER BY (status = 'active') DESC, canonical ASC"
            : "SELECT * FROM {$table} WHERE entity_type = %s AND status = 'active' ORDER BY canonical ASC";

        $results = $wpdb->get_results(
            $wpdb->prepare($sql, $entityType),
            ARRAY_A
        );

        if (!is_array($results)) {
            return [];
        }

        return array_map([$this, 'deserialize'], $results);
    }

    /**
     * Save (insert or update) a dictionary entry.
     *
     * @param array<string, mixed> $entry Dictionary entry.
     *
     * @return int Entry ID (0 on failure).
     */
    public function save(array $entry): int
    {
        global $wpdb;
        $table = $wpdb->prefix . 'aeg_dictionary';

        $data = [
            'entity_type' => sanitize_text_field($entry['entity_type'] ?? ''),
            'canonical'   => sanitize_text_field($entry['canonical'] ?? ''),
            'variants'    => wp_json_encode($entry['variants'] ?? []),
            'description' => sanitize_textarea_field($entry['description'] ?? ''),
            'same_as'     => wp_json_encode($entry['same_as'] ?? []),
            'properties'  => wp_json_encode($entry['properties'] ?? []),
            'status'      => sanitize_text_field($entry['status'] ?? 'active'),
        ];

        if (isset($entry['id']) && (int) $entry['id'] > 0) {
            $result = $wpdb->update($table, $data, ['id' => (int) $entry['id']]);
            $id = (int) $entry['id'];
        } else {
            $result = $wpdb->insert($table, $data);
            $id = (int) $wpdb->insert_id;
        }

        if ($result === false) {
            Logger::error(
                'Dictionary save failed',
                ['context' => 'dictionary', 'error' => $wpdb->last_error]
            );
            return 0;
        }

        return $id;
    }

    /**
     * Delete a dictionary entry by ID.
     *
     * @param int $id Entry ID.
     *
     * @return bool True on success, false on failure.
     */
    public function delete(int $id): bool
    {
        global $wpdb;
        $table = $wpdb->prefix . 'aeg_dictionary';

        $result = $wpdb->delete($table, ['id' => $id]);

        if ($result === false) {
            Logger::error(
                'Dictionary delete failed',
                ['context' => 'dictionary', 'error' => $wpdb->last_error]
            );
            return false;
        }

        return true;
    }

    /**
     * Find an entry by ID, any status (alpha26: the main name before an
     * edit is compared with the new one).
     *
     * @param int $id Entry ID.
     *
     * @return array<string, mixed>|null
     */
    public function findById(int $id): ?array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'aeg_dictionary';

        if ($id < 1) {
            return null;
        }

        $row = $wpdb->get_row(
            $wpdb->prepare("SELECT * FROM {$table} WHERE id = %d LIMIT 1", $id),
            ARRAY_A
        );

        return is_array($row) ? $this->deserialize($row) : null;
    }

    /**
     * Find entry by canonical name and entity type.
     *
     * @param string $canonical  Canonical name.
     * @param string $entityType Person|Organization|Place.
     *
     * @return array<string, mixed>|null
     */
    public function findByCanonical(string $canonical, string $entityType): ?array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'aeg_dictionary';

        $row = $wpdb->get_row(
            $wpdb->prepare(
                "SELECT * FROM {$table} WHERE canonical = %s AND entity_type = %s AND status = 'active' LIMIT 1",
                $canonical,
                $entityType
            ),
            ARRAY_A
        );

        if (!is_array($row)) {
            return null;
        }

        return $this->deserialize($row);
    }

    /**
     * Canonical names of all entries of a type, any status (alpha24: the
     * import skips people already in the Dictionary, also deprecated ones).
     *
     * @param string $entityType Person|Organization|Place.
     *
     * @return string[]
     */
    public function canonicalNames(string $entityType): array
    {
        global $wpdb;
        $table = $wpdb->prefix . 'aeg_dictionary';

        $names = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT canonical FROM {$table} WHERE entity_type = %s",
                $entityType
            )
        );

        return is_array($names) ? array_map('strval', $names) : [];
    }

    /**
     * Deserialize JSON fields.
     *
     * @param array<string, mixed> $row Database row.
     *
     * @return array<string, mixed>
     */
    private function deserialize(array $row): array
    {
        $row['variants']    = json_decode((string) ($row['variants'] ?? '[]'), true) ?: [];
        $row['same_as']     = json_decode((string) ($row['same_as'] ?? '[]'), true) ?: [];
        $row['properties']  = json_decode((string) ($row['properties'] ?? '{}'), true) ?: [];

        return $row;
    }
}