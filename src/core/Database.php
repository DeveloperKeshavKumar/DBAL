<?php

declare(strict_types=1);

namespace DatabaseLayer\Core;

use PDO;
use PDOException;
use RuntimeException;
use InvalidArgumentException;
use DatabaseLayer\Config\DatabaseConfig;
use DatabaseLayer\Logging\Logger;

/**
 * Main Database Layer Class
 */
class Database
{
    private ConnectionPool $pool;
    private ?PDO $currentConnection = null;
    private bool $inTransaction = false;
    private Logger $logger;
    private int $transactionDepth = 0;

    public function __construct(array $config, ?int $maxConnections = null)
    {
        if ($config instanceof DatabaseConfig) {
            $config = $config->getDatabaseConfig();
            $maxConnections = $maxConnections ?? $config->getMaxConnections();
        }

        $this->pool = new ConnectionPool($config, $maxConnections ?? 25);
        $this->logger = Logger::getInstance();
        $this->logger->connection('initialized');
    }

    public function getExistingTables(): array
    {
        $result = $this->rawQuery("SHOW TABLES");
        return array_column($result, 'Tables_in_' . $this->getDatabaseName());
    }

    private function getDatabaseName(): string
    {
        $config = new DatabaseConfig();
        $dbConfig = $config->getDatabaseConfig();
        return $dbConfig['database'];
    }

    public function query(): QueryBuilder
    {
        return new QueryBuilder($this);
    }

    public function execute(QueryBuilder $builder): array
    {
        $query = $builder->toSql();
        return $this->rawQuery($query['sql'], $query['bindings']);
    }

    // Add this method to your Database class
    public function exec(string $sql): int
    {
        $connection = $this->getConnection();
        $startTime = microtime(true);

        try {
            $this->logger->debug('Executing SQL (multi-statement)', ['sql' => $sql]);

            // Use PDO::exec() for DDL statements and multiple statements
            $affectedRows = $connection->exec($sql);

            $executionTime = microtime(true) - $startTime;
            $this->logger->query($sql, [], $executionTime);

            if ($executionTime > 1.0) {
                $this->logger->slowQuery($sql, [], $executionTime);
            }

            if (!$this->inTransaction) {
                $this->releaseConnection($connection);
            }

            return $affectedRows;
        } catch (PDOException $e) {
            $this->logger->error('Exec failed', [
                'sql' => $sql,
                'error' => $e->getMessage(),
                'pdo_error_code' => $e->getCode()
            ]);

            if (!$this->inTransaction) {
                $this->releaseConnection($connection);
            }

            throw new RuntimeException('Exec failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public function rawQuery(string $sql, array $bindings = []): array
    {
        $connection = $this->getConnection();
        $startTime = microtime(true);

        try {
            // Log the query for debugging
            $this->logger->debug('Executing SQL query', [
                'sql' => $sql,
                'bindings' => $bindings
            ]);

            $statement = $connection->prepare($sql);
            $statement->execute($bindings);

            // CRITICAL: Force associative array fetch mode for all SELECT-like queries
            if (
                stripos(trim($sql), 'SELECT') === 0 ||
                stripos(trim($sql), 'DESCRIBE') === 0 ||
                stripos(trim($sql), 'SHOW') === 0
            ) {
                $result = $statement->fetchAll(PDO::FETCH_ASSOC);
            } elseif (stripos(trim($sql), 'INSERT') === 0) {
                $result = [
                    'last_insert_id' => (int) $connection->lastInsertId(),
                    'affected_rows' => $statement->rowCount()
                ];
            } else {
                $result = ['affected_rows' => $statement->rowCount()];
            }

            $executionTime = microtime(true) - $startTime;
            $this->logger->query($sql, $bindings, $executionTime);

            if ($executionTime > 1.0) {
                $this->logger->slowQuery($sql, $bindings, $executionTime);
            }

            if (!$this->inTransaction) {
                $this->releaseConnection($connection);
            }

            return is_array($result) ? $result : [];
        } catch (PDOException $e) {
            $this->logger->error('Query failed', [
                'sql' => $sql,
                'bindings' => $bindings,
                'error' => $e->getMessage(),
                'pdo_error_code' => $e->getCode()
            ]);

            if (!$this->inTransaction) {
                $this->releaseConnection($connection);
            }

            throw new RuntimeException('Query execution failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public function insert(string $table, array $data): int
    {
        if (empty($data)) {
            throw new InvalidArgumentException('Insert data cannot be empty');
        }

        // Sanitize table name
        $table = preg_replace('/[^a-zA-Z0-9_]/', '', $table);
        $columns = array_keys($data);
        $placeholders = array_map(fn($col) => ":{$col}", $columns);

        $sql = sprintf(
            'INSERT INTO `%s` (`%s`) VALUES (%s)',
            $table,
            implode('`, `', $columns),
            implode(', ', $placeholders)
        );

        $connection = $this->getConnection();

        try {
            $statement = $connection->prepare($sql);
            $statement->execute($data);
            $lastId = (int) $connection->lastInsertId();

            if (!$this->inTransaction) {
                $this->releaseConnection($connection);
            }

            return $lastId;
        } catch (PDOException $e) {
            if (!$this->inTransaction) {
                $this->releaseConnection($connection);
            }

            throw new RuntimeException('Insert failed: ' . $e->getMessage(), 0, $e);
        }
    }

    public function beginTransaction(): void
    {
        $this->logger->debug('Starting transaction', ['depth' => $this->transactionDepth]);

        if (!$this->inTransaction) {
            $this->currentConnection = $this->pool->getConnection();
            $this->currentConnection->beginTransaction();
            $this->inTransaction = true;
            $this->transactionDepth = 1;
        } else {
            // Use savepoints for nested transactions
            $savepointName = 'sp_' . $this->transactionDepth;
            $this->currentConnection->exec("SAVEPOINT {$savepointName}");
            $this->transactionDepth++;
        }
    }

    public function inTransaction(): bool
    {
        return $this->inTransaction;
    }

    public function commit(): void
    {
        $this->logger->debug('Committing transaction', ['depth' => $this->transactionDepth]);

        if (!$this->inTransaction) {
            throw new RuntimeException('No transaction in progress');
        }

        $this->transactionDepth--;

        if ($this->transactionDepth === 0) {
            $this->currentConnection->commit();
            $this->pool->releaseConnection($this->currentConnection);
            $this->currentConnection = null;
            $this->inTransaction = false;
        }

        // For nested transactions, we don't need to do anything special
        // The savepoint will be automatically released
    }

    public function rollback(): void
    {
        $this->logger->warning('Rolling back transaction', ['depth' => $this->transactionDepth]);

        if (!$this->inTransaction) {
            throw new RuntimeException('No transaction in progress');
        }

        if ($this->transactionDepth === 1) {
            $this->currentConnection->rollBack();
            $this->pool->releaseConnection($this->currentConnection);
            $this->currentConnection = null;
            $this->inTransaction = false;
            $this->transactionDepth = 0;
        } else {
            // Rollback to savepoint
            $savepointName = 'sp_' . ($this->transactionDepth - 1);
            $this->currentConnection->exec("ROLLBACK TO SAVEPOINT {$savepointName}");
            $this->transactionDepth--;
        }
    }

    private function getConnection(): PDO
    {
        if ($this->inTransaction && $this->currentConnection) {
            return $this->currentConnection;
        }

        return $this->pool->getConnection();
    }

    private function releaseConnection(PDO $connection): void
    {
        if (!$this->inTransaction) {
            $this->pool->releaseConnection($connection);
        }
    }

    public function getPoolStats(): array
    {
        return $this->pool->getStats();
    }

    public function exists(string $table, array $conditions): bool
    {
        $query = $this->query()->from($table);

        foreach ($conditions as $column => $value) {
            $query->where($column, '=', $value);
        }

        $result = $this->execute($query->limit(1));
        return !empty($result);
    }

    public function count(string $table, array $conditions = []): int
    {
        $query = $this->query()->from($table)->select(['COUNT(*) as count']);

        foreach ($conditions as $column => $value) {
            $query->where($column, '=', $value);
        }

        $result = $this->execute($query);
        return (int) ($result[0]['count'] ?? 0);
    }
}
