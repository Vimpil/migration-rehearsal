<?php

declare(strict_types=1);

namespace Rehearsal;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Support\Facades\Facade;

/** Asks a Laravel migration file which SQL it would run, without running it. */
final class LaravelMigration
{
    /** @return \Closure(\PDO): list<string> */
    public static function statements(string $file, string $direction = 'up'): \Closure
    {
        if (!is_file($file)) {
            throw new CannotRehearse("Cannot read $file");
        }
        if (!class_exists(Manager::class)) {
            throw new CannotRehearse('A Laravel migration needs the package illuminate/database');
        }

        return static function (\PDO $pdo) use ($file, $direction): array {
            $version = $pdo->query('SELECT VERSION()');
            $driver = $version !== false && stripos((string) $version->fetchColumn(), 'mariadb') !== false ? 'mariadb' : 'mysql';
            $name = $pdo->query('SELECT DATABASE()');

            $container = new Container();
            $manager = new Manager($container);
            $manager->addConnection(['driver' => $driver, 'database' => $name === false ? '' : (string) $name->fetchColumn(), 'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '']);
            $connection = $manager->getConnection();
            $connection->setPdo($pdo)->setReadPdo($pdo);
            $container->instance('db', $manager->getDatabaseManager());
            $container->bind('db.schema', static fn () => $connection->getSchemaBuilder());
            $before = Facade::getFacadeApplication();
            Facade::clearResolvedInstances();
            // The two facades that migrations use, Schema and DB, only need these two entries.
            Facade::setFacadeApplication($container); // @phpstan-ignore argument.type

            try {
                $migration = require $file;
                if (!is_object($migration) || !method_exists($migration, $direction)) {
                    if ($direction === 'down') {
                        return [];
                    }
                    throw new CannotRehearse("$file does not return a migration with $direction()");
                }
                $queries = $connection->pretend(static fn () => $migration->{$direction}());

                return array_values(array_map(
                    static fn (array $q): string => $connection->getQueryGrammar()->substituteBindingsIntoRawSql($q['query'], $connection->prepareBindings($q['bindings'])),
                    $queries,
                ));
            } finally {
                Facade::clearResolvedInstances();
                Facade::setFacadeApplication($before);
            }
        };
    }
}
