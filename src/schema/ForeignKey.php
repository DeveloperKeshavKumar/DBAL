<?php
namespace DatabaseLayer\Schema;

class ForeignKey
{
    private string $column;
    private string $referencedTable;
    private string $referencedColumn;
    private string $onDelete = 'RESTRICT';
    private string $onUpdate = 'RESTRICT';
    private ?string $name = null;

    public function __construct(string $column)
    {
        $this->column = $column;
    }

    public static function create(string $column): self
    {
        return new self($column);
    }

    public function references(string $table, string $column): self
    {
        $this->referencedTable = $table;
        $this->referencedColumn = $column;
        return $this;
    }

    public function onDelete(string $action): self
    {
        $this->onDelete = strtoupper($action);
        return $this;
    }

    public function onUpdate(string $action): self
    {
        $this->onUpdate = strtoupper($action);
        return $this;
    }

    public function name(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    // ADDED MISSING GETTER METHODS
    public function getColumn(): string
    {
        return $this->column;
    }

    public function getReferencedTable(): string
    {
        return $this->referencedTable;
    }

    public function getReferencedColumn(): string
    {
        return $this->referencedColumn;
    }

    public function getOnDelete(): string
    {
        return $this->onDelete;
    }

    public function getOnUpdate(): string
    {
        return $this->onUpdate;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function toSQL(): string
    {
        $constraintName = $this->name ?: "fk_{$this->column}_{$this->referencedTable}";
        return "CONSTRAINT `{$constraintName}` FOREIGN KEY (`{$this->column}`) " .
               "REFERENCES `{$this->referencedTable}` (`{$this->referencedColumn}`) " .
               "ON DELETE {$this->onDelete} ON UPDATE {$this->onUpdate}";
    }

    public function toAlterSQL(string $tableName): string
    {
        return "ALTER TABLE `{$tableName}` ADD " . $this->toSQL() . ";";
    }
}
