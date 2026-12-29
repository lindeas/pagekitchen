<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Services;

use PDO;

/**
 * Structural comparison between a canonical schema file and a live database.
 *
 * The check is deliberately structural rather than exact: every table the
 * canonical schema declares must exist, and every column it declares must be
 * present. Extra columns inside an owned table are warnings because they
 * signal drift but can also be deliberate additive changes; column types are
 * not compared because SQLite type affinity and MySQL type identity cannot be
 * reconciled honestly without a false-positive machine. This is the
 * operations safety net for "is the database the shape the code expects",
 * not a byte-exact proof.
 *
 * Parsing uses the migration statement splitter, so the canonical file
 * follows the same SQL contract as migration files.
 */
final class SchemaVerifier
{
    public function __construct(private readonly PDO $db)
    {
    }

    public function driver(): string
    {
        return ((string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME)) === 'sqlite' ? 'sqlite' : 'mysql';
    }

    /**
     * Compare one canonical schema file against the live database.
     *
     * @return array{tables: array<string, array<string, string>>, errors: array<int, string>, warnings: array<int, string>}
     *         `tables` is the parsed canonical shape for callers that want it;
     *         errors are missing tables or columns, warnings are extra columns.
     */
    public function verify(string $schemaPath): array
    {
        $errors = [];
        $warnings = [];
        $canonical = self::parseSchema((string)file_get_contents($schemaPath));
        if ($canonical === []) {
            $errors[] = basename($schemaPath) . ' declares no CREATE TABLE statements';
            return ['tables' => [], 'errors' => $errors, 'warnings' => $warnings];
        }
        foreach ($canonical as $table => $columns) {
            $live = $this->liveColumns($table);
            if ($live === null) {
                $errors[] = "missing table {$table}";
                continue;
            }
            foreach ($columns as $column) {
                if (!in_array($column, $live, true)) {
                    $errors[] = "missing column {$table}.{$column}";
                }
            }
            foreach ($live as $column) {
                if (!in_array($column, $columns, true)) {
                    $warnings[] = "unexpected column {$table}.{$column} not in the canonical schema";
                }
            }
        }
        return ['tables' => $canonical, 'errors' => $errors, 'warnings' => $warnings];
    }

    /**
     * Table-to-column-list map of every CREATE TABLE in schema SQL.
     * Constraint lines (PRIMARY KEY, UNIQUE, FOREIGN KEY, ...) are not
     * columns; everything else contributes its first keyword as a column name.
     *
     * @return array<string, array<int, string>>
     */
    public static function parseSchema(string $sql): array
    {
        $tables = [];
        foreach (MigrationRunner::splitStatements($sql) as $statement) {
            // The body match is not anchored at the statement end because
            // MySQL table options (ENGINE, CHARSET, ...) follow the closing
            // parenthesis; the greedy body still ends at the final `)`.
            if (!preg_match('/^\s*CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?[`"\[]?([A-Za-z0-9_]+)[`"\]]?\s*\((.*)\)/is', $statement, $m)) {
                continue;
            }
            $table = $m[1];
            $columns = [];
            foreach (self::splitDefinitions($m[2]) as $definition) {
                $definition = trim($definition);
                if ($definition === '') {
                    continue;
                }
                if (preg_match('/^(PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FOREIGN|CHECK|FULLTEXT|SPATIAL)\b/i', $definition)) {
                    continue;
                }
                if (preg_match('/^[`"\[]?([A-Za-z0-9_]+)[`"\]]?/', $definition, $cm)) {
                    $columns[] = $cm[1];
                }
            }
            $tables[$table] = $columns;
        }
        return $tables;
    }

    /** Split a CREATE TABLE body on commas at parentheses depth zero. */
    private static function splitDefinitions(string $body): array
    {
        $parts = [];
        $buf = '';
        $depth = 0;
        $len = strlen($body);
        $inString = false;
        for ($i = 0; $i < $len; $i++) {
            $c = $body[$i];
            // String literals are copied verbatim so commas inside defaults
            // stay inside their own definition; '' is the SQL escape.
            if ($inString) {
                $buf .= $c;
                if ($c === "'") {
                    if ($i + 1 < $len && $body[$i + 1] === "'") {
                        $buf .= $body[++$i];
                    } else {
                        $inString = false;
                    }
                }
                continue;
            }
            if ($c === "'") {
                $inString = true;
            } elseif ($c === '(') {
                $depth++;
            } elseif ($c === ')') {
                $depth--;
            } elseif ($c === ',' && $depth === 0) {
                $parts[] = $buf;
                $buf = '';
                continue;
            }
            $buf .= $c;
        }
        if (trim($buf) !== '') {
            $parts[] = $buf;
        }
        return $parts;
    }

    /** Live column names of one table, or null when the table is absent. */
    private function liveColumns(string $table): ?array
    {
        if ($this->driver() === 'sqlite') {
            $tables = [];
            foreach ($this->db->query("SELECT name FROM sqlite_master WHERE type IN ('table','view')") ?: [] as $row) {
                $tables[] = (string)$row['name'];
            }
            if (!in_array($table, $tables, true)) {
                return null;
            }
            $columns = [];
            foreach ($this->db->query('PRAGMA table_info(' . $table . ')') ?: [] as $row) {
                $columns[] = (string)$row['name'];
            }
            return $columns;
        }
        $stmt = $this->db->prepare('SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
        $stmt->execute([$table]);
        $columns = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        // A table with no columns cannot exist, so an empty list means absent.
        return $columns === [] ? null : $columns;
    }
}
