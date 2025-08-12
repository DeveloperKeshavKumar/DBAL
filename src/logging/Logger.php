<?php

declare(strict_types=1);

namespace DatabaseLayer\Logging;

use DateTime;
use RuntimeException;

class Logger
{
    private static ?self $instance = null;
    private string $logDirectory;
    private bool $enabled = true;
    private LogLevel $minLevel = LogLevel::INFO;
    private ?LogLevel $lastLogLevel = null; // Track last log level used
    private bool $firstLogThisRun = true;

    private function __construct()
    {
        $this->logDirectory = $this->findLogDirectory();
        $this->ensureLogDirectory();

        $env = \DatabaseLayer\Config\Environment::getInstance();
        if ($env->isDevelopment()) {
            $this->minLevel = LogLevel::DEBUG;
        }
    }

    public static function getInstance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function setMinLevel(LogLevel $level): void
    {
        $this->minLevel = $level;
    }

    public function debug(string $message, array $context = []): void
    {
        $this->log(LogLevel::DEBUG, $message, $context);
    }

    public function info(string $message, array $context = []): void
    {
        $this->log(LogLevel::INFO, $message, $context);
    }

    public function notice(string $message, array $context = []): void
    {
        $this->log(LogLevel::NOTICE, $message, $context);
    }

    public function warning(string $message, array $context = []): void
    {
        $this->log(LogLevel::WARNING, $message, $context);
    }

    public function error(string $message, array $context = []): void
    {
        $this->log(LogLevel::ERROR, $message, $context);
    }

    public function critical(string $message, array $context = []): void
    {
        $this->log(LogLevel::CRITICAL, $message, $context);
    }

    public function query(string $sql, array $bindings = [], float $executionTime = 0.0): void
    {
        $this->log(LogLevel::DEBUG, 'SQL Query', [
            'sql' => $sql,
            'bindings' => $bindings,
            'execution_time' => $executionTime,
            'type' => 'query'
        ]);
    }

    public function slowQuery(string $sql, array $bindings = [], float $executionTime = 0.0): void
    {
        $this->log(LogLevel::WARNING, 'Slow Query Detected', [
            'sql' => $sql,
            'bindings' => $bindings,
            'execution_time' => $executionTime,
            'type' => 'slow_query'
        ]);
    }

    public function connection(string $action, array $context = []): void
    {
        $this->log(LogLevel::INFO, "Connection {$action}", array_merge($context, ['type' => 'connection']));
    }

    private function log(LogLevel $level, string $message, array $context = []): void
    {
        if (!$this->enabled || !$this->shouldLog($level)) {
            return;
        }

        $timestamp = (new DateTime())->format('Y-m-d H:i:s.v');
        $contextStr = !empty($context) ? ' ' . json_encode($context, JSON_UNESCAPED_SLASHES) : '';

        $separator = '';

        // If it's the first log in this PHP run and log file already exists, add bigger gap
        $filename = $this->getLogFilename();
        if ($this->firstLogThisRun && file_exists($filename)) {
            $separator .= "\n--New Session/Run Start--\n\n"; // Big gap between runs
        }

        // If log level changes from previous log, add smaller gap
        if ($this->lastLogLevel !== null && $this->lastLogLevel !== $level) {
            $separator .= "\n";
        }

        $logEntry = "{$separator}[{$timestamp}] {$level->value}: {$message}{$contextStr}\n";

        $this->lastLogLevel = $level;
        $this->firstLogThisRun = false;

        if (file_put_contents($filename, $logEntry, FILE_APPEND | LOCK_EX) === false) {
            error_log("Failed to write to log file: {$filename}");
        }
    }


    private function shouldLog(LogLevel $level): bool
    {
        $levels = [
            LogLevel::DEBUG->value => 0,
            LogLevel::INFO->value => 1,
            LogLevel::NOTICE->value => 2,
            LogLevel::WARNING->value => 3,
            LogLevel::ERROR->value => 4,
            LogLevel::CRITICAL->value => 5,
        ];

        return $levels[$level->value] >= $levels[$this->minLevel->value];
    }

    private function getLogFilename(): string
    {
        $date = date('Y-m-d');
        $filename = "database-{$date}.log";
        return $this->logDirectory . DIRECTORY_SEPARATOR . $filename;
    }

    private function findLogDirectory(): string
    {
        $paths = [
            getcwd() . '/logs',
            dirname(getcwd()) . '/logs',
            __DIR__ . '/../../logs',
            dirname(__DIR__, 2) . '/logs',
            sys_get_temp_dir() . '/database-layer-logs'
        ];

        foreach ($paths as $path) {
            if (is_dir($path) && is_writable($path)) {
                return $path;
            }

            if (!is_dir($path) && is_writable(dirname($path))) {
                return $path;
            }
        }

        return sys_get_temp_dir() . '/database-layer-logs';
    }

    private function ensureLogDirectory(): void
    {
        if (!is_dir($this->logDirectory)) {
            if (!mkdir($this->logDirectory, 0755, true)) {
                throw new RuntimeException("Cannot create log directory: {$this->logDirectory}");
            }
        }

        if (!is_writable($this->logDirectory)) {
            throw new RuntimeException("Log directory is not writable: {$this->logDirectory}");
        }
    }
}
