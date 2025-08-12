<?php

declare(strict_types=1);

namespace DatabaseLayer;

use PDO;
use PDOException;
use InvalidArgumentException;
use RuntimeException;

/**
 * Main Database Layer Class
 */
class DatabaseLayer
{
    private ConnectionPool $pool;
    private ?PDO $currentConnection = null;
    private bool $inTransaction = false;
    
    public function __construct(array $config, int $maxConnections = 10)
    {
        $this->pool = new ConnectionPool($config, $maxConnections);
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
        
        try {
            $statement = $connection->prepare($sql);
            $statement->execute($bindings);
            
            $result = $statement->fetchAll();
            
            if (!$this->inTransaction) {
                $this->releaseConnection($connection);
            }
            
            return $result;
        } catch (PDOException $e) {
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
        if ($this->inTransaction) {
            throw new RuntimeException('Transaction already in progress');
        }
        
        $this->currentConnection = $this->pool->getConnection();
        $this->currentConnection->beginTransaction();
        $this->inTransaction = true;
    }
    
    public function commit(): void
    {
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
