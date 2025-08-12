<?php

/**
 * Production-Grade Database Layer for PHP 8.3+
 * 
 * Core Foundation - Phase 1
 * Features: Connection pooling, basic query builder, prepared statements
 */

require_once 'src/core/ConnectionPool.php';
require_once 'src/core/QueryBuilder.php';
require_once 'src/core/Database.php';

use DatabaseLayer\ConnectionPool;
use DatabaseLayer\QueryBuilder;
use DatabaseLayer\DatabaseLayer;



class DatabaseTest
{
    private array $config = [
        'host' => 'localhost',
        'database' => 'testdb',
        'username' => 'root',
        'password' => '',
        'port' => 3306,
        'timeout' => 5
    ];

    private int $testCount = 0;
    private int $passedCount = 0;
    private array $failedTests = [];

    public function runAllTests(): void
    {
        $this->testConnectionPool();
        $this->testQueryBuilder();
        $this->testDatabaseLayer();
        $this->testTransactions();

        echo "\nTest Results:\n";
        echo "Total Tests: {$this->testCount}\n";
        echo "Passed: {$this->passedCount}\n";
        echo "Failed: " . ($this->testCount - $this->passedCount) . "\n";

        if (!empty($this->failedTests)) {
            echo "\nFailed Tests:\n";
            foreach ($this->failedTests as $test) {
                echo "- {$test}\n";
            }
        }
    }

    private function assert(bool $condition, string $message): void
    {
        $this->testCount++;
        if ($condition) {
            $this->passedCount++;
            echo "✓ PASS: {$message}\n";
        } else {
            $this->failedTests[] = $message;
            echo "✗ FAIL: {$message}\n";
        }
    }

    private function testConnectionPool(): void
    {
        echo "\n=== Testing ConnectionPool ===\n";

        // Test valid configuration
        $pool = new ConnectionPool($this->config, 2);
        $this->assert(true, 'ConnectionPool instantiation with valid config');

        // Test missing config
        try {
            new ConnectionPool(['host' => 'localhost'], 2);
            $this->assert(false, 'Should throw on missing config');
        } catch (InvalidArgumentException $e) {
            $this->assert(true, 'Throws on missing config');
        }

        // Test connection creation
        $conn1 = $pool->getConnection();
        $this->assert($conn1 instanceof PDO, 'Returns PDO connection');

        // Test connection reuse
        $pool->releaseConnection($conn1);
        $conn2 = $pool->getConnection();
        $this->assert($conn1 === $conn2, 'Reuses released connection');

        // Test connection limit
        $conn3 = $pool->getConnection(); // Second connection
        try {
            $pool->getConnection(); // Should throw
            $this->assert(false, 'Should throw when pool exhausted');
        } catch (RuntimeException $e) {
            $this->assert(true, 'Throws when pool exhausted');
        }

        // Test stats
        $stats = $pool->getStats();
        $this->assert($stats['active_connections'] === 2, 'Correct active connections count');
        $this->assert($stats['max_connections'] === 2, 'Correct max connections count');

        // Cleanup
        $pool->releaseConnection($conn2);
        $pool->releaseConnection($conn3);
    }

    private function testQueryBuilder(): void
    {
        echo "\n=== Testing QueryBuilder ===\n";

        $qb = new QueryBuilder();

        // Test table method
        $qb->table('users');
        $sql = $qb->toSql();
        $this->assert(strpos($sql['sql'], 'FROM `users`') !== false, 'Sets table correctly');

        // Test select
        $qb->select(['id', 'name']);
        $sql = $qb->toSql();
        $this->assert(strpos($sql['sql'], 'SELECT `id`, `name`') !== false, 'Sets select columns');

        // Test where
        $qb->where('status', '=', 'active');
        $sql = $qb->toSql();
        $this->assert(strpos($sql['sql'], 'WHERE `status` = :status') !== false, 'Creates WHERE clause');
        $this->assert($sql['bindings'][':status'] === 'active', 'Sets WHERE binding');

        // Test whereIn
        $qb->whereIn('role', ['admin', 'user']);
        $sql = $qb->toSql();
        $this->assert(preg_match('/WHERE.*`role` IN \(:[^)]+\)/', $sql['sql']) === 1, 'Creates WHERE IN clause');

        // Test orderBy
        $qb->orderBy('created_at', 'DESC');
        $sql = $qb->toSql();
        $this->assert(strpos($sql['sql'], 'ORDER BY `created_at` DESC') !== false, 'Creates ORDER BY');

        // Test limit/offset
        $qb->limit(10)->offset(5);
        $sql = $qb->toSql();
        $this->assert(strpos($sql['sql'], 'LIMIT 10') !== false, 'Sets LIMIT');
        $this->assert(strpos($sql['sql'], 'OFFSET 5') !== false, 'Sets OFFSET');

        // Test invalid operator
        try {
            $qb->where('name', 'LIKE', 'John');
            $this->assert(true, 'Valid operator LIKE');
            $qb->where('name', 'BAD', 'John');
            $this->assert(false, 'Should throw on invalid operator');
        } catch (InvalidArgumentException $e) {
            $this->assert(true, 'Throws on invalid operator');
        }

        // Test empty whereIn
        try {
            $qb->whereIn('role', []);
            $this->assert(false, 'Should throw on empty WHERE IN');
        } catch (InvalidArgumentException $e) {
            $this->assert(true, 'Throws on empty WHERE IN');
        }

        // Test SQL injection protection
        $qb = new QueryBuilder();
        try {
            $qb->table('users; DROP TABLE users;--');
            $this->assert(false, 'Should reject invalid table names');
        } catch (InvalidArgumentException $e) {
            $this->assert(true, 'Rejects invalid table names');
        }

        // Test that valid names work
        $qb = new QueryBuilder();
        $qb->table('valid_table')->select('*');
        $sql = $qb->toSql();
        $this->assert(
            strpos($sql['sql'], 'FROM `valid_table`') !== false &&
                strpos($sql['sql'], 'DROP') === false,
            'Accepts valid table names'
        );

        // Test table.column notation
        $qb = new QueryBuilder();
        $qb->table('valid.table')->select(['valid.table.column']);
        $sql = $qb->toSql();
        $this->assert(
            strpos($sql['sql'], 'FROM `valid`.`table`') !== false &&
                strpos($sql['sql'], 'SELECT `valid`.`table`.`column`') !== false,
            'Handles valid table.column notation'
        );

        // Test wildcard support
        $qb = new QueryBuilder();
        $qb->table('users')->select('*');
        $sql = $qb->toSql();
        $this->assert(strpos($sql['sql'], 'SELECT * FROM') !== false, 'Handles wildcard');

        // Test table.column notation
        $qb = new QueryBuilder();
        $qb->table('valid.table')->select(['valid.table.column']);
        $sql = $qb->toSql();
        $this->assert(
            strpos($sql['sql'], 'FROM `valid`.`table`') !== false &&
                strpos($sql['sql'], 'SELECT `valid`.`table`.`column`') !== false,
            'Handles valid table.column notation'
        );

        // Test invalid identifiers
        try {
            $qb = new QueryBuilder();
            $qb->table('users; DROP')->select('*');
            $this->assert(false, 'Should reject invalid table names');
        } catch (InvalidArgumentException $e) {
            $this->assert(true, 'Rejects invalid table names');
        }
    }

    private function testDatabaseLayer(): void
    {
        echo "\n=== Testing DatabaseLayer ===\n";

        $db = new DatabaseLayer($this->config, 2);

        // Test query builder execution
        $qb = $db->query()
            ->table('users')
            ->select(['id', 'name'])
            ->where('status', '=', 'active')
            ->limit(1);

        try {
            $result = $db->execute($qb);
            $this->assert(is_array($result), 'Executes query builder');
        } catch (RuntimeException $e) {
            $this->assert(false, 'Query execution failed: ' . $e->getMessage());
        }

        // Test raw query
        try {
            $result = $db->rawQuery('SELECT 1 as test');
            $this->assert(is_array($result) && $result[0]['test'] == 1, 'Executes raw query');
        } catch (RuntimeException $e) {
            $this->assert(false, 'Raw query failed: ' . $e->getMessage());
        }

        // Test insert
        try {
            $testData = [
                'name' => 'Test User',
                'email' => 'test1@example.com',
                'status' => 'active'
            ];
            $id = $db->insert('users', $testData);
            $this->assert($id > 0, 'Insert returns ID');
        } catch (RuntimeException $e) {
            $this->assert(false, 'Insert failed: ' . $e->getMessage());
        }

        // Test empty insert
        try {
            $db->insert('users', []);
            $this->assert(false, 'Should throw on empty insert');
        } catch (InvalidArgumentException $e) {
            $this->assert(true, 'Throws on empty insert');
        }

        // Test pool stats
        $stats = $db->getPoolStats();
        $this->assert(is_array($stats), 'Returns pool stats');
        $this->assert(isset($stats['active_connections']), 'Stats contain active connections');
    }

    private function testTransactions(): void
    {
        echo "\n=== Testing Transactions ===\n";

        $db = new DatabaseLayer($this->config, 2);

        // Test successful transaction
        try {
            $db->beginTransaction();
            $this->assert(true, 'Starts transaction');

            $id = $db->insert('users', [
                'name' => 'Transaction Test',
                'email' => 'transaction1@test.com',
                'status' => 'active'
            ]);

            $db->commit();
            $this->assert($id > 0, 'Commits transaction');
        } catch (RuntimeException $e) {
            $this->assert(false, 'Transaction failed: ' . $e->getMessage());
        }

        // Test nested transaction prevention
        try {
            $db->beginTransaction();
            $db->beginTransaction();
            $this->assert(false, 'Should prevent nested transactions');
        } catch (RuntimeException $e) {
            $db->rollback();
            $this->assert(true, 'Prevents nested transactions');
        }

        // Test rollback
        try {
            $db->beginTransaction();
            $db->insert('users', [
                'name' => 'Rollback Test',
                'email' => 'rollback@test.com',
                'status' => 'active'
            ]);
            $db->rollback();
            $this->assert(true, 'Rolls back transaction');
        } catch (RuntimeException $e) {
            $this->assert(false, 'Rollback failed: ' . $e->getMessage());
        }

        // Test transaction methods outside transaction
        try {
            $db->commit();
            $this->assert(false, 'Should prevent commit outside transaction');
        } catch (RuntimeException $e) {
            $this->assert(true, 'Prevents commit outside transaction');
        }

        try {
            $db->rollback();
            $this->assert(false, 'Should prevent rollback outside transaction');
        } catch (RuntimeException $e) {
            $this->assert(true, 'Prevents rollback outside transaction');
        }
    }
}
// Run the tests
$tester = new DatabaseTest();
$tester->runAllTests();
