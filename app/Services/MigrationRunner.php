<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Services;

use PDO;
use RuntimeException;

/**
 * Ledger-backed migration runner for owner-scoped schema files.
 *
 * Every schema owner — the core `database/migrations` directory or a plugin's
 * own `migrations` directory — is a source of timestamped SQL files. Each file
 * is applied exactly once, in filename order (the timestamp prefix makes
 * lexical order chronological), with its sha256 recorded in the shared
 * `schema_migrations` ledger. Ledger rows are keyed by owner and filename, so
 * independent plugins never collide in one database.
 *
 * Driver variants: a file ending in `.mysql.sql` applies only on MySQL and
 * MariaDB connections, one ending in `.sqlite.sql` only on SQLite, and a
 * plain `.sql` file on every driver. One logical change should be either a
 * portable file or a pair of driver variants, never both. MariaDB connections
 * use the mysql variants because they share the PDO mysql driver.
 *
 * Each file runs inside one transaction: engines with transactional DDL
 * (SQLite; DML on InnoDB) roll the whole file back on failure, while
 * MySQL/MariaDB DDL still implicit-commits — which is why the lint standard
 * pushes IF [NOT] EXISTS guards on multi-statement files. A file is inserted
 * as 'running' before its first statement and flipped to 'applied' only after
 * the last one, so a mid-file failure leaves the row 'failed' and a killed
 * process leaves it 'running', which the next run reports as interrupted
 * rather than silently skipping or blindly retrying.
 *
 * The ledger itself is created lazily by ensureLedger(): it is tool
 * bookkeeping, not application schema, so it lives in no canonical schema
 * file and cannot apply itself through itself.
 *
 * Install versus upgrade: migration files are the upgrade path, never the
 * install path. When an owner ships a canonical schema and the database
 * carries no trace of that owner — no ledger rows, no canonical tables —
 * apply() installs the schema directly and baselines every file applied,
 * because the canonical shape already includes their effects. The owner
 * files then exist only for databases that predate them, which is what
 * makes them prunable: once no install in the wild is old enough to need a
 * file, deleting it strands nobody, because fresh installs never needed it.
 * A partial footprint — some canonical tables but no ledger rows — is not
 * a fresh install and deliberately falls back to the file path, where the
 * guards and the ledger states report the honest situation.
 */
final class MigrationRunner
{
    public const RUNNING = 'running';
    public const APPLIED = 'applied';
    public const FAILED = 'failed';

    private const LOCK_NAME = 'pagekitchen-migrate';
    private const FILENAME_RE = '/^(\d{4}-\d{2}-\d{2}-\d{4})_([a-z0-9][a-z0-9_-]*?)(?:\.(mysql|sqlite))?\.sql$/';

    /**
     * Every SQL statement starter a migration may legitimately use. Anything
     * else is almost certainly a typo and a guaranteed runtime failure.
     */
    private const STMT_STARTERS = [
        'ALTER', 'ANALYZE', 'BEGIN', 'CALL', 'CHECK', 'COMMENT', 'COMMIT',
        'CREATE', 'DELETE', 'DROP', 'EXPLAIN', 'GRANT', 'INSERT', 'PRAGMA',
        'REINDEX', 'RELEASE', 'RENAME', 'REPLACE', 'REVOKE', 'ROLLBACK',
        'SAVEPOINT', 'SELECT', 'SET', 'START', 'TRUNCATE', 'UPDATE', 'VACUUM',
        'VALUES', 'WITH',
    ];

    /** @var array<int, array{owner: string, dir: string, schema: ?string}> */
    private array $sources = [];
    private string $driver;

    /**
     * @param array<int, array{owner: string, dir: string, schema?: ?string}> $sources
     *        Migration sources keyed by owner name. `dir` holds the timestamped
     *        files; `schema` optionally points at the owner's canonical schema.
     */
    public function __construct(private readonly PDO $db, array $sources)
    {
        foreach ($sources as $source) {
            $owner = trim((string)($source['owner'] ?? ''));
            $dir = rtrim((string)($source['dir'] ?? ''), '/');
            $schemaPath = $source['schema'] ?? null;
            $schemaPath = is_string($schemaPath) && $schemaPath !== '' ? $schemaPath : null;
            // The migrations directory may be absent entirely: an owner
            // whose files were all pruned ships only its canonical schema,
            // and fresh databases still install through it.
            if ($owner === '' || !preg_match('/^[a-z0-9][a-z0-9-]*$/', $owner) || (!is_dir($dir) && $schemaPath === null)) {
                continue;
            }
            $this->sources[$owner] = [
                'owner' => $owner,
                'dir' => $dir,
                'schema' => $schemaPath,
            ];
        }
        $this->driver = (string)$this->db->getAttribute(PDO::ATTR_DRIVER_NAME);
    }

    /** The canonical driver key: MariaDB shares the mysql driver and files. */
    public function driver(): string
    {
        return $this->driver === 'sqlite' ? 'sqlite' : 'mysql';
    }

    public function sources(): array
    {
        return $this->sources;
    }

    /** Create the ledger if absent. Only write paths call this. */
    public function ensureLedger(): void
    {
        // VARCHAR, CHAR, TEXT and DATETIME are portable across SQLite and
        // MySQL/MariaDB, and the composite key needs no auto-increment column,
        // so this one table can be created identically on every driver.
        $this->db->exec(
            'CREATE TABLE IF NOT EXISTS schema_migrations ('
            . 'owner VARCHAR(100) NOT NULL, '
            . 'filename VARCHAR(190) NOT NULL, '
            . 'checksum CHAR(64) NOT NULL, '
            . 'state VARCHAR(16) NOT NULL, '
            . 'error TEXT NULL, '
            . 'started_at DATETIME NULL, '
            . 'applied_at DATETIME NULL, '
            . 'PRIMARY KEY (owner, filename))'
        );
    }

    /** Whether the ledger exists yet, for read-only status paths. */
    public function hasLedger(): bool
    {
        return in_array('schema_migrations', $this->liveTableNames(), true);
    }

    /**
     * Named lock for the duration of a run on MySQL/MariaDB, so two operators
     * cannot double-apply. SQLite serializes writers inside the database
     * itself, so no separate lock exists there.
     */
    public function acquireLock(): bool
    {
        if ($this->driver !== 'mysql') {
            return true;
        }
        $stmt = $this->db->prepare('SELECT GET_LOCK(?, 0)');
        $stmt->execute([self::LOCK_NAME]);
        return (int)$stmt->fetchColumn() === 1;
    }

    public function releaseLock(): void
    {
        if ($this->driver !== 'mysql') {
            return;
        }
        $stmt = $this->db->prepare('SELECT RELEASE_LOCK(?)');
        $stmt->execute([self::LOCK_NAME]);
    }

    /**
     * Migration files of one source for the connection driver, in apply order.
     * Driver-variant files for other drivers are invisible here: they are not
     * pending, not skipped, simply not applicable to this database.
     *
     * @return array<int, array{file: string, path: string}>
     */
    public function files(string $owner): array
    {
        $source = $this->sources[$owner] ?? null;
        if ($source === null) {
            return [];
        }
        $out = [];
        if (!is_dir($source['dir'])) {
            return [];
        }
        foreach (scandir($source['dir']) ?: [] as $entry) {
            if (!preg_match(self::FILENAME_RE, $entry, $m)) {
                continue;
            }
            $variant = $m[3] ?? null;
            if ($variant !== null && $variant !== $this->driver()) {
                continue;
            }
            $out[$entry] = ['file' => $entry, 'path' => $source['dir'] . '/' . $entry];
        }
        ksort($out);
        return array_values($out);
    }

    /** Ledger rows keyed by owner+filename. */
    public function ledgerRows(): array
    {
        if (!$this->hasLedger()) {
            return [];
        }
        $rows = [];
        foreach ($this->db->query('SELECT * FROM schema_migrations') ?: [] as $row) {
            $rows[$row['owner'] . '/' . $row['filename']] = $row;
        }
        return $rows;
    }

    /** Combined file and ledger state for every source. */
    public function status(): array
    {
        $ledger = $this->ledgerRows();
        $owners = [];
        foreach ($this->sources as $owner => $source) {
            $files = [];
            foreach ($this->files($owner) as $file) {
                $row = $ledger[$owner . '/' . $file['file']] ?? null;
                $state = $row === null ? 'pending' : (string)$row['state'];
                $files[] = [
                    'file' => $file['file'],
                    'path' => $file['path'],
                    'state' => $state,
                    'checksum_ok' => $row !== null && hash_equals((string)$row['checksum'], $this->checksum($file['path'])),
                    'applied_at' => $row['applied_at'] ?? null,
                    'error' => $row['error'] ?? null,
                ];
            }
            $owners[$owner] = [
                'files' => $files,
                'schema' => $source['schema'],
            ];
        }
        return ['ledger' => $this->hasLedger(), 'owners' => $owners];
    }

    public function checksum(string $path): string
    {
        return hash_file('sha256', $path) ?: '';
    }

    /**
     * Install or upgrade every owner, optionally restricted to one. An owner
     * with no footprint installs from its canonical schema and baselines its
     * files; anything else applies pending files in order. A failed or
     * interrupted file stops the run: later files must never apply on top
     * of a gap, because order is the contract. Returns the count of files
     * applied and the list of owners that bootstrapped.
     *
     * @return array{applied: int, bootstrapped: array<int, string>}
     */
    public function apply(callable $emit, ?string $onlyOwner = null): array
    {
        $this->ensureLedger();
        $applied = 0;
        $bootstrapped = [];
        foreach ($this->sources as $owner => $source) {
            if ($onlyOwner !== null && $owner !== $onlyOwner) {
                continue;
            }
            if ($this->bootstrapFromSchema($owner, $source, $emit)) {
                $bootstrapped[] = $owner;
            }
            foreach ($this->files($owner) as $file) {
                $row = $this->ledgerRow($owner, $file['file']);
                if ($row !== null && $row['state'] === self::APPLIED) {
                    continue;
                }
                if ($row !== null && $row['state'] === self::RUNNING) {
                    throw new RuntimeException(
                        "interrupted migration {$owner}/{$file['file']} — inspect the database, then resolve it with --resolve"
                    );
                }
                $this->applyFile($owner, $file, $emit);
                $applied++;
            }
        }
        return ['applied' => $applied, 'bootstrapped' => $bootstrapped];
    }

    /**
     * Install one owner directly from its canonical schema when the database
     * carries no trace of it, then baseline its files applied. Returns false
     * whenever the owner is not a fresh install — the upgrade path through
     * the files is the honest answer for anything with a footprint.
     */
    private function bootstrapFromSchema(string $owner, array $source, callable $emit): bool
    {
        $schema = $source['schema'] ?? null;
        if (!is_string($schema) || !is_file($schema)) {
            return false;
        }
        $stmt = $this->db->prepare('SELECT COUNT(*) FROM schema_migrations WHERE owner = ?');
        $stmt->execute([$owner]);
        if ((int)$stmt->fetchColumn() > 0) {
            return false;
        }
        $canonical = SchemaVerifier::parseSchema((string)file_get_contents($schema));
        if ($canonical === []) {
            return false;
        }
        $live = $this->liveTableNames();
        foreach (array_keys($canonical) as $table) {
            if (in_array((string)$table, $live, true)) {
                return false;
            }
        }
        $statements = self::splitStatements((string)file_get_contents($schema), $terminated);
        if ($statements === []) {
            return false;
        }
        $emit("installing {$owner} from canonical schema (" . count($statements) . ' statements)');
        try {
            $this->db->beginTransaction();
            foreach ($statements as $statement) {
                if (preg_match('/^\s*USE\b/i', $statement)) {
                    continue;
                }
                $this->db->exec($statement);
            }
            if ($this->db->inTransaction()) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw new RuntimeException(
                "canonical schema install for {$owner} failed: " . $e->getMessage()
                . ' — inspect the database and drop any partial tables before retrying',
                0,
                $e
            );
        }
        // The canonical shape already includes every file's effects, so the
        // files are applied by construction; baselines record exactly that.
        $marked = $this->markAllApplied($owner);
        $emit("installed  {$owner} from canonical schema, baselined {$marked['marked']} file(s)");
        return true;
    }

    private function applyFile(string $owner, array $file, callable $emit): void
    {
        $checksum = $this->checksum($file['path']);
        $sql = (string)file_get_contents($file['path']);
        $statements = self::splitStatements($sql, $terminated);
        if ($statements === []) {
            throw new RuntimeException("{$owner}/{$file['file']} contains no statements");
        }
        $now = gmdate('Y-m-d H:i:s');
        $this->upsertLedger($owner, $file['file'], $checksum, self::RUNNING, null, $now, null);
        $emit("applying {$owner}/{$file['file']} (" . count($statements) . ' statements)');
        try {
            $this->db->beginTransaction();
            foreach ($statements as $statement) {
                // USE is a client directive, not server SQL — legacy files
                // carry it and the runner is already on the right schema.
                if (preg_match('/^\s*USE\b/i', $statement)) {
                    continue;
                }
                $this->db->exec($statement);
            }
            // MySQL and MariaDB implicit-commit DDL, which ends the
            // transaction mid-file; committing then would throw because no
            // transaction is active. SQLite DDL stays transactional, so the
            // guard is a no-op there. Statements after an implicit commit
            // run in autocommit either way, which is exactly why the lint
            // standard demands retry-safe IF [NOT] EXISTS guards on mysql.
            if ($this->db->inTransaction()) {
                $this->db->commit();
            }
        } catch (\Throwable $e) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            $this->markFailed($owner, $file['file'], $e->getMessage());
            throw new RuntimeException("{$owner}/{$file['file']} failed: " . $e->getMessage(), 0, $e);
        }
        $this->upsertLedger($owner, $file['file'], $checksum, self::APPLIED, null, $now, gmdate('Y-m-d H:i:s'));
        $emit("applied  {$owner}/{$file['file']}");
    }

    /**
     * Operator escape hatch for a failed or interrupted file. `applied` means
     * the operator confirmed its effects are in place; `pending` wipes the
     * row so the next apply retries the file.
     */
    public function resolve(string $owner, string $file, string $as): void
    {
        $this->ensureLedger();
        if (!in_array($as, ['applied', 'pending'], true)) {
            throw new RuntimeException('resolve target must be applied or pending');
        }
        $path = ($this->sources[$owner]['dir'] ?? '') . '/' . $file;
        $checksum = is_file($path) ? $this->checksum($path) : str_repeat('0', 64);
        if ($as === 'pending') {
            $this->db->prepare('DELETE FROM schema_migrations WHERE owner = ? AND filename = ?')
                ->execute([$owner, $file]);
            return;
        }
        $this->upsertLedger($owner, $file, $checksum, self::APPLIED, null, gmdate('Y-m-d H:i:s'), gmdate('Y-m-d H:i:s'));
    }

    /**
     * Mark every file applied without running it — for databases built before
     * the ledger existed. Callers must verify the structure first; the CLI
     * enforces that, this method trusts its caller.
     */
    public function markAllApplied(?string $onlyOwner = null): array
    {
        $this->ensureLedger();
        $marked = 0;
        foreach ($this->sources as $owner => $source) {
            if ($onlyOwner !== null && $owner !== $onlyOwner) {
                continue;
            }
            foreach ($this->files($owner) as $file) {
                $row = $this->ledgerRow($owner, $file['file']);
                if ($row !== null && $row['state'] === self::APPLIED) {
                    continue;
                }
                $now = gmdate('Y-m-d H:i:s');
                $this->upsertLedger($owner, $file['file'], $this->checksum($file['path']), self::APPLIED, null, $now, $now);
                $marked++;
            }
        }
        return ['marked' => $marked];
    }

    /**
     * Validate one pending file against the migration standard: timestamped
     * filename, a `--` comment header, statements that end with `;`, start
     * with a known keyword and balance their parentheses, no USE as a
     * behavioral statement, and IF [NOT] EXISTS guards on every DDL statement
     * of a multi-statement file so a mid-file failure can retry cleanly.
     *
     * @return array{errors: array<int, string>, warnings: array<int, string>}
     */
    public function lintFile(string $path): array
    {
        $errors = [];
        $warnings = [];
        $base = basename($path);
        if (!preg_match(self::FILENAME_RE, $base)) {
            $errors[] = 'filename must be YYYY-MM-DD-HHmm_name.sql, optionally .mysql.sql or .sqlite.sql';
        }
        $sql = (string)file_get_contents($path);
        if (!preg_match('/^\s*--\s*\S/', $sql)) {
            $errors[] = 'missing `--` comment header describing what and why';
        }
        $statements = self::splitStatements($sql, $terminated);
        if ($statements === []) {
            $errors[] = 'file contains no statements';
        }
        if (!$terminated) {
            $errors[] = 'last statement is not terminated with `;`';
        }
        $unguarded = [];
        foreach ($statements as $i => $statement) {
            $stripped = self::stripStrings($statement);
            if (!preg_match('/^\s*([A-Za-z]+)/', $stripped, $m) || !in_array(strtoupper($m[1]), self::STMT_STARTERS, true)) {
                $errors[] = 'statement ' . ($i + 1) . ' starts with an unrecognized keyword';
                continue;
            }
            if (substr_count($stripped, '(') !== substr_count($stripped, ')')) {
                $errors[] = 'statement ' . ($i + 1) . ' has unbalanced parentheses';
            }
            if (count($statements) > 1 && self::isGuardableDdl($stripped) && !preg_match('/\bIF\s+(?:NOT\s+)?EXISTS\b/i', $stripped)) {
                $unguarded[] = $i + 1;
            }
        }
        if ($unguarded !== []) {
            $errors[] = 'multi-statement file has DDL without IF [NOT] EXISTS in statement(s) ' . implode(', ', $unguarded)
                . ' — a mid-file failure could not retry cleanly';
        }
        return ['errors' => $errors, 'warnings' => $warnings];
    }

    /** CREATE/DROP/ALTER statements are the ones that need retry guards. */
    private static function isGuardableDdl(string $statement): bool
    {
        return preg_match('/^\s*(CREATE\s+(TABLE|INDEX|UNIQUE\s+INDEX|VIEW|TRIGGER)|DROP\s+(TABLE|INDEX|VIEW|TRIGGER)|ALTER\s+TABLE)\b/i', $statement) === 1;
    }

    /** Remove string contents so keyword scanning is not fooled by literals. */
    private static function stripStrings(string $sql): string
    {
        return (string)preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/", "''", $sql);
    }

    /** Names of live tables and views, portable across the supported drivers. */
    private function liveTableNames(): array
    {
        if ($this->driver === 'sqlite') {
            $names = [];
            foreach ($this->db->query("SELECT name FROM sqlite_master WHERE type IN ('table','view')") ?: [] as $row) {
                $names[] = (string)$row['name'];
            }
            return $names;
        }
        $stmt = $this->db->query('SHOW TABLES');
        $names = [];
        foreach ($stmt ?: [] as $row) {
            $names[] = (string)array_values($row)[0];
        }
        return $names;
    }

    private function ledgerRow(string $owner, string $file): ?array
    {
        $stmt = $this->db->prepare('SELECT * FROM schema_migrations WHERE owner = ? AND filename = ?');
        $stmt->execute([$owner, $file]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    private function upsertLedger(string $owner, string $file, string $checksum, string $state, ?string $error, ?string $startedAt, ?string $appliedAt): void
    {
        // A portable upsert: the row is tiny and writes are rare, so a
        // delete-then-insert inside the caller's flow beats driver-specific
        // ON DUPLICATE / ON CONFLICT syntax.
        $this->db->prepare('DELETE FROM schema_migrations WHERE owner = ? AND filename = ?')->execute([$owner, $file]);
        $this->db->prepare(
            'INSERT INTO schema_migrations (owner, filename, checksum, state, error, started_at, applied_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$owner, $file, $checksum, $state, $error, $startedAt, $appliedAt]);
    }

    private function markFailed(string $owner, string $file, string $error): void
    {
        $row = $this->ledgerRow($owner, $file);
        if ($row === null) {
            return;
        }
        $this->upsertLedger($owner, $file, (string)$row['checksum'], self::FAILED, $error, (string)($row['started_at'] ?? ''), null);
    }

    /**
     * Split a migration file into statements on top-level semicolons.
     * Strings (single, double, backtick), `--`/`#` line comments and `/*`
     * block comments are honored; the splitter is the contract for what a
     * migration file may contain — no DELIMITER or client directives.
     *
     * @return array<int, string>
     */
    public static function splitStatements(string $sql, ?bool &$terminated = null): array
    {
        $stmts = [];
        $buf = '';
        $len = strlen($sql);
        $i = 0;
        $inS = $inD = $inTick = $inLine = $inBlock = false;
        $terminated = false;
        $dirty = false;
        while ($i < $len) {
            $c = $sql[$i];
            $n = $i + 1 < $len ? $sql[$i + 1] : '';
            if ($inLine) {
                if ($c === "\n") {
                    $inLine = false;
                }
                $i++;
                continue;
            }
            if ($inBlock) {
                if ($c === '*' && $n === '/') {
                    $inBlock = false;
                    $i += 2;
                    continue;
                }
                $i++;
                continue;
            }
            if ($inS || $inD || $inTick) {
                $buf .= $c;
                $dirty = true;
                if ($c === '\\' && $n !== '') {
                    $buf .= $n;
                    $i += 2;
                    continue;
                }
                $close = $inS ? "'" : ($inD ? '"' : '`');
                if ($c === $close) {
                    if ($inS && $n === "'") {
                        $buf .= $n;
                        $i += 2;
                        continue;
                    }
                    if ($inS) {
                        $inS = false;
                    } elseif ($inD) {
                        $inD = false;
                    } else {
                        $inTick = false;
                    }
                }
                $i++;
                continue;
            }
            if ($c === '-' && $n === '-') {
                $inLine = true;
                $i += 2;
                continue;
            }
            if ($c === '#') {
                $inLine = true;
                $i++;
                continue;
            }
            if ($c === '/' && $n === '*') {
                $inBlock = true;
                $i += 2;
                continue;
            }
            if ($c === "'") {
                $inS = true;
            } elseif ($c === '"') {
                $inD = true;
            } elseif ($c === '`') {
                $inTick = true;
            } elseif ($c === ';') {
                $stmt = trim($buf);
                if ($stmt !== '') {
                    $stmts[] = $stmt;
                }
                $buf = '';
                $terminated = true;
                $dirty = false;
                $i++;
                continue;
            } else {
                if (trim($c) !== '') {
                    $dirty = true;
                }
            }
            if ($dirty) {
                $buf .= $c;
                $terminated = false;
            }
            $i++;
        }
        $tail = trim($buf);
        if ($tail !== '') {
            $stmts[] = $tail;
        }
        return $stmts;
    }
}
