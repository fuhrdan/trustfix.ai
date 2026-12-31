<?php

namespace App\Services;

use Illuminate\Database\Connection;
use InvalidArgumentException;
use RuntimeException;

/**
 * Metadata-only capture. Do not add queries against application tables here.
 * Names/types are structural; arbitrary defaults, comments, expressions,
 * data values, credentials, database names and server details are not exported.
 */
final class TrustFixSchemaSnapshot
{
    public function capture(Connection $db, string $expectedDatabase): array
    {
        if (!in_array($db->getDriverName(), ['mysql', 'mariadb'], true)) {
            throw new InvalidArgumentException('A dedicated MySQL or MariaDB schema is required.');
        }
        if ($expectedDatabase === '' || !hash_equals($expectedDatabase, (string) $db->getDatabaseName())) {
            throw new InvalidArgumentException('Configured database differs from expected database.');
        }
        // Force the write PDO (not a potentially stale read replica); these are SELECTs only.
        $rows = $db->select('SELECT DATABASE() AS active_schema', [], false);
        if (count($rows) !== 1 || !hash_equals($expectedDatabase, (string) $rows[0]->active_schema)) {
            throw new RuntimeException('Connected database differs from expected database.');
        }

        $tables = [];
        foreach ($db->select(
            "SELECT TABLE_NAME AS table_name, TABLE_TYPE AS table_type, ENGINE AS engine, TABLE_COLLATION AS collation
             FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = DATABASE()
             AND TABLE_TYPE IN ('BASE TABLE', 'VIEW', 'SYSTEM VERSIONED') ORDER BY TABLE_NAME", [], false
        ) as $r) {
            $tables[$r->table_name] = [
                'name' => (string) $r->table_name, 'kind' => (string) $r->table_type,
                'engine' => $r->engine, 'collation' => $r->collation,
                'columns' => [], 'indexes' => [], 'foreign_keys' => [],
            ];
        }
        if ($tables === []) {
            throw new RuntimeException('No schema metadata found.');
        }
        foreach ($db->select(
            "SELECT TABLE_NAME AS table_name, COLUMN_NAME AS column_name, ORDINAL_POSITION AS ordinal,
                    DATA_TYPE AS data_type, COLUMN_TYPE AS column_type, IS_NULLABLE AS nullable,
                    COLUMN_DEFAULT AS default_value, COLUMN_KEY AS column_key, EXTRA AS extra,
                    CHARACTER_SET_NAME AS character_set, COLLATION_NAME AS collation
             FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
             ORDER BY TABLE_NAME, ORDINAL_POSITION", [], false
        ) as $r) {
            if (!isset($tables[$r->table_name])) {
                continue;
            }
            $type = strtolower((string) $r->data_type);
            $columnType = strtolower((string) $r->column_type);
            // Never export ENUM/SET literals or an arbitrary type expression.
            if (in_array($type, ['enum', 'set'], true)) {
                $columnType = $type.'(values redacted)';
            } elseif (!preg_match('/^[a-z]+(?:\([0-9]+(?:,[0-9]+)?\))?(?: unsigned)?(?: zerofill)?$/D', $columnType)) {
                $columnType = $type.'(details redacted)';
            }
            // Integer display widths differ between server versions; they do not change range.
            $columnType = preg_replace('/^(tinyint|smallint|mediumint|int|bigint)\([0-9]+\)/', '$1', $columnType);
            $extra = strtolower((string) $r->extra);
            $default = $r->default_value;
            $defaultKind = $default === null ? 'null_or_unspecified' : 'redacted';
            if ($default !== null && preg_match('/^current_timestamp(?:\([0-6]?\))?$/iD', (string) $default)) {
                $defaultKind = 'current_timestamp';
            }
            $tables[$r->table_name]['columns'][] = [
                'name' => (string) $r->column_name, 'ordinal' => (int) $r->ordinal,
                'type' => $columnType, 'nullable' => $r->nullable === 'YES',
                'default_kind' => $defaultKind, 'key' => (string) $r->column_key,
                'auto_increment' => str_contains($extra, 'auto_increment'),
                'generated' => str_contains($extra, 'virtual generated') || str_contains($extra, 'stored generated'),
                'on_update' => str_contains($extra, 'on update'),
                'character_set' => $r->character_set, 'collation' => $r->collation,
            ];
        }
        foreach ($db->select(
            "SELECT TABLE_NAME AS table_name, INDEX_NAME AS index_name, NON_UNIQUE AS non_unique,
                    SEQ_IN_INDEX AS sequence_no, COLUMN_NAME AS column_name, SUB_PART AS prefix_length,
                    INDEX_TYPE AS index_type, COLLATION AS sort_order
             FROM INFORMATION_SCHEMA.STATISTICS WHERE TABLE_SCHEMA = DATABASE()
             ORDER BY TABLE_NAME, INDEX_NAME, SEQ_IN_INDEX", [], false
        ) as $r) {
            if (!isset($tables[$r->table_name])) {
                continue;
            }
            $indexes =& $tables[$r->table_name]['indexes'];
            $name = (string) $r->index_name;
            if (!isset($indexes[$name])) {
                $indexes[$name] = ['name' => $name, 'unique' => (int) $r->non_unique === 0,
                    'type' => (string) $r->index_type, 'columns' => []];
            }
            $indexes[$name]['columns'][] = [
                'position' => (int) $r->sequence_no, 'name' => $r->column_name,
                'prefix_length' => $r->prefix_length === null ? null : (int) $r->prefix_length,
                'sort_order' => $r->sort_order,
            ];
            unset($indexes);
        }
        foreach ($db->select(
            "SELECT k.TABLE_NAME AS table_name, k.CONSTRAINT_NAME AS constraint_name,
                    k.ORDINAL_POSITION AS ordinal, k.COLUMN_NAME AS column_name,
                    (k.REFERENCED_TABLE_SCHEMA = DATABASE()) AS same_schema,
                    CASE WHEN k.REFERENCED_TABLE_SCHEMA = DATABASE() THEN k.REFERENCED_TABLE_NAME END AS target_table,
                    CASE WHEN k.REFERENCED_TABLE_SCHEMA = DATABASE() THEN k.REFERENCED_COLUMN_NAME END AS target_column,
                    r.UPDATE_RULE AS update_rule, r.DELETE_RULE AS delete_rule
             FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE k
             JOIN INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS r
               ON r.CONSTRAINT_SCHEMA = k.CONSTRAINT_SCHEMA AND r.CONSTRAINT_NAME = k.CONSTRAINT_NAME
               AND r.TABLE_NAME = k.TABLE_NAME
             WHERE k.TABLE_SCHEMA = DATABASE() AND k.REFERENCED_TABLE_NAME IS NOT NULL
             ORDER BY k.TABLE_NAME, k.CONSTRAINT_NAME, k.ORDINAL_POSITION", [], false
        ) as $r) {
            if (!isset($tables[$r->table_name])) {
                continue;
            }
            $fks =& $tables[$r->table_name]['foreign_keys'];
            $name = (string) $r->constraint_name;
            if (!isset($fks[$name])) {
                $fks[$name] = [
                    'name' => $name, 'target_table' => $r->target_table, 'external' => (int) $r->same_schema !== 1,
                    'update_rule' => (string) $r->update_rule, 'delete_rule' => (string) $r->delete_rule,
                    'columns' => [],
                ];
            }
            $fks[$name]['columns'][] = [
                'position' => (int) $r->ordinal, 'column' => (string) $r->column_name,
                'target_column' => $r->target_column,
            ];
            unset($fks);
        }
        // Sort in PHP, independent of database collation; keep column/key ordering.
        ksort($tables, SORT_STRING);
        foreach ($tables as &$table) {
            if ($table['columns'] === []) {
                throw new RuntimeException('Schema changed or metadata is incomplete; retry outside migrations.');
            }
            ksort($table['indexes'], SORT_STRING);
            ksort($table['foreign_keys'], SORT_STRING);
            $table['indexes'] = array_values($table['indexes']);
            $table['foreign_keys'] = array_values($table['foreign_keys']);
        }
        unset($table);
        return ['format' => 'trustfix-schema-v1', 'tables' => array_values($tables)];
    }
}
