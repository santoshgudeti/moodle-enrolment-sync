<?php

declare(strict_types=1);

namespace EnrolmentSync\Database;

final readonly class Config
{
    public function __construct(
        public string $host,
        public int $port,
        public string $name,
        public string $user,
        public string $password,
        public string $sslmode = '',
    ) {
    }

    public static function fromEnv(): self
    {
        $host = self::env('DB_HOST', 'db');
        $portRaw = self::env('DB_PORT', '5432');
        $name = self::env('DB_NAME', 'sync');
        $user = self::env('DB_USER', 'sync');
        $password = self::env('DB_PASSWORD', 'sync');
        $sslmode = self::env('DB_SSLMODE', '');

        $port = filter_var($portRaw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]]);
        if ($port === false) {
            throw new \InvalidArgumentException("Invalid DB_PORT value: {$portRaw}");
        }

        return new self(
            host: $host,
            port: $port,
            name: $name,
            user: $user,
            password: $password,
            sslmode: $sslmode,
        );
    }

    public function dsn(): string
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s',
            $this->host,
            $this->port,
            $this->name,
        );

        if ($this->sslmode !== '') {
            $dsn .= ';sslmode=' . $this->sslmode;
        }

        return $dsn;
    }

    private static function env(string $key, string $default): string
    {
        $value = getenv($key);
        if ($value === false || $value === '') {
            return $default;
        }
        return $value;
    }
}
