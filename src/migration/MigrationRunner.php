<?php
namespace DatabaseLayer\Migration;

use DatabaseLayer\Core\Database;
use DatabaseLayer\Logging\Logger;
use DirectoryIterator;
use Exception;
use RuntimeException;

class MigrationRunner
{
    private Database $database;
    private Logger $logger;
    private string $migrationsPath;
    private string $migrationsTable = 'migrations';

    public function __construct(Database $database, ?string $migrationsPath = null)
    {
        $this->database = $database;
        $this->logger = Logger::getInstance();
        $this->migrationsPath = $migrationsPath ?? $this->findMigrationsPath();
        $this->ensureMigrationsTable();
    }

    /**
     * Run all pending migrations by iterating over SQL files (Prisma/Drizzle style)
     */
    public function migrate(): array
    {
        $this->logger->info('Starting SQL-based migration process');
        $pendingMigrations = $this->getPendingMigrations();
        $executed = [];

        if (empty($pendingMigrations)) {
            $this->logger->info('No pending migrations found');
            return [];
        }

        foreach ($pendingMigrations as $migration) {
            try {
                $this->logger->info("Executing migration: {$migration['name']}");
                $startTime = microtime(true);

                // Read and execute the SQL file
                $sqlContent = file_get_contents($migration['sql_file']);
                if ($sqlContent === false) {
                    throw new RuntimeException("Could not read migration file: {$migration['sql_file']}");
                }

                // FIXED: Execute in a single transaction per migration with proper error handling
                $this->executeInTransaction(function() use ($sqlContent, $migration) {
                    $this->executeSQLStatements($sqlContent);
                    $this->recordMigration($migration['name']);
                });

                $executionTime = microtime(true) - $startTime;
                $executed[] = $migration['name'];

                $this->logger->info("Migration completed: {$migration['name']}", [
                    'execution_time' => $executionTime
                ]);

            } catch (Exception $e) {
                $this->logger->error("Migration failed: {$migration['name']}", [
                    'error' => $e->getMessage()
                ]);
                throw new RuntimeException("Migration failed: {$migration['name']} - {$e->getMessage()}");
            }
        }

        return $executed;
    }

    /**
     * Execute code within a transaction with proper error handling
     */
    private function executeInTransaction(callable $callback): void
    {
        $this->database->beginTransaction();
        try {
            $callback();
            $this->database->commit();
        } catch (Exception $e) {
            $this->database->rollback();
            throw $e;
        }
    }

    /**
     * Rollback the last migration
     */
    public function rollback(): ?string
    {
        $lastMigration = $this->getLastExecutedMigration();
        
        if (!$lastMigration) {
            $this->logger->info('No migrations to rollback');
            return null;
        }

        $migrationDir = $this->migrationsPath . DIRECTORY_SEPARATOR . $lastMigration;
        $rollbackFile = $migrationDir . DIRECTORY_SEPARATOR . 'rollback.sql';

        if (!file_exists($rollbackFile)) {
            throw new RuntimeException("Rollback file not found: {$rollbackFile}");
        }

        try {
            $this->logger->info("Rolling back migration: {$lastMigration}");

            $rollbackSQL = file_get_contents($rollbackFile);
            if ($rollbackSQL === false) {
                throw new RuntimeException("Could not read rollback file: {$rollbackFile}");
            }

            $this->executeInTransaction(function() use ($rollbackSQL, $lastMigration) {
                $this->executeSQLStatements($rollbackSQL);
                $this->removeMigrationRecord($lastMigration);
            });

            $this->logger->info("Rollback completed: {$lastMigration}");
            return $lastMigration;

        } catch (Exception $e) {
            $this->logger->error("Rollback failed: {$lastMigration}", [
                'error' => $e->getMessage()
            ]);
            throw new RuntimeException("Rollback failed: {$lastMigration} - {$e->getMessage()}");
        }
    }

    /**
     * Get pending migrations by reading directory structure (like Prisma/Drizzle)
     * PUBLIC METHOD - Called from CLI
     */
    public function getPendingMigrations(): array
    {
        if (!is_dir($this->migrationsPath)) {
            return [];
        }

        $allMigrations = [];
        $executedMigrations = $this->getExecutedMigrations();

        // Iterate over migration directories
        $iterator = new DirectoryIterator($this->migrationsPath);
        foreach ($iterator as $file) {
            if ($file->isDot() || !$file->isDir()) {
                continue;
            }

            $migrationName = $file->getFilename();
            
            // Skip the state file
            if ($migrationName === '_schema_state.json') {
                continue;
            }

            $migrationDir = $file->getPathname();
            $sqlFile = $migrationDir . DIRECTORY_SEPARATOR . 'migration.sql';

            if (file_exists($sqlFile) && !in_array($migrationName, $executedMigrations)) {
                $allMigrations[] = [
                    'name' => $migrationName,
                    'path' => $migrationDir,
                    'sql_file' => $sqlFile,
                    'timestamp' => $this->extractTimestamp($migrationName)
                ];
            }
        }

        // Sort by timestamp
        usort($allMigrations, fn($a, $b) => $a['timestamp'] <=> $b['timestamp']);

        return $allMigrations;
    }

    /**
     * Get executed migrations 
     * PUBLIC METHOD - Called from CLI
     */
    public function getExecutedMigrations(): array
    {
        $result = $this->database->rawQuery("SELECT migration FROM `{$this->migrationsTable}` ORDER BY id");
        return array_column($result, 'migration');
    }

    /**
     * Execute SQL statements (handle multiple statements)
     * FIXED: Better handling of foreign key constraints and table dependencies
     */
    private function executeSQLStatements(string $sql): void
    {
        // Remove comments and empty lines
        $sql = preg_replace('/^--.*$/m', '', $sql);
        $sql = preg_replace('/^\s*$/m', '', $sql);
        $sql = trim($sql);

        if (empty($sql)) {
            return;
        }

        // FIXED: Disable foreign key checks temporarily for migration
        $this->database->rawQuery("SET FOREIGN_KEY_CHECKS = 0");

        try {
            // Split by semicolons but be careful about semicolons in strings
            $statements = $this->splitSQLStatements($sql);

            foreach ($statements as $statement) {
                $statement = trim($statement);
                if (!empty($statement)) {
                    $this->logger->debug("Executing SQL: " . substr($statement, 0, 100) . "...");
                    $this->database->rawQuery($statement);
                }
            }
        } finally {
            // Re-enable foreign key checks
            $this->database->rawQuery("SET FOREIGN_KEY_CHECKS = 1");
        }
    }

    /**
     * Better SQL statement splitter that handles semicolons in strings
     */
    private function splitSQLStatements(string $sql): array
    {
        $statements = [];
        $current = '';
        $inString = false;
        $stringChar = null;
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];

            if (!$inString) {
                if ($char === "'" || $char === '"') {
                    $inString = true;
                    $stringChar = $char;
                } elseif ($char === ';') {
                    if (trim($current)) {
                        $statements[] = $current;
                    }
                    $current = '';
                    continue;
                }
            } else {
                if ($char === $stringChar) {
                    // Check if it's escaped
                    if ($i === 0 || $sql[$i-1] !== '\\') {
                        $inString = false;
                        $stringChar = null;
                    }
                }
            }

            $current .= $char;
        }

        // Add the last statement if it exists
        if (trim($current)) {
            $statements[] = $current;
        }

        return $statements;
    }

    private function ensureMigrationsTable(): void
    {
        $sql = "CREATE TABLE IF NOT EXISTS `{$this->migrationsTable}` (
            `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `migration` varchar(255) NOT NULL,
            `batch` int(11) NOT NULL,
            `executed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_migration` (`migration`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        $this->database->rawQuery($sql);
    }

    private function recordMigration(string $migration): void
    {
        $batch = $this->getNextBatchNumber();
        $this->database->rawQuery(
            "INSERT INTO `{$this->migrationsTable}` (migration, batch) VALUES (?, ?)",
            [$migration, $batch]
        );
    }

    private function removeMigrationRecord(string $migration): void
    {
        $this->database->rawQuery(
            "DELETE FROM `{$this->migrationsTable}` WHERE migration = ?",
            [$migration]
        );
    }

    private function getLastExecutedMigration(): ?string
    {
        $result = $this->database->rawQuery(
            "SELECT migration FROM `{$this->migrationsTable}` ORDER BY id DESC LIMIT 1"
        );

        return $result[0]['migration'] ?? null;
    }

    private function getNextBatchNumber(): int
    {
        $result = $this->database->rawQuery("SELECT COALESCE(MAX(batch), 0) as max_batch FROM `{$this->migrationsTable}`");
        $maxBatch = (int)($result[0]['max_batch'] ?? 0);
        return max($maxBatch + 1, 1);
    }

    private function extractTimestamp(string $migrationName): string
    {
        if (preg_match('/^(\d{14})_/', $migrationName, $matches)) {
            return $matches[1];
        }

        return '00000000000000';
    }

    private function findMigrationsPath(): string
    {
        $paths = [
            getcwd() . '/migrations',
            __DIR__ . '/../../migrations',
            dirname(__DIR__, 2) . '/migrations'
        ];

        foreach ($paths as $path) {
            if (is_dir($path)) {
                return $path;
            }
        }

        return getcwd() . '/migrations';
    }
}
