<?php
namespace DatabaseLayer\Schema;

class Table
{
    private string $name;
    private array $columns = [];
    private array $indexes = [];
    private array $foreignKeys = [];

    public function __construct(string $name)
    {
        $this->name = $name;
    }

    public static function create(string $name): self
    {
        return new self($name);
    }

    public function columns(array $columns): self
    {
        $this->columns = [];
        foreach ($columns as $column) {
            if ($column instanceof Column) {
                $this->columns[] = $column;
            } elseif (is_array($column)) {
                // Handle timestamps() which returns an array
                $this->columns = array_merge($this->columns, $column);
            }
        }
        return $this;
    }

    public function indexes(array $indexes): self
    {
        $this->indexes = $indexes;
        return $this;
    }

    public function foreignKeys(array $foreignKeys): self
    {
        $this->foreignKeys = $foreignKeys;
        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getColumns(): array
    {
        return $this->columns;
    }

    public function getIndexes(): array
    {
        return $this->indexes;
    }

    public function getForeignKeys(): array
    {
        return $this->foreignKeys;
    }

    public function toCreateSQL(): string
    {
        $sql = "CREATE TABLE `{$this->name}` (\n";

        // Add columns
        $columnSql = [];
        foreach ($this->columns as $column) {
            if ($column instanceof Column) {
                $columnSql[] = "  " . $column->toSQL();
            }
        }

        // Add primary key
        $primaryKeys = array_filter($this->columns, function($col) {
            return $col instanceof Column && $col->isPrimary();
        });

        if (!empty($primaryKeys)) {
            $pkColumns = array_map(fn($col) => "`{$col->getName()}`", $primaryKeys);
            $columnSql[] = "  PRIMARY KEY (" . implode(', ', $pkColumns) . ")";
        }

        // Add indexes
        foreach ($this->indexes as $index) {
            if ($index instanceof Index) {
                $columnSql[] = "  " . $index->toSQL();
            }
        }

        // Add foreign keys
        foreach ($this->foreignKeys as $fk) {
            if ($fk instanceof ForeignKey) {
                $columnSql[] = "  " . $fk->toSQL();
            }
        }

        $sql .= implode(",\n", $columnSql);
        $sql .= "\n) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;";

        return $sql;
    }

    public function toDropSQL(): string
    {
        return "DROP TABLE IF EXISTS `{$this->name}`;";
    }
}
