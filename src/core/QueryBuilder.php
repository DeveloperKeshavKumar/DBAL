<?php

declare(strict_types=1);

namespace DatabaseLayer\Core;;

use InvalidArgumentException;
use RuntimeException;

/**
 * Query Builder - Safe SQL construction
 */
class QueryBuilder
{
    private string $table = '';
    private array $select = ['*'];
    private array $where = [];
    private array $joins = [];
    private array $orderBy = [];
    private ?int $limit = null;
    private ?int $offset = null;
    private array $bindings = [];
    
    public function table(string $table): self
    {
        $this->table = $this->escapeIdentifier($table);
        return $this;
    }
    
    public function select(array|string $columns = ['*']): self
    {
        $this->select = is_array($columns) ? $columns : [$columns];
        return $this;
    }
    
    public function where(string $column, string $operator, mixed $value): self
    {
        $placeholder = $this->createPlaceholder($column);
        $this->where[] = sprintf(
            '%s %s %s',
            $this->escapeIdentifier($column),
            $this->validateOperator($operator),
            $placeholder
        );
        $this->bindings[$placeholder] = $value;
        return $this;
    }
    
    public function whereIn(string $column, array $values): self
    {
        if (empty($values)) {
            throw new InvalidArgumentException('WHERE IN values cannot be empty');
        }
        
        $placeholders = [];
        foreach ($values as $i => $value) {
            $placeholder = ":{$column}_in_{$i}";
            $placeholders[] = $placeholder;
            $this->bindings[$placeholder] = $value;
        }
        
        $this->where[] = sprintf(
            '%s IN (%s)',
            $this->escapeIdentifier($column),
            implode(', ', $placeholders)
        );
        
        return $this;
    }
    
    public function orderBy(string $column, string $direction = 'ASC'): self
    {
        $direction = strtoupper($direction);
        if (!in_array($direction, ['ASC', 'DESC'])) {
            throw new InvalidArgumentException('Order direction must be ASC or DESC');
        }
        
        $this->orderBy[] = sprintf(
            '%s %s',
            $this->escapeIdentifier($column),
            $direction
        );
        return $this;
    }
    
    public function limit(int $limit): self
    {
        if ($limit < 0) {
            throw new InvalidArgumentException('Limit must be non-negative');
        }
        $this->limit = $limit;
        return $this;
    }
    
    public function offset(int $offset): self
    {
        if ($offset < 0) {
            throw new InvalidArgumentException('Offset must be non-negative');
        }
        $this->offset = $offset;
        return $this;
    }
    
    public function toSql(): array
    {
        if (empty($this->table)) {
            throw new RuntimeException('No table specified');
        }
        
        $sql = 'SELECT ' . implode(', ', array_map([$this, 'escapeIdentifier'], $this->select));
        $sql .= ' FROM ' . $this->table;
        
        if (!empty($this->joins)) {
            $sql .= ' ' . implode(' ', $this->joins);
        }
        
        if (!empty($this->where)) {
            $sql .= ' WHERE ' . implode(' AND ', $this->where);
        }
        
        if (!empty($this->orderBy)) {
            $sql .= ' ORDER BY ' . implode(', ', $this->orderBy);
        }
        
        if ($this->limit !== null) {
            $sql .= ' LIMIT ' . $this->limit;
        }
        
        if ($this->offset !== null) {
            $sql .= ' OFFSET ' . $this->offset;
        }
        
        return ['sql' => $sql, 'bindings' => $this->bindings];
    }
    
private function escapeIdentifier(string $identifier): string
{
    // Special case for wildcard (*) which is valid in SQL SELECT statements
    if ($identifier === '*') {
        return '*';
    }

    // Split identifier by dot in case it's table.column
    $parts = explode('.', $identifier);
    
    foreach ($parts as &$part) {
        // Skip processing for wildcard
        if ($part === '*') {
            continue;
        }

        // Check if the part contains any non-alphanumeric characters (except underscore)
        if (preg_match('/[^a-zA-Z0-9_]/', $part)) {
            throw new InvalidArgumentException("Invalid identifier: {$identifier}");
        }

        // Don't allow empty parts
        if ($part === '') {
            throw new InvalidArgumentException("Empty identifier");
        }
    }
    
    return implode('.', array_map(fn($p) => $p === '*' ? '*' : "`{$p}`", $parts));
}
    
    private function validateOperator(string $operator): string
    {
        $allowed = ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE'];
        $operator = strtoupper($operator);
        
        if (!in_array($operator, $allowed)) {
            throw new InvalidArgumentException("Invalid operator: {$operator}");
        }
        
        return $operator;
    }
    
    private function createPlaceholder(string $column): string
    {
        $base = ':' . preg_replace('/[^a-zA-Z0-9_]/', '', $column);
        $counter = 0;
        $placeholder = $base;
        
        while (isset($this->bindings[$placeholder])) {
            $placeholder = $base . '_' . (++$counter);
        }
        
        return $placeholder;
    }
}