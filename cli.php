#!/usr/bin/env php
<?php

require_once 'autoload.php';

use DatabaseLayer\Migration\SchemaGenerator;
use DatabaseLayer\Migration\MigrationRunner;
use DatabaseLayer\Config\DatabaseConfig;
use DatabaseLayer\Core\Database;

class SimpleMigrationCLI
{
    private ?string $environment = null;

    public function run(array $argv): void
    {
        $command = $argv[1] ?? 'help';
        $args = array_slice($argv, 2);

        // Parse environment flag if present
        $this->parseEnvironment($args);

        try {
            switch ($command) {
                case 'generate':
                    $this->generate($args);
                    break;

                case 'migrate':
                    $this->migrate();
                    break;

                case 'push':
                    $this->push($args);
                    break;

                case 'status':
                    $this->status();
                    break;

                case 'rollback':
                    $this->rollback();
                    break;

                case 'reset':
                    $this->reset();
                    break;

                case 'fresh':
                    $this->fresh();
                    break;

                case 'list':
                    $this->listMigrations();
                    break;

                case 'truncate':
                    $this->truncate($args[0] ?? null);
                    break;

                case 'drop':
                    $this->drop($args[0] ?? null);
                    break;

                case 'help':
                default:
                    $this->showHelp();
                    break;
            }
        } catch (Exception $e) {
            echo "❌ Error: " . $e->getMessage() . "\n";
            exit(1);
        }
    }

    private function parseEnvironment(array &$args): void
    {
        foreach ($args as $key => $arg) {
            if (strpos($arg, '--env=') === 0) {
                $this->environment = substr($arg, 6);
                unset($args[$key]);
                $args = array_values($args); // Reindex
                break;
            }
        }
    }

    private function getDatabase(): Database
    {
        $config = new DatabaseConfig();
        $dbConfig = $config->getDatabaseConfig($this->environment);
        return new Database($dbConfig);
    }

    private function requirePasswordConfirmation(string $operation, string $table = null): void
    {
        echo "🚨 SECURITY ALERT: You are about to perform a DESTRUCTIVE operation!\n";

        if ($table) {
            echo "📛 Operation: {$operation} table '{$table}'\n";
        } else {
            echo "📛 Operation: {$operation}\n";
        }

        echo "💀 This operation CANNOT be undone and will PERMANENTLY delete data!\n\n";

        // Get database config to show which database we're operating on
        $config = new DatabaseConfig();
        $dbConfig = $config->getDatabaseConfig($this->environment);
        echo "🗄️ Database: {$dbConfig['database']}@{$dbConfig['host']}\n\n";

        echo "🔐 Please enter your database password to confirm: ";
        $password = trim(fgets(STDIN));

        if ($password !== $dbConfig['password']) {
            throw new RuntimeException("❌ Password confirmation failed. Operation cancelled.");
        }

        echo "✅ Password confirmed. Proceeding with {$operation}...\n\n";
    }

    private function generate(array $args): void
    {
        // Parse arguments
        $schemaFile = null;
        $migrationName = null;

        foreach ($args as $arg) {
            if (strpos($arg, '--name=') === 0) {
                $migrationName = substr($arg, 7);
            } elseif (!$schemaFile && !str_starts_with($arg, '--')) {
                $schemaFile = $arg;
            }
        }

        // Default schema file
        $schemaFile = $schemaFile ?? 'schema.php';

        echo "🚀 Generating incremental migration from {$schemaFile}";
        if ($migrationName) {
            echo " with name '{$migrationName}'";
        }
        echo "...\n";

        $generator = new SchemaGenerator();
        
        // Set custom migration name if provided
        if ($migrationName) {
            $migrationPath = $generator->generate($schemaFile, $migrationName);
        } else {
            $migrationPath = $generator->generate($schemaFile);
        }

        if (empty($migrationPath)) {
            echo "✅ No changes detected - no migration generated\n";
            return;
        }

        echo "✅ Migration generated successfully!\n";
        echo "📁 Location: {$migrationPath}\n";
        
        // Show what was generated
        $metadataFile = $migrationPath . '/metadata.json';
        if (file_exists($metadataFile)) {
            $metadata = json_decode(file_get_contents($metadataFile), true);
            if ($metadata && isset($metadata['description'])) {
                echo "📝 Changes: {$metadata['description']}\n";
            }
            if ($metadata && isset($metadata['changes_count'])) {
                echo "🔄 Operations: {$metadata['changes_count']}\n";
            }
        }
    }

    private function migrate(): void
    {
        echo "🚀 Running migrations...\n";

        $database = $this->getDatabase();
        $runner = new MigrationRunner($database);

        $pending = $runner->getPendingMigrations();

        if (empty($pending)) {
            echo "✅ Database is up to date - no migrations to run\n";
            return;
        }

        echo "📋 Found " . count($pending) . " pending migration(s):\n";
        foreach ($pending as $migration) {
            $desc = $migration['description'] ? " ({$migration['description']})" : "";
            echo " - {$migration['name']}{$desc}\n";
        }

        echo "\n⏳ Executing migrations...\n";
        $executed = $runner->migrate();

        echo "✅ Successfully executed " . count($executed) . " migration(s):\n";
        foreach ($executed as $migration) {
            echo " - {$migration}\n";
        }
    }

    private function push(array $args): void
    {
        $schemaFile = $args[0] ?? 'schema.php';
        
        echo "🚀 Push: Generating and running migration from {$schemaFile}...\n";

        $this->generate($args);
        echo "\n";
        $this->migrate();

        echo "✅ Schema successfully pushed to database!\n";
    }

    private function status(): void
    {
        $database = $this->getDatabase();
        $runner = new MigrationRunner($database);

        $status = $runner->getMigrationStatus();

        echo "📊 Migration Status:\n";
        echo "====================\n";
        echo "✅ Executed migrations: " . $status['total_executed'] . "\n";
        echo "⏳ Pending migrations: " . $status['total_pending'] . "\n\n";

        if (!empty($status['executed'])) {
            echo "📋 Executed Migrations:\n";
            foreach ($status['executed'] as $migration) {
                $desc = $migration['description'] ? " - {$migration['description']}" : "";
                $batch = isset($migration['batch']) ? " [batch {$migration['batch']}]" : "";
                $date = isset($migration['executed_at']) ? " ({$migration['executed_at']})" : "";
                echo " ✅ {$migration['migration']}{$desc}{$batch}{$date}\n";
            }
            echo "\n";
        }

        if (!empty($status['pending'])) {
            echo "📋 Pending Migrations:\n";
            foreach ($status['pending'] as $migration) {
                $desc = $migration['description'] ? " - {$migration['description']}" : "";
                echo " ⏳ {$migration['name']}{$desc}\n";
            }
            echo "\n";
        }

        if (empty($status['executed']) && empty($status['pending'])) {
            echo "💡 No migrations found. Run 'php cli.php generate' to create your first migration.\n";
        }
    }

    private function rollback(): void
    {
        echo "🔄 Rolling back last migration...\n";

        $database = $this->getDatabase();
        $runner = new MigrationRunner($database);

        $rolledBack = $runner->rollback();

        if ($rolledBack) {
            echo "✅ Successfully rolled back: {$rolledBack}\n";
        } else {
            echo "ℹ️ Nothing to roll back - no migrations have been executed\n";
        }
    }

    private function reset(): void
    {
        echo "🔄 Resetting database (rolling back all migrations)...\n";

        $database = $this->getDatabase();
        $runner = new MigrationRunner($database);

        $executed = $runner->getExecutedMigrations();

        if (empty($executed)) {
            echo "ℹ️ No migrations to roll back\n";
            return;
        }

        echo "📋 Found " . count($executed) . " migration(s) to roll back:\n";
        foreach ($executed as $migration) {
            echo " - {$migration}\n";
        }

        echo "\n⏳ Rolling back migrations...\n";
        $rolledBackCount = 0;

        while ($migration = $runner->rollback()) {
            echo " - Rolled back: {$migration}\n";
            $rolledBackCount++;
        }

        echo "✅ Successfully rolled back {$rolledBackCount} migration(s)\n";
    }

    private function fresh(): void
    {
        echo "🔄 Fresh: Resetting and re-running all migrations...\n";

        $this->reset();
        echo "\n";
        $this->migrate();

        echo "✅ Database refreshed successfully!\n";
    }

    private function listMigrations(): void
    {
        $database = $this->getDatabase();
        $runner = new MigrationRunner($database);

        $migrationsPath = $runner->getMigrationsPath();

        if (!is_dir($migrationsPath)) {
            echo "ℹ️ No migrations directory found at: {$migrationsPath}\n";
            return;
        }

        echo "📋 Available Migrations:\n";
        echo "========================\n";

        $iterator = new DirectoryIterator($migrationsPath);
        $migrations = [];

        foreach ($iterator as $file) {
            if ($file->isDot() || !$file->isDir() || $file->getFilename() === '_schema_state.json') {
                continue;
            }
            
            $migrationName = $file->getFilename();
            $metadataFile = $file->getPathname() . '/metadata.json';
            $description = '';
            
            if (file_exists($metadataFile)) {
                $metadata = json_decode(file_get_contents($metadataFile), true);
                $description = $metadata['description'] ?? '';
            }
            
            $migrations[] = [
                'name' => $migrationName,
                'description' => $description
            ];
        }

        if (empty($migrations)) {
            echo "ℹ️ No migration files found\n";
            return;
        }

        // Sort by name (which includes timestamp)
        usort($migrations, fn($a, $b) => strcmp($a['name'], $b['name']));
        
        foreach ($migrations as $migration) {
            $desc = $migration['description'] ? " - {$migration['description']}" : "";
            echo " 📁 {$migration['name']}{$desc}\n";
        }
    }

    private function truncate(?string $tableName): void
    {
        if (!$tableName) {
            throw new RuntimeException("Table name is required. Usage: php cli.php truncate <table_name>");
        }

        $this->requirePasswordConfirmation('TRUNCATE', $tableName);

        $database = $this->getDatabase();

        // Check if table exists first
        $result = $database->rawQuery("SHOW TABLES LIKE ?", [$tableName]);
        if (empty($result)) {
            throw new RuntimeException("Table '{$tableName}' does not exist.");
        }

        // Perform truncate
        $database->rawQuery("TRUNCATE TABLE `{$tableName}`");

        echo "✅ Successfully truncated table '{$tableName}'\n";
        echo "⚠️  All data permanently deleted. Operation cannot be undone.\n";
    }

    private function drop(?string $tableName): void
    {
        if (!$tableName) {
            throw new RuntimeException("Table name is required. Usage: php cli.php drop <table_name>");
        }

        $this->requirePasswordConfirmation('DROP', $tableName);

        $database = $this->getDatabase();

        // Check if table exists first
        $result = $database->rawQuery("SHOW TABLES LIKE ?", [$tableName]);
        if (empty($result)) {
            throw new RuntimeException("Table '{$tableName}' does not exist.");
        }

        // Perform drop with foreign key checks disabled
        $database->rawQuery("SET FOREIGN_KEY_CHECKS = 0");
        $database->rawQuery("DROP TABLE `{$tableName}`");
        $database->rawQuery("SET FOREIGN_KEY_CHECKS = 1");

        echo "✅ Successfully dropped table '{$tableName}'\n";
        echo "⚠️  Table structure and data permanently deleted. Operation cannot be undone.\n";
    }

    private function showHelp(): void
    {
        echo "Database Migration CLI (Enhanced Multi-File Support)\n\n";
        echo "Commands:\n";
        echo " generate [schema.php] [--name=migration_name]  Generate incremental migration\n";
        echo " migrate                                        Run all pending migrations\n";
        echo " push [schema.php] [--name=migration_name]      Generate and run migration\n";
        echo " status                                         Show detailed migration status\n";
        echo " rollback                                       Rollback last migration\n";
        echo " reset                                          Rollback ALL migrations\n";
        echo " fresh                                          Reset and re-run all migrations\n";
        echo " list                                           List all migration files with descriptions\n";
        echo " truncate <table>                               Truncate table - REQUIRES PASSWORD\n";
        echo " drop <table>                                   Drop table - REQUIRES PASSWORD\n";
        echo " help                                           Show this help\n\n";
        echo "Options:\n";
        echo " --env=environment                              Use specific environment\n";
        echo " --name=migration_name                          Custom migration folder name\n\n";
        echo "Examples:\n";
        echo " php cli.php generate                           # Generate from schema.php\n";
        echo " php cli.php generate --name=add_user_roles     # Custom migration name\n";
        echo " php cli.php generate users_schema.php          # From specific schema file\n";
        echo " php cli.php migrate                            # Run pending migrations\n";
        echo " php cli.php push --name=initial_setup          # Generate & run with custom name\n";
        echo " php cli.php status                             # Detailed status with descriptions\n";
        echo " php cli.php list                               # List all migrations\n";
        echo " php cli.php --env=production status            # Check production status\n\n";
        echo "🔥 NEW FEATURES:\n";
        echo " - Custom migration names with --name= flag\n";
        echo " - Enhanced status with descriptions and batch info\n";
        echo " - Better migration listing with metadata\n";
        echo " - Multi-file support maintains previous migrations\n";
        echo " - Automatic migration folder naming\n\n";
        echo "🚨 DESTRUCTIVE COMMANDS SAFETY:\n";
        echo " - truncate/drop require password confirmation\n";
        echo " - Shows which database you're operating on\n";
        echo " - Prevents accidental data loss\n";
        echo " - Cannot be undone - use with extreme caution!\n";
    }
}

// Error handler for uncaught exceptions
set_exception_handler(function (Throwable $e) {
    echo "❌ Unexpected error: " . $e->getMessage() . "\n";
    echo "💡 Check your database connection and schema file\n";
    exit(1);
});

try {
    $cli = new SimpleMigrationCLI();
    $cli->run($argv);
} catch (Exception $e) {
    echo "❌ Error: " . $e->getMessage() . "\n";
    exit(1);
}