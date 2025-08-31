<?php
namespace DatabaseLayer\Schema;

class Index
{
    private array $columns;
    private bool $unique = false;
    private ?string $name = null;

    public function __construct(array $columns)
    {
        $this->columns = $columns;
    }

    public static function create(array $columns): self
    {
        return new self($columns);
    }

    public function unique(): self
    {
        $this->unique = true;
        return $this;
    }

    public function name(string $name): self
    {
        $this->name = $name;
        return $this;
    }

    // ADDED MISSING GETTER METHODS
    public function getColumns(): array
    {
        return $this->columns;
    }

    public function isUnique(): bool
    {
        return $this->unique;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function toSQL(): string
    {
        $type = $this->unique ? 'UNIQUE KEY' : 'KEY';
        $indexName = $this->name ?: ($this->unique ? 'uniq_' : 'idx_') . implode('_', $this->columns);
        $columns = '`' . implode('`, `', $this->columns) . '`';
        return "{$type} `{$indexName}` ({$columns})";
    }

    public function toAlterSQL(string $tableName): string
    {
        $type = $this->unique ? 'UNIQUE INDEX' : 'INDEX';
        $indexName = $this->name ?: ($this->unique ? 'uniq_' : 'idx_') . implode('_', $this->columns);
        $columns = '`' . implode('`, `', $this->columns) . '`';
        return "ALTER TABLE `{$tableName}` ADD {$type} `{$indexName}` ({$columns});";
    }
}
