<?php

declare(strict_types=1);

namespace DatabaseLayer\Core;;

use DatabaseLayer\Config\DatabaseConfig;
use DatabaseLayer\Logging\Logger;
use PDO;
use PDOException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Main Database Layer Class
 */
class Database
{
    private ConnectionPool $pool;
    private ?PDO $currentConnection = null;
    private bool $inTransaction = false;
    private Logger $logger;

    public function __construct(array $config, int $maxConnections = 10)
    {
        if ($config === null) {
            $dbConfig = new DatabaseConfig();
            $config = $dbConfig->getDatabaseConfig();
            $maxConnections = $maxConnections ?? $dbConfig->getMaxConnections();
        }

        $this->pool = new ConnectionPool($config, $maxConnections);

        $this->logger = Logger::getInstance();
        $this->logger->connection('initialized');
    }

    public function query(): QueryBuilder
    {
        return new QueryBuilder();
    }

    public function execute(QueryBuilder $builder): array
    {
        $query = $builder->toSql();
        return $this->rawQuery($query['sql'], $query['bindings']);
    }

    public function rawQuery(string $sql, array $bindings = []): array
    {
        $connection = $this->getConnection();
        $startTime = microtime(true);

        try {
            $statement = $connection->prepare($sql);
            $statement->execute($bindings);
            $result = $statement->fetchAll();

            $executionTime = microtime(true) - $startTime;
            $this->logger->query($sql, $bindings, $executionTime);

            if ($executionTime > 1.0) { // 1 second threshold
                $this->logger->slowQuery($sql, $bindings, $executionTime);
            }

            if (!$this->inTransaction) {
                $this->releaseConnection($connection);
            }

            return $result;
        } catch (PDOException $e) {
            $this->logger->error('Query failed', [
                'sql' => $sql,
                'error' => $e->getMessage()
            ]);

            if (!$this->inTransaction) {
                $this->releaseConnection($connection);
            }
            throw new RuntimeException('Query execution failed: ' . $e->getMessage());
        }
    }

    public function insert(string $table, array $data): int
    {
        if (empty($data)) {
            throw new InvalidArgumentException('Insert data cannot be empty');
        }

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
            throw new RuntimeException('Insert failed: ' . $e->getMessage());
        }
    }

    public function beginTransaction(): void
    {
        $this->logger->debug('Starting transaction');
        if ($this->inTransaction) {
            throw new RuntimeException('Transaction already in progress');
        }

        $this->currentConnection = $this->pool->getConnection();
        $this->currentConnection->beginTransaction();
        $this->inTransaction = true;
    }

    public function commit(): void
    {
        $this->logger->debug('Committing transaction');
        if (!$this->inTransaction) {
            throw new RuntimeException('No transaction in progress');
        }

        $this->currentConnection->commit();
        $this->pool->releaseConnection($this->currentConnection);
        $this->currentConnection = null;
        $this->inTransaction = false;
    }

    public function rollback(): void
    {
        $this->logger->warning('Rolling back transaction');
        if (!$this->inTransaction) {
            throw new RuntimeException('No transaction in progress');
        }

        $this->currentConnection->rollBack();
        $this->pool->releaseConnection($this->currentConnection);
        $this->currentConnection = null;
        $this->inTransaction = false;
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
}
