<?php

declare(strict_types=1);

namespace Cms\Database;

use Cms\Foundation\Config\Config;

final readonly class DatabaseConfig
{
    public const string DEFAULT_COLLATION = 'utf8mb4_unicode_520_ci';

    public function __construct(
        public string $host,
        public int $port,
        public string $database,
        public string $username,
        #[\SensitiveParameter]
        public string $password,
        public string $prefix = 'cms_',
        public string $collation = self::DEFAULT_COLLATION,
        public ?string $socket = null,
    ) {
        if (preg_match('/^[a-z0-9_]{0,24}$/D', $prefix) !== 1) {
            throw new \InvalidArgumentException('The table prefix may contain only a-z, 0-9 and "_" (max 24 characters).');
        }
        if (preg_match('/^utf8mb4_[a-z0-9_]+$/D', $collation) !== 1) {
            throw new \InvalidArgumentException('Only utf8mb4 collations are supported.');
        }
    }

    public static function fromConfig(Config $config): self
    {
        $socket = $config->string('database.socket');

        return new self(
            host: $config->string('database.host', '127.0.0.1'),
            port: $config->int('database.port', 3306),
            database: $config->string('database.database'),
            username: $config->string('database.username'),
            password: $config->string('database.password'),
            prefix: $config->string('database.prefix', 'cms_'),
            collation: $config->string('database.collation', self::DEFAULT_COLLATION),
            socket: $socket !== '' ? $socket : null,
        );
    }

    public function isConfigured(): bool
    {
        return $this->database !== '' && $this->username !== '';
    }

    public function dsn(): string
    {
        $location = $this->socket !== null
            ? 'unix_socket=' . $this->socket
            : 'host=' . $this->host . ';port=' . $this->port;

        return 'mysql:' . $location . ';dbname=' . $this->database . ';charset=utf8mb4';
    }

    /**
     * Without the password, for diagnostics.
     *
     * @return array<string, string|int|null>
     */
    public function describe(): array
    {
        return [
            'host' => $this->socket ?? $this->host,
            'port' => $this->socket !== null ? null : $this->port,
            'database' => $this->database,
            'username' => $this->username,
            'prefix' => $this->prefix,
            'collation' => $this->collation,
        ];
    }
}
