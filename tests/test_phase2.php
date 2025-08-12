<?php

declare(strict_types=1);

namespace DatabaseLayer\Tests;

require_once __DIR__ . '/../autoload.php';

use DatabaseLayer\Core\ConnectionPool;
use DatabaseLayer\Core\Database;
use DatabaseLayer\Core\QueryBuilder;
use DatabaseLayer\Config\DatabaseConfig;
use DatabaseLayer\Config\Environment;
use DatabaseLayer\Logging\Logger;
use DatabaseLayer\Logging\LogLevel;
use PDO;
use RuntimeException;
use InvalidArgumentException;

class ComprehensiveDatabaseTest
{
    private array $config;
    private string $testEnvPath = __DIR__ . '/test.env';
    private string $testConfigPath = __DIR__ . '/test_config.php';
    private int $testCount = 0;
    private int $passedCount = 0;
    private array $failedTests = [];

    public function __construct()
    {
        $this->setupTestEnvironment();
        $this->config = (new DatabaseConfig())->getDatabaseConfig();
    }

    public function runAllTests(): void
    {
        $this->testEnvironmentConfig();
        $this->testConnectionPool();
        $this->testQueryBuilder();
        $this->testDatabaseLayer();
        $this->testTransactions();
        $this->testLogging();

        $this->cleanup();
        $this->printResults();
    }

    private function setupTestEnvironment(): void
    {
        // Create test .env file
        file_put_contents($this->testEnvPath, implode("\n", [
            'APP_ENV=testing',
            'DB_HOST=localhost',
            'DB_DATABASE=testdb',
            'DB_USERNAME=root',
            'DB_PASSWORD=',
            'DB_PORT=3306'
        ]));

        // Create test config file
        file_put_contents($this->testConfigPath, '<?php return ' . var_export([
            'database' => [
                'host' => 'localhost',
                'database' => 'testdb',
                'username' => 'root',
                'password' => '',
                'port' => 3306
            ]
        ], true) . ';');

        // Reset environment singleton
        $this->resetEnvironmentInstance();
    }

    private function resetEnvironmentInstance(): void
    {
        $reflection = new \ReflectionClass(Environment::class);
        $instance = $reflection->getProperty('instance');
        $instance->setAccessible(true);
        $instance->setValue(null, null);
    }

    private function assert(bool $condition, string $message): void
    {
        $this->testCount++;
        if ($condition) {
            $this->passedCount++;
            echo "✓ PASS: {$message}\n";
            return;
        }

        $this->failedTests[] = $message;
        echo "✗ FAIL: {$message}\n";
        
        // Print debug info for failures
        $debug = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1];
        echo "    Failure in {$debug['file']} on line {$debug['line']}\n";
    }

    private function testEnvironmentConfig(): void
    {
        echo "\n=== Testing Environment Configuration ===\n";

        $this->resetEnvironmentInstance();
        $env = Environment::getInstance();

        $this->assert(file_exists($this->testEnvPath), 'Test .env file exists');
        $this->assert($env->get('DB_HOST') === 'localhost', 'Loads DB_HOST from .env');
        $this->assert($env->isTesting(), 'Detects testing environment');
        $this->assert($env->get('NON_EXISTENT_KEY', 'default') === 'default', 'Returns default for missing keys');
    }

    private function testConnectionPool(): void
    {
        echo "\n=== Testing ConnectionPool ===\n";

        $pool = new ConnectionPool($this->config, 2);

        // Test basic connection
        $conn1 = $pool->getConnection();
        $this->assert($conn1 instanceof PDO, 'Returns PDO connection');
        
        // Test connection reuse
        $pool->releaseConnection($conn1);
        $conn2 = $pool->getConnection();
        $this->assert($conn1 === $conn2, 'Reuses released connection');

        // Test pool limits
        $conn3 = $pool->getConnection(); // Second connection
        try {
            $pool->getConnection(); // Should throw
            $this->assert(false, 'Should throw when pool exhausted');
        } catch (RuntimeException $e) {
            $this->assert(true, 'Throws when pool exhausted');
        }

        // Cleanup
        $pool->releaseConnection($conn2);
        $pool->releaseConnection($conn3);
    }

    private function testQueryBuilder(): void
    {
        echo "\n=== Testing QueryBuilder ===\n";

        $qb = new QueryBuilder();
        $qb->table('users')
           ->select(['id', 'name'])
           ->where('status', '=', 'active')
           ->orderBy('created_at', 'DESC');

        $sql = $qb->toSql();
        
        $this->assert(strpos($sql['sql'], 'SELECT `id`, `name` FROM `users`') !== false, 
            'Generates valid SQL');
        $this->assert(isset($sql['bindings'][':status']) && $sql['bindings'][':status'] === 'active', 
            'Includes correct query bindings');

        // Test invalid table name
        try {
            $qb->table('users; DROP TABLE users;--');
            $this->assert(false, 'Should reject invalid table names');
        } catch (InvalidArgumentException $e) {
            $this->assert(true, 'Rejects invalid table names');
        }
    }

    private function testDatabaseLayer(): void
    {
        echo "\n=== Testing Database Layer ===\n";

        $db = new Database($this->config, 2);
        $db->beginTransaction();

        try {
            // Setup test table
            $db->rawQuery('CREATE TABLE IF NOT EXISTS test_users (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(100) NOT NULL,
                email VARCHAR(255) UNIQUE NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            )');

            // Test insert
            $testEmail = 'test_' . uniqid() . '@example.com';
            $id = $db->insert('test_users', [
                'name' => 'Test User',
                'email' => $testEmail
            ]);
            $this->assert($id > 0, 'Insert returns ID');

            // Test query
            $result = $db->rawQuery('SELECT * FROM test_users WHERE id = ?', [$id]);
            $this->assert(count($result) === 1, 'Returns correct number of rows');
            $this->assert($result[0]['email'] === $testEmail, 'Returns correct data');

            // Test duplicate key
            try {
                $db->insert('test_users', [
                    'name' => 'Duplicate',
                    'email' => $testEmail
                ]);
                $this->assert(false, 'Should throw on duplicate key');
            } catch (RuntimeException $e) {
                $this->assert(true, 'Throws on duplicate key');
            }

            $db->rollback();
        } catch (\Exception $e) {
            $db->rollback();
            throw $e;
        }
    }

    private function testTransactions(): void
    {
        echo "\n=== Testing Transactions ===\n";

        $db = new Database($this->config, 2);

        // Test successful transaction
        $db->beginTransaction();
        try {
            $id = $db->insert('test_users', [
                'name' => 'Transaction Test',
                'email' => 'transaction_' . uniqid() . '@test.com'
            ]);
            $db->commit();
            $this->assert($id > 0, 'Commits transaction successfully');
        } catch (\Exception $e) {
            $db->rollback();
            throw $e;
        }

        // Test rollback
        $db->beginTransaction();
        $initialCount = count($db->rawQuery('SELECT * FROM test_users'));
        $db->insert('test_users', [
            'name' => 'Rollback Test',
            'email' => 'rollback_' . uniqid() . '@test.com'
        ]);
        $db->rollback();
        
        $finalCount = count($db->rawQuery('SELECT * FROM test_users'));
        $this->assert($initialCount === $finalCount, 'Rollback reverts changes');
    }

    private function testLogging(): void
    {
        echo "\n=== Testing Logging ===\n";

        $logger = Logger::getInstance();
        $logger->setMinLevel(LogLevel::DEBUG);

        // Test log file creation
        $logMessage = 'Test log message ' . uniqid();
        $logger->info($logMessage);
        
        $logFile = $this->getLatestLogFile();
        $this->assert(file_exists($logFile), 'Creates log file');
        
        $logContents = file_get_contents($logFile);
        $this->assert(strpos($logContents, $logMessage) !== false, 'Writes messages to log');
    }

    private function getLatestLogFile(): string
    {
        $logDir = __DIR__ . '/../logs';
        $files = glob("$logDir/*.log");
        rsort($files);
        return $files[0] ?? '';
    }

    private function cleanup(): void
    {
        // Clean up test database
        $db = new Database($this->config, 2);
        $db->rawQuery('DROP TABLE IF EXISTS test_users');

        // Remove test files
        if (file_exists($this->testEnvPath)) {
            unlink($this->testEnvPath);
        }
        if (file_exists($this->testConfigPath)) {
            unlink($this->testConfigPath);
        }
    }

    private function printResults(): void
    {
        echo "\nTest Results:\n";
        echo "=============\n";
        echo "Total Tests: {$this->testCount}\n";
        echo "Passed: {$this->passedCount}\n";
        echo "Failed: " . count($this->failedTests) . "\n";

        if (!empty($this->failedTests)) {
            echo "\nFailed Tests:\n";
            foreach ($this->failedTests as $i => $test) {
                echo ($i + 1) . ". {$test}\n";
            }
        }
    }
}

// Run the tests
try {
    $tester = new ComprehensiveDatabaseTest();
    $tester->runAllTests();
} catch (\Exception $e) {
    echo "❌ Test execution failed: " . $e->getMessage() . "\n";
    exit(1);
}