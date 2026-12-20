<?php

declare(strict_types=1);

namespace Hostorio\Database;

use Hostorio\Core\Config;

/**
 * READ-ONLY connector for a Laravel-based frontend's database (e.g. a site
 * migrated off WordPress). Laravel ships with no table prefix by default, so
 * unlike WordPressDatabase this does not resolve a prefix — `table()` just
 * passes the name through, kept for symmetry with the other connectors and
 * in case a customer's app does use one.
 */
final class LaravelDatabase extends Connection
{
    private static ?self $instance = null;

    protected bool $readOnly = true;

    protected string $label = 'Laravel';

    private string $tablePrefix = '';

    public static function instance(): self
    {
        if (self::$instance === null) {
            /** @var array{host:string,port:int,name:string,user:string,pass:string,charset:string,table_prefix?:string} $config */
            $config = Config::get('database.laravel', []);

            self::$instance = new self($config);
            self::$instance->tablePrefix = (string) ($config['table_prefix'] ?? '');
        }

        return self::$instance;
    }

    public function table(string $name): string
    {
        return $this->tablePrefix . $name;
    }

    /**
     * Verify the connection points at something that actually looks like the
     * expected Laravel app, so a mis-typed database name fails loudly at
     * setup rather than silently returning an empty knowledge base later.
     */
    public function looksLikeLaravel(): bool
    {
        if (!$this->isConfigured()) {
            return false;
        }

        try {
            $row = $this->selectOne(
                'SELECT COUNT(*) AS c FROM information_schema.tables
                 WHERE table_schema = :schema AND table_name IN (:products, :migrations)',
                [
                    'schema'     => $this->config['name'],
                    'products'   => $this->table('products'),
                    'migrations' => $this->table('migrations'),
                ]
            );

            return (int) ($row['c'] ?? 0) === 2;
        } catch (\Throwable) {
            return false;
        }
    }

    public static function reset(): void
    {
        self::$instance = null;
    }
}
