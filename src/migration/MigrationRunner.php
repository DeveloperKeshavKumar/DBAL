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
     * Run all pending migrations by iterating over SQL files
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

                // Execute SQL statements
                $this->executeSQLStatements($sqlContent);
                $this->recordMigration($migration['name'], $migration['description'] ?? null);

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

            $this->executeInTransaction(function () use ($rollbackSQL, $lastMigration) {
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
     * Get pending migrations by reading directory structure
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

            // Skip the state file and any files
            if ($migrationName === '_schema_state.json' || $file->isFile()) {
                continue;
            }

            $migrationDir = $file->getPathname();
            $sqlFile = $migrationDir . DIRECTORY_SEPARATOR . 'migration.sql';
            $metadataFile = $migrationDir . DIRECTORY_SEPARATOR . 'metadata.json';

            if (file_exists($sqlFile) && !in_array($migrationName, $executedMigrations)) {
                $metadata = null;
                $description = null;

                // Try to load metadata for additional info
                if (file_exists($metadataFile)) {
                    $metadataContent = file_get_contents($metadataFile);
                    if ($metadataContent !== false) {
                        $metadata = json_decode($metadataContent, true);
                        $description = $metadata['description'] ?? null;
                    }
                }

                $allMigrations[] = [
                    'name' => $migrationName,
                    'path' => $migrationDir,
                    'sql_file' => $sqlFile,
                    'description' => $description,
                    'metadata' => $metadata,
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
     */
    public function getExecutedMigrations(): array
    {
        $result = $this->database->rawQuery("SELECT migration FROM `{$this->migrationsTable}` ORDER BY id");
        return array_column($result, 'migration');
    }

    /**
     * Get detailed migration status including descriptions
     */
    public function getMigrationStatus(): array
    {
        $executed = $this->database->rawQuery("
            SELECT migration, description, executed_at, batch 
            FROM `{$this->migrationsTable}` 
            ORDER BY id
        ");

        $pending = $this->getPendingMigrations();

        return [
            'executed' => $executed,
            'pending' => $pending,
            'total_executed' => count($executed),
            'total_pending' => count($pending)
        ];
    }

    /**
     * Get migrations path (for CLI access)
     */
    public function getMigrationsPath(): string
    {
        return $this->migrationsPath;
    }

    /**
     * Execute code within a transaction with proper error handling
     */
    private function executeInTransaction(callable $callback): void
    {
        $this->logger->debug('Starting transaction for migration');

        try {
            $this->database->beginTransaction();
            $callback();
            $this->database->commit();
            $this->logger->debug('Transaction committed successfully');
        } catch (Exception $e) {
            $this->logger->error('Transaction failed, rolling back', [
                'error' => $e->getMessage(),
                'error_code' => $e->getCode()
            ]);

            if ($this->database->inTransaction()) {
                $this->database->rollback();
                $this->logger->debug('Transaction rolled back');
            }

            throw $e;
        }
    }

    /**
     * Execute SQL statements with proper handling
     */
    private function executeSQLStatements(string $sql): void
    {
        // Clean the SQL
        $sql = preg_replace('/^--.*$/m', '', $sql);
        $sql = preg_replace('/^\s*$/m', '', $sql);
        $sql = trim($sql);

        if (empty($sql)) {
            return;
        }

        $this->logger->debug("Executing SQL", ['sql_length' => strlen($sql)]);

        // Disable foreign key checks
        $this->database->exec("SET FOREIGN_KEY_CHECKS = 0");

        try {
            // Execute the SQL directly (the SQL already contains proper foreign key handling)
            $this->database->exec($sql);
            $this->logger->info("SQL executed successfully");
        } finally {
            // Re-enable foreign key checks
            $this->database->exec("SET FOREIGN_KEY_CHECKS = 1");
        }
    }

    private function ensureMigrationsTable(): void
    {
        $sql = "CREATE TABLE IF NOT EXISTS `{$this->migrationsTable}` (
            `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            `migration` varchar(255) NOT NULL,
            `description` text NULL,
            `batch` int(11) NOT NULL,
            `executed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_migration` (`migration`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        $this->database->rawQuery($sql);
    }

    private function recordMigration(string $migration, ?string $description = null): void
    {
        $batch = $this->getNextBatchNumber();
        $this->database->rawQuery(
            "INSERT INTO `{$this->migrationsTable}` (migration, description, batch) VALUES (?, ?, ?)",
            [$migration, $description, $batch]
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
