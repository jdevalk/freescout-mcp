<?php

namespace Modules\Mcp\Console;

use Illuminate\Support\Facades\DB;
use RuntimeException;
use Symfony\Component\Process\Process;

class BackupDatabase
{
    public function create($directory)
    {
        $connection = DB::connection();
        $driver = $connection->getDriverName();
        if ($driver === 'sqlite') {
            $destination = $directory.'/database.sqlite';
            $quoted = $connection->getPdo()->quote($destination);
            $connection->getPdo()->exec('VACUUM INTO '.$quoted);
        } elseif ($driver === 'mysql') {
            $destination = $directory.'/database.sql';
            $this->dumpMysql($connection->getConfig(), $directory, $destination);
        } else {
            throw new RuntimeException('Automatic backup supports MySQL, MariaDB and SQLite.');
        }

        if (!is_file($destination) || filesize($destination) === 0 || !chmod($destination, 0600)) {
            throw new RuntimeException('Could not verify or secure the database backup.');
        }
    }

    private function dumpMysql(array $database, $directory, $destination)
    {
        $options = [
            'host' => $database['host'] ?? '127.0.0.1',
            'port' => $database['port'] ?? 3306,
            'user' => $database['username'] ?? '',
            'password' => $database['password'] ?? '',
        ];
        if (!empty($database['unix_socket'])) {
            $options['socket'] = $database['unix_socket'];
        }

        $contents = "[client]\n";
        foreach ($options as $name => $value) {
            if (!is_scalar($value) || preg_match('/[\r\n]/', (string) $value)) {
                throw new RuntimeException('Unsupported MySQL connection option for backups.');
            }
            $contents .= $name.'="'.addcslashes((string) $value, '\\"')."\"\n";
        }

        $defaults = $directory.'/.mysql-client.cnf';
        try {
            if (file_put_contents($defaults, $contents, LOCK_EX) === false || !chmod($defaults, 0600)) {
                throw new RuntimeException('Could not prepare database backup credentials.');
            }

            $command = [
                'mysqldump', '--defaults-extra-file='.$defaults, '--single-transaction',
                '--skip-lock-tables', '--result-file='.$destination, '--', $database['database'],
            ];
            $process = new Process(implode(' ', array_map('escapeshellarg', $command)));
            $process->setTimeout(null);
            $process->run();
            if (!$process->isSuccessful()) {
                throw new RuntimeException('Database backup failed. Check mysqldump availability and permissions.');
            }
        } finally {
            if (is_file($defaults)) {
                unlink($defaults);
            }
        }
    }
}
