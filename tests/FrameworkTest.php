<?php

declare(strict_types=1);

namespace Rehearsal\Tests;

use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ConfigurationArray;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Tools\Console\Command\MigrateCommand;
use Rehearsal\Finding;
use Rehearsal\LaravelMigration;
use Rehearsal\Rehearsal;
use Rehearsal\SqlFile;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/** Real migrations of the two frameworks, turned into SQL by the frameworks themselves. */
final class FrameworkTest extends RehearsalTestCase
{
    private const EXAMPLES = __DIR__ . '/../examples';

    /** A dump of a real database contains it. Doctrine writes a line for it into every SQL file. */
    private const DOCTRINES_OWN_TABLE = 'CREATE TABLE doctrine_migration_versions
        (version VARCHAR(191) NOT NULL PRIMARY KEY, executed_at DATETIME NULL, execution_time INT NULL);';

    public function testRehearsesALaravelMigration(): void
    {
        $file = self::EXAMPLES . '/laravel/2026_12_01_120000_add_deposit_to_tools.php';
        $report = (new Rehearsal($this->server, 600))->run(
            SqlFile::read(self::EXAMPLES . '/tool-library/schema.sql'),
            LaravelMigration::statements($file),
            [['name' => 'new tool', 'sql' => "INSERT INTO tools (label, price) VALUES ('saw', 1)"]],
            LaravelMigration::statements($file, 'down'),
        );

        $this->assertCount(3, $report->steps, $report->text());
        $this->assertFinding(Finding::BREAKS, "Field 'deposit' doesn't have a default value", $report, 1);
        $this->assertFinding(Finding::BLOCKS, 'locks all of them', $report, 3);
        // down() forgets the index.
        $this->assertCount(0, $report->of(Finding::LOSES));
        $this->assertTrue($report->wayBack);
        $this->assertFinding(Finding::NO_RETURN, 'has something new after the way back: KEY `tools_status_index`', $report);
    }

    public function testRehearsesTheSqlThatDoctrineWrites(): void
    {
        $database = 'rehearsal_doctrine';
        $this->server->db->exec("CREATE DATABASE $database");
        $directory = sys_get_temp_dir() . '/rehearsal-' . bin2hex(random_bytes(4));
        mkdir($directory);
        try {
            preg_match('/host=([^;]+)(?:;port=(\d+))?/', (string) getenv('REHEARSAL_DSN'), $m);
            $connection = DriverManager::getConnection([
                'driver' => 'pdo_mysql', 'host' => $m[1] ?? '127.0.0.1', 'port' => (int) ($m[2] ?? 3306), 'dbname' => $database,
                'user' => (string) getenv('REHEARSAL_USER'), 'password' => (string) getenv('REHEARSAL_PASSWORD'),
            ]);
            $command = new MigrateCommand(DependencyFactory::fromConnection(
                new ConfigurationArray(['migrations_paths' => ['Examples\Doctrine' => self::EXAMPLES . '/doctrine']]),
                new ExistingConnection($connection),
            ));
            $input = new ArrayInput(['--dry-run' => true, '--write-sql' => $directory], $command->getDefinition());
            $input->setInteractive(false);
            $this->assertSame(0, $command->run($input, new NullOutput()));
            $files = glob("$directory/*.sql") ?: [];
            $this->assertCount(1, $files);

            $report = $this->rehearse((string) file_get_contents($files[0]), schema: (string) file_get_contents(self::EXAMPLES . '/tool-library/schema.sql') . self::DOCTRINES_OWN_TABLE);
        } finally {
            $this->server->db->exec("DROP DATABASE $database");
            array_map(unlink(...), glob("$directory/*") ?: []);
            rmdir($directory);
        }

        $this->assertFinding(Finding::LOSES, 'members.phone: the column is gone', $report);
        $this->assertCount(0, $report->of(Finding::STOPS), $report->text());
    }
}
