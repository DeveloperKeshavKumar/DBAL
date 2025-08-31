<?php
namespace DatabaseLayer\Model;

use DatabaseLayer\Core\Database;
use DatabaseLayer\Core\QueryBuilder;
use InvalidArgumentException;
use RuntimeException;

abstract class Model
{
    protected static string $table;
    protected static string $primaryKey = 'id';
    protected static array $fillable = [];
    protected static array $dates = ['created_at', 'updated_at'];
    protected array $attributes = [];
    protected array $original = [];
    protected bool $exists = false;

    private static ?Database $database = null;

    public function __construct(array $attributes = [])
    {
        $this->attributes = $attributes;
        $this->original = $attributes;
        $this->exists = !empty($attributes);
    }

    public static function setDatabase(Database $database): void
    {
        self::$database = $database;
    }

    protected static function getDatabase(): Database
    {
        if (self::$database === null) {
            throw new RuntimeException('Database not set on Model');
        }
        return self::$database;
    }

    // Find by ID
    public static function find(int $id): ?static
    {
        $result = static::query()
            ->where(static::$primaryKey, '=', $id)
            ->first();

        return $result ? new static($result) : null;
    }

    // Find or fail
    public static function findOrFail(int $id): static
    {
        $model = static::find($id);
        if (!$model) {
            throw new RuntimeException("Model not found with ID: {$id}");
        }
        return $model;
    }

    // Find all records
    public static function all(): array
    {
        $results = static::query()->get();
        return array_map(fn($row) => new static($row), $results);
    }

    // Create new record
    public static function create(array $data): static
    {
        $model = new static();
        $model->fill($data);
        $model->save();
        return $model;
    }

    // Fill model with data
    public function fill(array $data): self
    {
        foreach ($data as $key => $value) {
            if (in_array($key, static::$fillable)) {
                $this->attributes[$key] = $value;
            }
        }
        return $this;
    }

    // Save model
    public function save(): bool
    {
        $data = $this->getDirtyAttributes();
        
        if (empty($data)) {
            return true; // No changes to save
        }

        if ($this->exists) {
            // Update existing record
            return $this->performUpdate($data);
        } else {
            // Insert new record
            return $this->performInsert($data);
        }
    }

    // Update record
    public function update(array $data): bool
    {
        $this->fill($data);
        return $this->save();
    }

    // Delete record
    public function delete(): bool
    {
        if (!$this->exists) {
            return false;
        }

        $deleted = static::query()
            ->where(static::$primaryKey, '=', $this->attributes[static::$primaryKey])
            ->delete();

        if ($deleted > 0) {
            $this->exists = false;
            return true;
        }

        return false;
    }

    // Query builder
    public static function query(): QueryBuilder
    {
        return static::getDatabase()->query()->from(static::$table);
    }

    // Where clause
    public static function where(string $column, string $operator, mixed $value): QueryBuilder
    {
        return static::query()->where($column, $operator, $value);
    }

    // Where in clause
    public static function whereIn(string $column, array $values): QueryBuilder
    {
        return static::query()->whereIn($column, $values);
    }

    // Order by
    public static function orderBy(string $column, string $direction = 'ASC'): QueryBuilder
    {
        return static::query()->orderBy($column, $direction);
    }

    // Limit
    public static function limit(int $limit): QueryBuilder
    {
        return static::query()->limit($limit);
    }

    // Count records
    public static function count(): int
    {
        return static::getDatabase()->count(static::$table);
    }

    // Check if record exists
    public static function exists(array $conditions): bool
    {
        return static::getDatabase()->exists(static::$table, $conditions);
    }

    // Get dirty attributes (changed)
    protected function getDirtyAttributes(): array
    {
        $dirty = [];
        foreach ($this->attributes as $key => $value) {
            if (!array_key_exists($key, $this->original) || $this->original[$key] !== $value) {
                if (in_array($key, static::$fillable)) {
                    $dirty[$key] = $value;
                }
            }
        }
        return $dirty;
    }

    // Perform insert
    protected function performInsert(array $data): bool
    {
        // Add timestamps if they're in fillable
        if (in_array('created_at', static::$fillable)) {
            $data['created_at'] = date('Y-m-d H:i:s');
        }
        if (in_array('updated_at', static::$fillable)) {
            $data['updated_at'] = date('Y-m-d H:i:s');
        }

        $id = static::getDatabase()->insert(static::$table, $data);
        
        if ($id) {
            $this->attributes[static::$primaryKey] = $id;
            $this->attributes = array_merge($this->attributes, $data);
            $this->original = $this->attributes;
            $this->exists = true;
            return true;
        }

        return false;
    }

    // Perform update
    protected function performUpdate(array $data): bool
    {
        // Add updated_at timestamp if it's in fillable
        if (in_array('updated_at', static::$fillable)) {
            $data['updated_at'] = date('Y-m-d H:i:s');
        }

        $updated = static::query()
            ->where(static::$primaryKey, '=', $this->attributes[static::$primaryKey])
            ->update($data);

        if ($updated > 0) {
            $this->attributes = array_merge($this->attributes, $data);
            $this->original = $this->attributes;
            return true;
        }

        return false;
    }

    // Magic getters and setters
    public function __get(string $key): mixed
    {
        return $this->attributes[$key] ?? null;
    }

    public function __set(string $key, mixed $value): void
    {
        $this->attributes[$key] = $value;
    }

    public function __isset(string $key): bool
    {
        return isset($this->attributes[$key]);
    }

    // Get all attributes
    public function toArray(): array
    {
        return $this->attributes;
    }

    // Get table name
    public static function getTable(): string
    {
        return static::$table;
    }

    // Get primary key
    public static function getPrimaryKey(): string
    {
        return static::$primaryKey;
    }

    // Get fillable attributes
    public static function getFillable(): array
    {
        return static::$fillable;
    }
}
