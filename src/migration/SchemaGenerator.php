<?php
namespace DatabaseLayer\Migration;

use DatabaseLayer\Schema\Table;
use DatabaseLayer\Schema\Column;
use DatabaseLayer\Schema\Index;
use DatabaseLayer\Schema\ForeignKey;
use RuntimeException;

class SchemaGenerator
{
    private string $migrationsPath;
    private string $stateFile;
    private array $previousSchema = [];
    private array $currentSchema = [];

    public function __construct(?string $migrationsPath = null)
    {
        $this->migrationsPath = $migrationsPath ?? getcwd() . '/migrations';
        $this->stateFile = $this->migrationsPath . '/_schema_state.json';
        $this->ensureMigrationsDirectory();
        $this->loadPreviousState();
    }

    public function generate(string $schemaFile = 'schema.php'): string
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

        return $this->createIncrementalMigration($changes);
    }

    private function generateSchemaHash(array $schema): string
    {
        return md5(json_encode($schema, JSON_UNESCAPED_SLASHES));
    }

    private function detectChanges(): array
    {
        $changes = [];

        // FIXED: Ensure tables are created in dependency order
        $tablesWithForeignKeys = [];
        $tablesWithoutForeignKeys = [];

        // Separate tables by foreign key dependencies
        foreach ($this->currentSchema as $tableName => $tableSchema) {
            if (!isset($this->previousSchema[$tableName])) {
                if (!empty($tableSchema['foreign_keys'])) {
                    $tablesWithForeignKeys[$tableName] = $tableSchema;
                } else {
                    $tablesWithoutForeignKeys[$tableName] = $tableSchema;
                }
            } else {
                $tableChanges = $this->detectTableChanges(
                    $tableName,
                    $this->previousSchema[$tableName],
                    $tableSchema
                );
                $changes = array_merge($changes, $tableChanges);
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

        // Detect dropped tables
        foreach ($this->previousSchema as $tableName => $tableSchema) {
            if (!isset($this->currentSchema[$tableName])) {
                $changes[] = [
                    'type' => 'DROP_TABLE',
                    'table' => $tableName
                ];
            }
        }

        return $changes;
    }

    // ... [rest of the methods remain the same as in previous version]

    private function createIncrementalMigration(array $changes): string
    {
        $timestamp = date('YmdHis');
        $migrationName = $this->generateMigrationName($changes);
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
            'changes' => $changes
        ];

        file_put_contents($migrationDir . '/metadata.json', json_encode($metadata, JSON_PRETTY_PRINT));

        // Update state file with current schema
        $this->saveCurrentState();

        echo "✅ Migration generated: {$migrationDir}\n";
        echo "📝 Changes: " . $this->generateChangeDescription($changes) . "\n";

        return $migrationDir;
    }

    private function generateIncrementalUpSQL(array $changes): string
    {
        $sql = "-- Incremental migration generated at: " . date('Y-m-d H:i:s') . "\n\n";
        $sql .= "-- Disable foreign key checks for migration\n";
        $sql .= "SET FOREIGN_KEY_CHECKS = 0;\n\n";

        foreach ($changes as $change) {
            switch ($change['type']) {
                case 'CREATE_TABLE':
                    $sql .= $this->generateCreateTableSQL($change);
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
                    $indexType = $change['definition']['unique'] ?? false ? 'UNIQUE' : 'INDEX';
                    $columns = '`' . implode('`, `', $change['definition']['columns']) . '`';
                    $sql .= "ALTER TABLE `{$change['table']}` ADD {$indexType} `{$change['index']}` ({$columns});\n";
                    break;

                case 'DROP_INDEX':
                    $sql .= "ALTER TABLE `{$change['table']}` DROP INDEX `{$change['index']}`;\n";
                    break;

                case 'ADD_FOREIGN_KEY':
                    $fk = $change['definition'];
                    $constraintName = "fk_{$change['table']}_{$fk['column']}";
                    $sql .= "ALTER TABLE `{$change['table']}` ADD CONSTRAINT `{$constraintName}` " .
                           "FOREIGN KEY (`{$fk['column']}`) REFERENCES `{$fk['referenced_table']}` (`{$fk['referenced_column']}`) " .
                           "ON DELETE {$fk['on_delete']} ON UPDATE {$fk['on_update']};\n";
                    break;

                case 'DROP_FOREIGN_KEY':
                    $sql .= "ALTER TABLE `{$change['table']}` DROP FOREIGN KEY `{$change['foreign_key']}`;\n";
                    break;

                case 'DROP_TABLE':
                    $sql .= "DROP TABLE IF EXISTS `{$change['table']}`;\n";
                    break;
            }
        }

        $sql .= "\n-- Re-enable foreign key checks\n";
        $sql .= "SET FOREIGN_KEY_CHECKS = 1;\n";

        return $sql;
    }

    private function generateCreateTableSQL(array $change): string
    {
        $table = Table::create($change['table']);
        $table->columns($this->buildColumnsFromDefinition($change['schema']['columns'] ?? []));
        $table->indexes($this->buildIndexesFromDefinition($change['schema']['indexes'] ?? []));
        $table->foreignKeys($this->buildForeignKeysFromDefinition($change['schema']['foreign_keys'] ?? []));
        
        return $table->toCreateSQL() . "\n\n";
    }

    // ... [Include all the other private methods from the previous complete implementation]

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

        // Index and foreign key changes
        $changes = array_merge($changes, $this->detectIndexChanges($tableName, $oldSchema, $newSchema));
        $changes = array_merge($changes, $this->detectForeignKeyChanges($tableName, $oldSchema, $newSchema));

        return $changes;
    }

    private function detectIndexChanges(string $tableName, array $oldSchema, array $newSchema): array
    {
        $changes = [];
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

        return $changes;
    }

    private function detectForeignKeyChanges(string $tableName, array $oldSchema, array $newSchema): array
    {
        $changes = [];
        $oldFks = $oldSchema['foreign_keys'] ?? [];
        $newFks = $newSchema['foreign_keys'] ?? [];

        foreach ($newFks as $fkName => $fkDef) {
            if (!isset($oldFks[$fkName])) {
                $changes[] = [
                    'type' => 'ADD_FOREIGN_KEY',
                    'table' => $tableName,
                    'foreign_key' => $fkName,
                    'definition' => $fkDef
                ];
            }
        }

        foreach ($oldFks as $fkName => $fkDef) {
            if (!isset($newFks[$fkName])) {
                $changes[] = [
                    'type' => 'DROP_FOREIGN_KEY',
                    'table' => $tableName,
                    'foreign_key' => $fkName
                ];
            }
        }

        return $changes;
    }

    private function columnDefinitionChanged(array $old, array $new): bool
    {
        return json_encode($old, JSON_UNESCAPED_SLASHES) !== json_encode($new, JSON_UNESCAPED_SLASHES);
    }

    private function loadPreviousState(): void
    {
        if (file_exists($this->stateFile)) {
            $state = json_decode(file_get_contents($this->stateFile), true);
            $this->previousSchema = $state['schema'] ?? [];
        }
    }

    private function saveCurrentState(): void
    {
        $state = [
            'schema' => $this->currentSchema,
            'last_updated' => date('Y-m-d H:i:s'),
            'hash' => $this->generateSchemaHash($this->currentSchema)
        ];
        file_put_contents($this->stateFile, json_encode($state, JSON_PRETTY_PRINT));
    }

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

    private function generateChangeDescription(array $changes): string
    {
        $descriptions = [];
        foreach ($changes as $change) {
            switch ($change['type']) {
                case 'CREATE_TABLE':
                    $descriptions[] = "Create table {$change['table']}";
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
                case 'DROP_TABLE':
                    $descriptions[] = "Drop table {$change['table']}";
                    break;
            }
        }

        return implode(', ', $descriptions);
    }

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

                case 'ADD_COLUMN':
                    $sql .= "ALTER TABLE `{$change['table']}` DROP COLUMN `{$change['column']}`;\n";
                    break;

                case 'MODIFY_COLUMN':
                    if (isset($change['old_definition'])) {
                        $columnSQL = $this->buildColumnDefinitionFromArray($change['old_definition']);
                        $sql .= "ALTER TABLE `{$change['table']}` MODIFY COLUMN `{$change['column']}` {$columnSQL};\n";
                    } else {
                        $sql .= "-- Cannot restore previous definition for column {$change['table']}.{$change['column']}\n";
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
                    $indexType = $change['definition']['unique'] ?? false ? 'UNIQUE' : 'INDEX';
                    $columns = '`' . implode('`, `', $change['definition']['columns']) . '`';
                    $sql .= "ALTER TABLE `{$change['table']}` ADD {$indexType} `{$change['index']}` ({$columns});\n";
                    break;

                case 'ADD_FOREIGN_KEY':
                    $constraintName = "fk_{$change['table']}_{$change['definition']['column']}";
                    $sql .= "ALTER TABLE `{$change['table']}` DROP FOREIGN KEY `{$constraintName}`;\n";
                    break;

                case 'DROP_FOREIGN_KEY':
                    $sql .= "-- Cannot automatically restore foreign key {$change['foreign_key']}\n";
                    break;

                case 'DROP_TABLE':
                    $sql .= "-- Cannot automatically restore dropped table {$change['table']}\n";
                    break;
            }
        }

        $sql .= "\nSET FOREIGN_KEY_CHECKS = 1;\n";
        return $sql;
    }

    private function ensureMigrationsDirectory(): void
    {
        if (!is_dir($this->migrationsPath)) {
            if (!mkdir($this->migrationsPath, 0755, true)) {
                throw new RuntimeException("Failed to create migrations directory: {$this->migrationsPath}");
            }
        }
    }
}
