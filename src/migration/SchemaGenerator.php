<?php

namespace DatabaseLayer\Migration;

use DatabaseLayer\Schema\Table;
use DatabaseLayer\Schema\Column;
use DatabaseLayer\Schema\Index;
use DatabaseLayer\Schema\ForeignKey;
use DatabaseLayer\Config\DatabaseConfig;
use DatabaseLayer\Core\Database;
use RuntimeException;
use Exception;

/**
 * SchemaGenerator - Generates incremental database migrations from schema definitions
 * 
 * This class compares the current schema definition with the previous state
 * and generates SQL migrations for only the changes needed.
 */
class SchemaGenerator
{
    private string $migrationsPath;
    private string $stateFile;
    private array $previousSchema = [];
    private array $currentSchema = [];
    private $logger;

    /**
     * Constructor - Initializes the schema generator
     * 
     * @param string|null $migrationsPath Path to migrations directory
     */
    public function __construct(?string $migrationsPath = null, ?string $schemaFile = null)
    {
        $this->migrationsPath = $migrationsPath ?? getcwd() . '/migrations';

        // Create state file based on schema file name
        if ($schemaFile) {
            $schemaBaseName = pathinfo($schemaFile, PATHINFO_FILENAME);
            $this->stateFile = $this->migrationsPath . "/_schema_state_{$schemaBaseName}.json";
        } else {
            $this->stateFile = $this->migrationsPath . '/_schema_state.json';
        }

        $this->logger = \DatabaseLayer\Logging\Logger::getInstance();
        $this->ensureMigrationsDirectory();
        $this->loadPreviousState();
    }

    /**
     * Generate incremental migration from schema file
     * 
     * @param string $schemaFile Path to schema definition file
     * @param string|null $migrationName Custom migration name (optional)
     * @return string Path to generated migration directory
     * @throws RuntimeException If schema file not found or migration creation fails
     */
    public function generate(string $schemaFile = 'schema.php', ?string $migrationName = null): string
    {
        if (!file_exists($schemaFile)) {
            throw new RuntimeException("Schema file not found: {$schemaFile}");
        }

        $schemaDefinition = require $schemaFile;
        $this->currentSchema = $this->parseSchema($schemaDefinition);

        // Generate hash-based comparison for better change detection
        $currentHash = $this->generateSchemaHash($this->currentSchema);
        $previousHash = $this->generateSchemaHash($this->previousSchema);

        if ($currentHash === $previousHash) {
            echo "📝 No changes detected in schema\n";
            return '';
        }

        $changes = $this->detectChanges();
        if (empty($changes)) {
            echo "📝 No changes to migrate\n";
            return '';
        }

        return $this->createIncrementalMigration($changes, $migrationName);
    }

    /**
     * Load previous schema state from state file
     */
    private function loadPreviousState(): void
    {
        if (file_exists($this->stateFile)) {
            try {
                $state = json_decode(file_get_contents($this->stateFile), true);
                $this->previousSchema = $state['schema'] ?? [];
                $this->logger->debug('Loaded previous schema state', [
                    'tables' => array_keys($this->previousSchema)
                ]);
            } catch (Exception $e) {
                $this->logger->error('Failed to load previous state', ['error' => $e->getMessage()]);
                $this->previousSchema = [];
            }
        } else {
            $this->logger->debug('No previous state file found');
            $this->previousSchema = [];
        }
    }

    /**
     * Save current schema state to state file
     */
    private function saveCurrentState(): void
    {
        $state = [
            'schema' => $this->currentSchema,
            'last_updated' => date('Y-m-d H:i:s'),
            'hash' => $this->generateSchemaHash($this->currentSchema)
        ];

        try {
            file_put_contents($this->stateFile, json_encode($state, JSON_PRETTY_PRINT));
            $this->logger->debug('Saved current schema state');
        } catch (Exception $e) {
            $this->logger->error('Failed to save state', ['error' => $e->getMessage()]);
            throw new RuntimeException('Failed to save schema state: ' . $e->getMessage());
        }
    }

    /**
     * Ensure migrations directory exists
     */
    private function ensureMigrationsDirectory(): void
    {
        if (!is_dir($this->migrationsPath)) {
            if (!mkdir($this->migrationsPath, 0755, true)) {
                throw new RuntimeException("Failed to create migrations directory: {$this->migrationsPath}");
            }
            $this->logger->debug('Created migrations directory');
        }
    }

    /**
     * Generate hash for schema comparison
     * 
     * @param array $schema Schema definition array
     * @return string MD5 hash of the schema
     */
    private function generateSchemaHash(array $schema): string
    {
        return md5(json_encode($schema, JSON_UNESCAPED_SLASHES));
    }

    /**
     * Detect changes between current and previous schema - FIXED VERSION
     * 
     * @return array Array of changes needed
     */
    private function detectChanges(): array
    {
        $changes = [];

        // If no previous schema exists, this is the initial migration
        if (empty($this->previousSchema)) {
            $this->logger->info('No previous schema found - generating initial migration');

            // Order tables by dependencies (tables without foreign keys first)
            $tablesWithoutForeignKeys = [];
            $tablesWithForeignKeys = [];

            foreach ($this->currentSchema as $tableName => $tableSchema) {
                if (empty($tableSchema['foreign_keys'])) {
                    $tablesWithoutForeignKeys[$tableName] = $tableSchema;
                } else {
                    $tablesWithForeignKeys[$tableName] = $tableSchema;
                }
            }

            // Add tables without foreign keys first
            foreach ($tablesWithoutForeignKeys as $tableName => $tableSchema) {
                $changes[] = [
                    'type' => 'CREATE_TABLE',
                    'table' => $tableName,
                    'schema' => $tableSchema
                ];
            }

            // Then add tables with foreign keys
            foreach ($tablesWithForeignKeys as $tableName => $tableSchema) {
                $changes[] = [
                    'type' => 'CREATE_TABLE',
                    'table' => $tableName,
                    'schema' => $tableSchema
                ];
            }

            return $changes;
        }

        // Compare schemas for incremental changes
        $this->logger->info('Comparing current schema with previous state');

        // Check for new tables (tables in current but not in previous)
        foreach ($this->currentSchema as $tableName => $currentTableSchema) {
            if (!isset($this->previousSchema[$tableName])) {
                // This is a new table
                $this->logger->debug("New table detected: {$tableName}");
                $changes[] = [
                    'type' => 'CREATE_TABLE',
                    'table' => $tableName,
                    'schema' => $currentTableSchema
                ];
            } else {
                // Table exists, check for modifications
                $tableChanges = $this->detectTableChanges(
                    $tableName,
                    $this->previousSchema[$tableName],
                    $currentTableSchema
                );
                $changes = array_merge($changes, $tableChanges);
            }
        }

        // Check for dropped tables (tables in previous but not in current)
        foreach ($this->previousSchema as $tableName => $previousTableSchema) {
            if (!isset($this->currentSchema[$tableName])) {
                $this->logger->debug("Dropped table detected: {$tableName}");
                $changes[] = [
                    'type' => 'DROP_TABLE',
                    'table' => $tableName,
                    'schema' => $previousTableSchema
                ];
            }
        }

        return $changes;
    }

    /**
     * Detect changes for a specific table
     * 
     * @param string $tableName Name of the table
     * @param array $oldSchema Old schema definition
     * @param array $newSchema New schema definition
     * @return array Array of changes for the table
     */
    private function detectTableChanges(string $tableName, array $oldSchema, array $newSchema): array
    {
        $changes = [];

        // Compare columns
        $oldColumns = $oldSchema['columns'] ?? [];
        $newColumns = $newSchema['columns'] ?? [];

        // New columns
        foreach ($newColumns as $columnName => $columnDef) {
            if (!isset($oldColumns[$columnName])) {
                $changes[] = [
                    'type' => 'ADD_COLUMN',
                    'table' => $tableName,
                    'column' => $columnName,
                    'definition' => $columnDef
                ];
            } elseif ($this->columnDefinitionChanged($oldColumns[$columnName], $columnDef)) {
                $changes[] = [
                    'type' => 'MODIFY_COLUMN',
                    'table' => $tableName,
                    'column' => $columnName,
                    'old_definition' => $oldColumns[$columnName],
                    'new_definition' => $columnDef
                ];
            }
        }

        // Dropped columns
        foreach ($oldColumns as $columnName => $columnDef) {
            if (!isset($newColumns[$columnName])) {
                $changes[] = [
                    'type' => 'DROP_COLUMN',
                    'table' => $tableName,
                    'column' => $columnName,
                    'definition' => $columnDef
                ];
            }
        }

        // Index changes
        $oldIndexes = $oldSchema['indexes'] ?? [];
        $newIndexes = $newSchema['indexes'] ?? [];

        foreach ($newIndexes as $indexName => $indexDef) {
            if (!isset($oldIndexes[$indexName])) {
                $changes[] = [
                    'type' => 'ADD_INDEX',
                    'table' => $tableName,
                    'index' => $indexName,
                    'definition' => $indexDef
                ];
            } elseif ($this->indexDefinitionChanged($oldIndexes[$indexName], $indexDef)) {
                // For index changes, we need to drop and recreate
                $changes[] = [
                    'type' => 'DROP_INDEX',
                    'table' => $tableName,
                    'index' => $indexName
                ];
                $changes[] = [
                    'type' => 'ADD_INDEX',
                    'table' => $tableName,
                    'index' => $indexName,
                    'definition' => $indexDef
                ];
            }
        }

        foreach ($oldIndexes as $indexName => $indexDef) {
            if (!isset($newIndexes[$indexName])) {
                $changes[] = [
                    'type' => 'DROP_INDEX',
                    'table' => $tableName,
                    'index' => $indexName
                ];
            }
        }

        // Foreign key changes
        $oldForeignKeys = $oldSchema['foreign_keys'] ?? [];
        $newForeignKeys = $newSchema['foreign_keys'] ?? [];

        foreach ($newForeignKeys as $fkName => $fkDef) {
            if (!isset($oldForeignKeys[$fkName])) {
                $changes[] = [
                    'type' => 'ADD_FOREIGN_KEY',
                    'table' => $tableName,
                    'foreign_key' => $fkName,
                    'definition' => $fkDef
                ];
            } elseif ($this->foreignKeyDefinitionChanged($oldForeignKeys[$fkName], $fkDef)) {
                // For FK changes, drop and recreate
                $changes[] = [
                    'type' => 'DROP_FOREIGN_KEY',
                    'table' => $tableName,
                    'foreign_key' => $fkName
                ];
                $changes[] = [
                    'type' => 'ADD_FOREIGN_KEY',
                    'table' => $tableName,
                    'foreign_key' => $fkName,
                    'definition' => $fkDef
                ];
            }
        }

        foreach ($oldForeignKeys as $fkName => $fkDef) {
            if (!isset($newForeignKeys[$fkName])) {
                $changes[] = [
                    'type' => 'DROP_FOREIGN_KEY',
                    'table' => $tableName,
                    'foreign_key' => $fkName
                ];
            }
        }

        return $changes;
    }

    /**
     * Check if column definition has changed
     * 
     * @param array $old Old column definition
     * @param array $new New column definition
     * @return bool True if definition changed
     */
    private function columnDefinitionChanged(array $old, array $new): bool
    {
        $compareProps = ['type', 'nullable', 'default', 'unique', 'primary', 'auto_increment'];

        foreach ($compareProps as $prop) {
            $oldVal = $old[$prop] ?? null;
            $newVal = $new[$prop] ?? null;

            if ($oldVal !== $newVal) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check if index definition has changed
     * 
     * @param array $old Old index definition
     * @param array $new New index definition
     * @return bool True if definition changed
     */
    private function indexDefinitionChanged(array $old, array $new): bool
    {
        return $old['columns'] !== $new['columns'] || $old['unique'] !== $new['unique'];
    }

    /**
     * Check if foreign key definition has changed
     * 
     * @param array $old Old foreign key definition
     * @param array $new New foreign key definition
     * @return bool True if definition changed
     */
    private function foreignKeyDefinitionChanged(array $old, array $new): bool
    {
        $compareProps = ['column', 'referenced_table', 'referenced_column', 'on_delete', 'on_update'];

        foreach ($compareProps as $prop) {
            if (($old[$prop] ?? null) !== ($new[$prop] ?? null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parse schema definition into internal format
     * 
     * @param array $tables Array of Table objects
     * @return array Parsed schema definition
     */
    private function parseSchema(array $tables): array
    {
        $parsed = [];

        foreach ($tables as $tableName => $table) {
            if ($table instanceof Table) {
                $parsed[$tableName] = [
                    'columns' => $this->parseColumns($table->getColumns()),
                    'indexes' => $this->parseIndexes($table->getIndexes()),
                    'foreign_keys' => $this->parseForeignKeys($table->getForeignKeys())
                ];
            }
        }

        return $parsed;
    }

    /**
     * Parse columns into internal format
     * 
     * @param array $columns Array of Column objects
     * @return array Parsed column definitions
     */
    private function parseColumns(array $columns): array
    {
        $parsed = [];

        foreach ($columns as $column) {
            if ($column instanceof Column) {
                $parsed[$column->getName()] = [
                    'type' => $column->getType(),
                    'nullable' => $column->isNullable(),
                    'default' => $column->getDefault(),
                    'auto_increment' => $column->hasAutoIncrement(),
                    'primary' => $column->isPrimary(),
                    'unique' => $column->isUnique()
                ];
            }
        }

        return $parsed;
    }

    /**
     * Parse indexes into internal format
     * 
     * @param array $indexes Array of Index objects
     * @return array Parsed index definitions
     */
    private function parseIndexes(array $indexes): array
    {
        $parsed = [];

        foreach ($indexes as $index) {
            if ($index instanceof Index) {
                $indexName = $index->getName() ?: ($index->isUnique() ? 'uniq_' : 'idx_') . implode('_', $index->getColumns());
                $parsed[$indexName] = [
                    'columns' => $index->getColumns(),
                    'unique' => $index->isUnique()
                ];
            }
        }

        return $parsed;
    }

    /**
     * Parse foreign keys into internal format
     * 
     * @param array $foreignKeys Array of ForeignKey objects
     * @return array Parsed foreign key definitions
     */
    private function parseForeignKeys(array $foreignKeys): array
    {
        $parsed = [];

        foreach ($foreignKeys as $fk) {
            if ($fk instanceof ForeignKey) {
                $fkName = $fk->getName() ?: "fk_{$fk->getColumn()}_{$fk->getReferencedTable()}";
                $parsed[$fkName] = [
                    'column' => $fk->getColumn(),
                    'referenced_table' => $fk->getReferencedTable(),
                    'referenced_column' => $fk->getReferencedColumn(),
                    'on_delete' => $fk->getOnDelete(),
                    'on_update' => $fk->getOnUpdate()
                ];
            }
        }

        return $parsed;
    }

    /**
     * Create incremental migration from changes
     * 
     * @param array $changes Array of changes to apply
     * @param string|null $customName Custom migration name
     * @return string Path to migration directory
     */
    private function createIncrementalMigration(array $changes, ?string $customName = null): string
    {
        $timestamp = date('YmdHis');

        // Use custom name if provided, otherwise generate from changes
        if ($customName) {
            $migrationName = $customName;
        } else {
            $migrationName = $this->generateMigrationName($changes);
        }

        $migrationDir = $this->migrationsPath . DIRECTORY_SEPARATOR . "{$timestamp}_{$migrationName}";

        if (is_dir($migrationDir)) {
            throw new RuntimeException("Migration already exists: {$migrationDir}");
        }

        if (!mkdir($migrationDir, 0755, true)) {
            throw new RuntimeException("Failed to create migration directory: {$migrationDir}");
        }

        // Generate SQL files
        $upSQL = $this->generateIncrementalUpSQL($changes);
        $downSQL = $this->generateIncrementalDownSQL($changes);

        file_put_contents($migrationDir . '/migration.sql', $upSQL);
        file_put_contents($migrationDir . '/rollback.sql', $downSQL);

        // Generate metadata
        $metadata = [
            'name' => "{$timestamp}_{$migrationName}",
            'description' => $this->generateChangeDescription($changes),
            'created_at' => date('Y-m-d H:i:s'),
            'changes_count' => count($changes),
            'changes' => $changes,
            'custom_name' => $customName !== null
        ];

        file_put_contents($migrationDir . '/metadata.json', json_encode($metadata, JSON_PRETTY_PRINT));

        // Update state file with current schema
        $this->saveCurrentState();

        echo "✅ Migration generated: {$migrationDir}\n";
        echo "📝 Changes: " . $this->generateChangeDescription($changes) . "\n";

        return $migrationDir;
    }

    /**
     * Generate migration name from changes
     * 
     * @param array $changes Array of changes
     * @return string Migration name
     */
    private function generateMigrationName(array $changes): string
    {
        $operations = array_unique(array_column($changes, 'type'));
        $tables = array_unique(array_column($changes, 'table'));

        if (count($operations) === 1 && count($tables) === 1) {
            $op = strtolower(str_replace(['_', 'TABLE'], ['_', ''], $operations[0]));
            return "{$op}_{$tables[0]}";
        }

        return 'schema_changes_' . count($changes) . '_operations';
    }

    /**
     * Generate human-readable change description
     * 
     * @param array $changes Array of changes
     * @return string Description of changes
     */
    private function generateChangeDescription(array $changes): string
    {
        $descriptions = [];
        foreach ($changes as $change) {
            switch ($change['type']) {
                case 'CREATE_TABLE':
                    $descriptions[] = "Create table {$change['table']}";
                    break;
                case 'DROP_TABLE':
                    $descriptions[] = "Drop table {$change['table']}";
                    break;
                case 'ADD_COLUMN':
                    $descriptions[] = "Add column {$change['table']}.{$change['column']}";
                    break;
                case 'MODIFY_COLUMN':
                    $descriptions[] = "Modify column {$change['table']}.{$change['column']}";
                    break;
                case 'DROP_COLUMN':
                    $descriptions[] = "Drop column {$change['table']}.{$change['column']}";
                    break;
                case 'ADD_INDEX':
                    $descriptions[] = "Add index {$change['index']} to {$change['table']}";
                    break;
                case 'DROP_INDEX':
                    $descriptions[] = "Drop index {$change['index']} from {$change['table']}";
                    break;
                case 'ADD_FOREIGN_KEY':
                    $descriptions[] = "Add foreign key to {$change['table']}";
                    break;
                case 'DROP_FOREIGN_KEY':
                    $descriptions[] = "Drop foreign key from {$change['table']}";
                    break;
            }
        }

        return implode(', ', $descriptions);
    }

    /**
     * Generate SQL for applying changes (UP migration)
     * 
     * @param array $changes Array of changes
     * @return string SQL for UP migration
     */
    private function generateIncrementalUpSQL(array $changes): string
    {
        $sql = "-- Incremental migration generated at: " . date('Y-m-d H:i:s') . "\n\n";
        $sql .= "-- Disable foreign key checks for migration\n";
        $sql .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

        foreach ($changes as $change) {
            switch ($change['type']) {
                case 'CREATE_TABLE':
                    $sql .= $this->generateCreateTableSQL($change) . "\n\n";
                    break;

                case 'DROP_TABLE':
                    $sql .= "DROP TABLE IF EXISTS `{$change['table']}`;\n\n";
                    break;

                case 'ADD_COLUMN':
                    $columnSQL = $this->buildColumnDefinitionFromArray($change['definition']);
                    $sql .= "ALTER TABLE `{$change['table']}` ADD COLUMN `{$change['column']}` {$columnSQL};\n";
                    break;

                case 'MODIFY_COLUMN':
                    $columnSQL = $this->buildColumnDefinitionFromArray($change['new_definition']);
                    $sql .= "ALTER TABLE `{$change['table']}` MODIFY COLUMN `{$change['column']}` {$columnSQL};\n";
                    break;

                case 'DROP_COLUMN':
                    $sql .= "ALTER TABLE `{$change['table']}` DROP COLUMN `{$change['column']}`;\n";
                    break;

                case 'ADD_INDEX':
                    $indexType = $change['definition']['unique'] ? 'UNIQUE' : 'INDEX';
                    $columns = '`' . implode('`, `', $change['definition']['columns']) . '`';
                    $sql .= "ALTER TABLE `{$change['table']}` ADD {$indexType} `{$change['index']}` ({$columns});\n";
                    break;

                case 'DROP_INDEX':
                    $sql .= "ALTER TABLE `{$change['table']}` DROP INDEX `{$change['index']}`;\n";
                    break;

                case 'ADD_FOREIGN_KEY':
                    $fk = $change['definition'];
                    $sql .= "ALTER TABLE `{$change['table']}` ADD CONSTRAINT `{$change['foreign_key']}` " .
                        "FOREIGN KEY (`{$fk['column']}`) REFERENCES `{$fk['referenced_table']}` (`{$fk['referenced_column']}`) " .
                        "ON DELETE {$fk['on_delete']} ON UPDATE {$fk['on_update']};\n";
                    break;

                case 'DROP_FOREIGN_KEY':
                    $sql .= "ALTER TABLE `{$change['table']}` DROP FOREIGN KEY `{$change['foreign_key']}`;\n";
                    break;
            }
        }

        $sql .= "\n-- Re-enable foreign key checks\n";
        $sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";

        return $sql;
    }

    /**
     * Generate SQL for reverting changes (DOWN migration)
     * 
     * @param array $changes Array of changes
     * @return string SQL for DOWN migration
     */
    private function generateIncrementalDownSQL(array $changes): string
    {
        $sql = "-- Rollback migration generated at: " . date('Y-m-d H:i:s') . "\n\n";
        $sql .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

        // Reverse the changes for rollback
        foreach (array_reverse($changes) as $change) {
            switch ($change['type']) {
                case 'CREATE_TABLE':
                    $sql .= "DROP TABLE IF EXISTS `{$change['table']}`;\n";
                    break;

                case 'DROP_TABLE':
                    $sql .= $this->generateCreateTableSQL($change) . "\n\n";
                    break;

                case 'ADD_COLUMN':
                    $sql .= "ALTER TABLE `{$change['table']}` DROP COLUMN `{$change['column']}`;\n";
                    break;

                case 'MODIFY_COLUMN':
                    if (isset($change['old_definition'])) {
                        $columnSQL = $this->buildColumnDefinitionFromArray($change['old_definition']);
                        $sql .= "ALTER TABLE `{$change['table']}` MODIFY COLUMN `{$change['column']}` {$columnSQL};\n";
                    }
                    break;

                case 'DROP_COLUMN':
                    $columnSQL = $this->buildColumnDefinitionFromArray($change['definition']);
                    $sql .= "ALTER TABLE `{$change['table']}` ADD COLUMN `{$change['column']}` {$columnSQL};\n";
                    break;

                case 'ADD_INDEX':
                    $sql .= "ALTER TABLE `{$change['table']}` DROP INDEX `{$change['index']}`;\n";
                    break;

                case 'DROP_INDEX':
                    $indexType = $change['definition']['unique'] ? 'UNIQUE' : 'INDEX';
                    $columns = '`' . implode('`, `', $change['definition']['columns']) . '`';
                    $sql .= "ALTER TABLE `{$change['table']}` ADD {$indexType} `{$change['index']}` ({$columns});\n";
                    break;

                case 'ADD_FOREIGN_KEY':
                    $sql .= "ALTER TABLE `{$change['table']}` DROP FOREIGN KEY `{$change['foreign_key']}`;\n";
                    break;

                case 'DROP_FOREIGN_KEY':
                    $fk = $change['definition'];
                    $sql .= "ALTER TABLE `{$change['table']}` ADD CONSTRAINT `{$change['foreign_key']}` " .
                        "FOREIGN KEY (`{$fk['column']}`) REFERENCES `{$fk['referenced_table']}` (`{$fk['referenced_column']}`) " .
                        "ON DELETE {$fk['on_delete']} ON UPDATE {$fk['on_update']};\n";
                    break;
            }
        }

        $sql .= "\nSET FOREIGN_KEY_CHECKS = 1;\n";
        return $sql;
    }

    /**
     * Generate CREATE TABLE SQL from change definition
     * 
     * @param array $change Change definition
     * @return string CREATE TABLE SQL
     */
    private function generateCreateTableSQL(array $change): string
    {
        $table = Table::create($change['table']);
        $table->columns($this->buildColumnsFromDefinition($change['schema']['columns'] ?? []));
        $table->indexes($this->buildIndexesFromDefinition($change['schema']['indexes'] ?? []));
        $table->foreignKeys($this->buildForeignKeysFromDefinition($change['schema']['foreign_keys'] ?? []));

        return $table->toCreateSQL();
    }

    /**
     * Build Column objects from definition array
     * 
     * @param array $definitions Column definitions
     * @return array Array of Column objects
     */
    private function buildColumnsFromDefinition(array $definitions): array
    {
        $columns = [];
        foreach ($definitions as $name => $def) {
            $column = new Column($name, $def['type']);
            if (!$def['nullable']) $column->notNull();
            if ($def['default'] !== null) $column->default($def['default']);
            if ($def['unique']) $column->unique();
            if ($def['primary']) $column->primary();
            if ($def['auto_increment']) $column->autoIncrement();
            $columns[] = $column;
        }
        return $columns;
    }

    /**
     * Build Index objects from definition array
     * 
     * @param array $definitions Index definitions
     * @return array Array of Index objects
     */
    private function buildIndexesFromDefinition(array $definitions): array
    {
        $indexes = [];
        foreach ($definitions as $name => $def) {
            $index = Index::create($def['columns']);
            if ($def['unique']) $index->unique();
            $index->name($name);
            $indexes[] = $index;
        }
        return $indexes;
    }

    /**
     * Build ForeignKey objects from definition array
     * 
     * @param array $definitions Foreign key definitions
     * @return array Array of ForeignKey objects
     */
    private function buildForeignKeysFromDefinition(array $definitions): array
    {
        $foreignKeys = [];
        foreach ($definitions as $name => $def) {
            $fk = ForeignKey::create($def['column'])
                ->references($def['referenced_table'], $def['referenced_column'])
                ->onDelete($def['on_delete'])
                ->onUpdate($def['on_update'])
                ->name($name);
            $foreignKeys[] = $fk;
        }
        return $foreignKeys;
    }

    /**
     * Build column definition SQL from array
     * 
     * @param array $definition Column definition array
     * @return string Column definition SQL
     */
    private function buildColumnDefinitionFromArray(array $definition): string
    {
        $sql = $definition['type'];

        if (isset($definition['nullable']) && !$definition['nullable']) {
            $sql .= ' NOT NULL';
        }

        if (isset($definition['default']) && $definition['default'] !== null) {
            if ($definition['default'] === 'CURRENT_TIMESTAMP') {
                $sql .= ' DEFAULT CURRENT_TIMESTAMP';
            } elseif (is_bool($definition['default'])) {
                $sql .= ' DEFAULT ' . ($definition['default'] ? '1' : '0');
            } elseif (is_numeric($definition['default'])) {
                $sql .= " DEFAULT {$definition['default']}";
            } else {
                $sql .= " DEFAULT '{$definition['default']}'";
            }
        }

        if (isset($definition['auto_increment']) && $definition['auto_increment']) {
            $sql .= ' AUTO_INCREMENT';
        }

        if (isset($definition['unique']) && $definition['unique']) {
            $sql .= ' UNIQUE';
        }

        return $sql;
    }
}
