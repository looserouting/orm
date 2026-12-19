<?php

namespace Orm\Migration;

enum SqlDialect: string
{
    case Sqlite = 'sqlite';
    case Mysql = 'mysql';

    public static function fromDsn(string $dsn): self
    {
        $driver = strtolower(strstr($dsn, ':', true) ?: $dsn);
        return match ($driver) {
            'sqlite' => self::Sqlite,
            'mysql' => self::Mysql,
            default => throw new \InvalidArgumentException(
                "Unsupported database driver `{$driver}`; supported drivers: sqlite, mysql."
            ),
        };
    }
}
