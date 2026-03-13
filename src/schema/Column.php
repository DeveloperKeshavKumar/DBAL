<?php

namespace DatabaseLayer\Schema;

class Column
{
    private string $name;
    private string $type;
    private bool $nullable = true;
    private mixed $default = null;
    private bool $unique = false;
    private bool $primary = false;
    private bool $autoIncrement = false;
    private ?string $onUpdate = null;

    public function __construct(string $name, string $type)
    {
        $this->name = $name;
        $this->type = $type;
    }

    // Static factory methods
    public static function id(string $name = 'id'): self
    {
        return (new self($name, 'BIGINT UNSIGNED'))
            ->autoIncrement()
            ->primary()
            ->notNull();
    }

    public static function string(string $name, int $length = 255): self
    {
        return new self($name, "VARCHAR({$length})");
    }

    public static function text(string $name): self
    {
        return new self($name, 'TEXT');
    }

    public static function longText(string $name): self
    {
        return new self($name, 'LONGTEXT');
    }

    public static function int(string $name): self
    {
        return new self($name, 'INT');
    }

    public static function bigInt(string $name): self
    {
        return new self($name, 'BIGINT');
    }

    public function unsigned(): self
    {
        if (str_contains($this->type, 'INT') || str_contains($this->type, 'DECIMAL')) {
            $this->type .= ' UNSIGNED';
        }
        return $this;
    }

    public static function boolean(string $name): self
    {
        return new self($name, 'BOOLEAN');
    }

    public static function decimal(string $name, int $precision = 10, int $scale = 2): self
    {
        return new self($name, "DECIMAL({$precision},{$scale})");
    }

    public static function timestamp(string $name): self
    {
        return new self($name, 'TIMESTAMP');
    }

    public static function datetime(string $name): self
    {
        return new self($name, 'DATETIME');
    }

    public static function date(string $name): self
    {
        return new self($name, 'DATE');
    }

    public static function json(string $name): self
    {
        return new self($name, 'JSON');
    }

    public static function enum(string $name, array $values): self
    {
        $valueStr = "'" . implode("','", $values) . "'";
        return new self($name, "ENUM({$valueStr})");
    }

    public static function timestamps(): array
    {
        return [
            self::timestamp('created_at')->default('CURRENT_TIMESTAMP')->notNull(),
            self::timestamp('updated_at')->default('CURRENT_TIMESTAMP')->onUpdate('CURRENT_TIMESTAMP')->notNull()
        ];
    }

    // Chain methods - ALL RETURN $this
    public function nullable(): self
    {
        $this->nullable = true;
        return $this;
    }

    public function notNull(): self
    {
        $this->nullable = false;
        return $this;
    }

    public function default(mixed $value): self
    {
        $this->default = $value;
        return $this;
    }

    public function unique(): self
    {
        $this->unique = true;
        return $this;
    }

    public function primary(): self
    {
        $this->primary = true;
        return $this;
    }

    public function autoIncrement(): self
    {
        $this->autoIncrement = true;
        return $this;
    }

    public function onUpdate(string $action): self
    {
        $this->onUpdate = $action;
        return $this;
    }

    // Getters
    public function getName(): string
    {
        return $this->name;
    }

    public function isPrimary(): bool
    {
        return $this->primary;
    }

    public function isUnique(): bool
    {
        return $this->unique;
    }

    public function isNullable(): bool
    {
        return $this->nullable;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getDefault(): mixed
    {
        return $this->default;
    }

    public function hasAutoIncrement(): bool
    {
        return $this->autoIncrement;
    }

    public function getOnUpdate(): ?string
    {
        return $this->onUpdate;
    }

    public function toSQL(): string
    {
        $sql = "`{$this->name}` {$this->type}";

        if (!$this->nullable) {
            $sql .= ' NOT NULL';
        }

        if ($this->default !== null) {
            if (in_array(strtoupper($this->default), ['CURRENT_TIMESTAMP', 'NOW()'])) {
                $sql .= " DEFAULT {$this->default}";
            } elseif (is_bool($this->default)) {
                $sql .= ' DEFAULT ' . ($this->default ? '1' : '0');
            } elseif (is_numeric($this->default)) {
                $sql .= " DEFAULT {$this->default}";
            } else {
                $sql .= " DEFAULT '{$this->default}'";
            }
        }

        if ($this->onUpdate) {
            $sql .= " ON UPDATE {$this->onUpdate}";
        }

        if ($this->autoIncrement) {
            $sql .= ' AUTO_INCREMENT';
        }

        if ($this->unique) {
            $sql .= ' UNIQUE';
        }

        return $sql;
    }
}
