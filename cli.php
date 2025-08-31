#!/usr/bin/env php
<?php

require_once 'autoload.php';

use DatabaseLayer\Migration\SchemaGenerator;
use DatabaseLayer\Migration\MigrationRunner;
use DatabaseLayer\Config\DatabaseConfig;
use DatabaseLayer\Core\Database;

class SimpleMigrationCLI
{
    public function run(array $argv): void
    {
        $command = $argv[1] ?? 'help';
        $args = array_slice($argv, 2);

        switch ($command) {
            case 'generate':
                $this->generate($args[0] ?? 'schema.php');
                break;

            case 'migrate':
                $this->migrate();
                break;

            case 'push':
                $this->push($args[0] ?? 'schema.php');
                break;

            case 'status':
                $this->status();
                break;

            case 'rollback':
                $this->rollback();
                break;

            default:
                $this->showHelp();
                break;
        }
    }

    private function generate(string $schemaFile): void
    {
        echo "🚀 Generating incremental migration from {$schemaFile}...\n";
        
        $generator = new SchemaGenerator();
        $migrationPath = $generator->generate($schemaFile);

        if (empty($migrationPath)) {
            return;
        }

        echo "📁 Files created:\n";
        echo " - migration.sql (incremental changes)\n";
        echo " - rollback.sql (rollback changes)\n";
        echo " - metadata.json (migration info)\n";
    }

    private function migrate(): void
    {
        echo "🚀 Running migrations...\n";
        
        $config = new DatabaseConfig();
        $database = new Database($config->getDatabaseConfig());
        $runner = new MigrationRunner($database);
        
        $executed = $runner->migrate();
        
        if (empty($executed)) {
            echo "✅ Nothing to migrate - all up to date\n";
        } else {
            echo "✅ Migrated:\n";
            foreach ($executed as $migration) {
                echo " - {$migration}\n";
            }
        }
    }

    private function push(string $schemaFile): void
    {
        echo "🚀 Generating and running migration from {$schemaFile}...\n";
        
        $this->generate($schemaFile);
        $this->migrate();
        
        echo "✅ Schema pushed to database!\n";
    }

    private function status(): void
    {
        echo "📊 Migration Status:\n";
        
        $config = new DatabaseConfig();
        $database = new Database($config->getDatabaseConfig());
        $runner = new MigrationRunner($database);
        
        $pending = $runner->getPendingMigrations();
        $executed = $runner->getExecutedMigrations();
        
        echo "✅ Executed migrations: " . count($executed) . "\n";
        echo "⏳ Pending migrations: " . count($pending) . "\n";
        
        if (!empty($pending)) {
            echo "\nPending:\n";
            foreach ($pending as $migration) {
                echo " - {$migration['name']}\n";
            }
        }
    }

    private function rollback(): void
    {
        echo "🔄 Rolling back last migration...\n";
        
        $config = new DatabaseConfig();
        $database = new Database($config->getDatabaseConfig());
        $runner = new MigrationRunner($database);
        
        $rolledBack = $runner->rollback();
        
        if ($rolledBack) {
            echo "✅ Rolled back: {$rolledBack}\n";
        } else {
            echo "❌ Nothing to roll back\n";
        }
    }

    private function showHelp(): void
    {
        echo "Database Migration CLI (Prisma/Drizzle Style)\n\n";
        echo "Commands:\n";
        echo " generate [schema.php]  Generate incremental migration from schema\n";
        echo " migrate               Run all pending migrations\n";
        echo " push [schema.php]     Generate and run migration in one command\n";
        echo " status                Show migration status\n";
        echo " rollback              Rollback last migration\n";
        echo " help                  Show this help\n\n";
        echo "Examples:\n";
        echo " php cli.php generate\n";
        echo " php cli.php migrate\n";
        echo " php cli.php push\n";
    }
}

try {
    $cli = new SimpleMigrationCLI();
    $cli->run($argv);
} catch (Exception $e) {
    echo "❌ Error: " . $e->getMessage() . "\n";
    exit(1);
}
