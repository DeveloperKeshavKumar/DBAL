<?php
namespace DatabaseLayer\Core;

use InvalidArgumentException;
use RuntimeException;

class QueryBuilder
{
    private ?Database $database;
    private string $table = '';
    private array $select = ['*'];
    private array $where = [];
    private array $joins = [];
    private array $orderBy = [];
    private ?int $limit = null;
    private ?int $offset = null;
    private array $bindings = [];

    public function __construct(?Database $database = null)
    {
        $this->database = $database;
    }

    public function from(string $table): self
    {
        $this->table = $this->escapeIdentifier($table);
        return $this;
    }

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

    public function join(string $table, string $first, string $operator, string $second): self
    {
        $this->joins[] = sprintf(
            'JOIN %s ON %s %s %s',
            $this->escapeIdentifier($table),
            $this->escapeIdentifier($first),
            $this->validateOperator($operator),
            $this->escapeIdentifier($second)
        );
        return $this;
    }

    public function leftJoin(string $table, string $first, string $operator, string $second): self
    {
        $this->joins[] = sprintf(
            'LEFT JOIN %s ON %s %s %s',
            $this->escapeIdentifier($table),
            $this->escapeIdentifier($first),
            $this->validateOperator($operator),
            $this->escapeIdentifier($second)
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

    // UPDATE method
    public function update(array $data): int
    {
        if (empty($this->table)) {
            throw new RuntimeException('No table specified');
        }

        if (empty($data)) {
            throw new InvalidArgumentException('Update data cannot be empty');
        }

        $setParts = [];
        foreach ($data as $column => $value) {
            $placeholder = $this->createPlaceholder($column . '_update');
            $setParts[] = "`{$column}` = {$placeholder}";
            $this->bindings[$placeholder] = $value;
        }

        $sql = "UPDATE {$this->table} SET " . implode(', ', $setParts);
        
        if (!empty($this->where)) {
            $sql .= ' WHERE ' . implode(' AND ', $this->where);
        }

        $result = $this->database->rawQuery($sql, $this->bindings);
        return $result['affected_rows'] ?? 0;
    }

    // DELETE method
    public function delete(): int
    {
        if (empty($this->table)) {
            throw new RuntimeException('No table specified');
        }

        $sql = "DELETE FROM {$this->table}";
        
        if (!empty($this->where)) {
            $sql .= ' WHERE ' . implode(' AND ', $this->where);
        } else {
            throw new RuntimeException('DELETE without WHERE clause is not allowed for safety');
        }

        $result = $this->database->rawQuery($sql, $this->bindings);
        return $result['affected_rows'] ?? 0;
    }

    public function get(): array
    {
        if (!$this->database) {
            throw new RuntimeException('Database instance not available');
        }

        return $this->database->execute($this);
    }

    public function first(): ?array
    {
        $results = $this->limit(1)->get();
        return empty($results) ? null : $results[0];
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
        // Special case for wildcard
        if ($identifier === '*') {
            return '*';
        }

        // Split by dot for table.column
        $parts = explode('.', $identifier);
        foreach ($parts as &$part) {
            if ($part === '*') {
                continue;
            }

            if (preg_match('/[^a-zA-Z0-9_]/', $part)) {
                throw new InvalidArgumentException("Invalid identifier: {$identifier}");
            }

            if ($part === '') {
                throw new InvalidArgumentException("Empty identifier");
            }
        }

        return implode('.', array_map(fn($p) => $p === '*' ? '*' : "`{$p}`", $parts));
    }

    private function validateOperator(string $operator): string
    {
        $allowed = ['=', '!=', '<>', '<', '>', '<=', '>=', 'LIKE', 'NOT LIKE', 'IS', 'IS NOT'];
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