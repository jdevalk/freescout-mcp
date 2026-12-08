<?php

namespace Modules\Mcp\Console;

use GuzzleHttp\Client;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Symfony\Component\Process\Process;
use Throwable;
use ZipArchive;

/**
 * Checksum-gated release workflow adapted from RondoHQ's AGPL-3.0 FreeScout integration.
 */
class UpdateCommand extends Command
{
    const ASSET = 'freescout-mcp.zip';
    const MAX_ARCHIVE_BYTES = 10485760;

    protected $signature = 'mcp:update {--release=} {--sha256=} {--archive= : Use a local release ZIP} {--check} {--install}';
    protected $description = 'Check or install an exact checksum-approved FreeScout MCP release';

    public function handle()
    {
        $release = (string) $this->option('release');
        $checksum = strtolower((string) $this->option('sha256'));
        if (!preg_match('/^v[0-9]+\.[0-9]+\.[0-9]+$/D', $release) || !preg_match('/^[a-f0-9]{64}$/D', $checksum)
            || $this->option('check') === $this->option('install')) {
            $this->error('Provide --release=vX.Y.Z, --sha256=<64 hex characters>, and exactly one of --check or --install.');
            return 2;
        }

        $root = storage_path('app/mcp-updates');
        File::makeDirectory($root, 0700, true, true);
        $lock = fopen($root.'/update.lock', 'c');
        if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) {
            $this->error('Could not acquire the MCP update lock.');
            return 1;
        }

        $work = $root.'/'.bin2hex(random_bytes(12));
        File::makeDirectory($work, 0700);
        try {
            $archive = $this->fetch($release, $work);
            if (!hash_equals($checksum, hash_file('sha256', $archive))) {
                throw new RuntimeException('Release checksum mismatch.');
            }

            $version = substr($release, 1);
            $this->unpack($archive, $version, $work);
            $this->info('Preflight passed for '.$release.'.');
            if ($this->option('install')) {
                $this->installRelease($work.'/Mcp', $version, $root);
            }

            return 0;
        } catch (Throwable $exception) {
            $this->error('Update failed: '.$exception->getMessage());
            return 1;
        } finally {
            File::deleteDirectory($work);
            fclose($lock);
        }
    }

    private function fetch($release, $work)
    {
        $archive = $work.'/'.self::ASSET;
        $local = $this->option('archive');
        if ($local) {
            if (!is_file($local) || filesize($local) > self::MAX_ARCHIVE_BYTES || !copy($local, $archive)) {
                throw new RuntimeException('Could not copy the local release archive.');
            }
            return $archive;
        }

        $repository = config('mcp.release_repository');
        if (!is_string($repository) || !preg_match('#^[A-Za-z0-9_-]+/[A-Za-z0-9_.-]+$#D', $repository)) {
            throw new RuntimeException('Configure FREESCOUT_MCP_RELEASE_REPOSITORY or provide --archive.');
        }

        $response = (new Client())->request('GET', 'https://github.com/'.$repository.'/releases/download/'.$release.'/'.self::ASSET, [
            'allow_redirects' => ['max' => 3, 'protocols' => ['https']],
            'timeout' => 30,
            'connect_timeout' => 5,
            'http_errors' => false,
            'sink' => $archive,
            'progress' => function ($total, $downloaded) {
                if ($total > self::MAX_ARCHIVE_BYTES || $downloaded > self::MAX_ARCHIVE_BYTES) {
                    throw new RuntimeException('Release archive exceeds the download limit.');
                }
            },
        ]);
        if ($response->getStatusCode() !== 200 || !is_file($archive) || filesize($archive) > self::MAX_ARCHIVE_BYTES) {
            throw new RuntimeException('Could not download the release archive.');
        }

        return $archive;
    }

    private function unpack($archive, $version, $work)
    {
        $zip = new ZipArchive();
        if ($zip->open($archive) !== true) {
            throw new RuntimeException('Invalid release ZIP.');
        }

        try {
            $entries = [];
            $size = 0;
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $entry = $zip->statIndex($index);
                $name = $entry['name'];
                $size += $entry['size'];
                $zip->getExternalAttributesIndex($index, $system, $attributes);
                $type = ($attributes >> 16) & 0170000;
                if (!preg_match('#^Mcp/(?:[A-Za-z0-9_-][A-Za-z0-9_.-]*(?:/|$))*$#D', $name)
                    || isset($entries[$name]) || !in_array($type, [0, 0040000, 0100000], true)
                    || $size > self::MAX_ARCHIVE_BYTES) {
                    throw new RuntimeException('Invalid release archive layout.');
                }
                $entries[$name] = true;
            }

            $manifest = json_decode($zip->getFromName('Mcp/module.json') ?: '', true);
            if (($manifest['alias'] ?? null) !== 'mcp' || !in_array($manifest['name'] ?? null, ['Mcp', 'MCP'], true)
                || ($manifest['version'] ?? null) !== $version
                || !isset($entries['Mcp/Providers/McpServiceProvider.php'])) {
                throw new RuntimeException('Release manifest or version mismatch.');
            }
            if (!$zip->extractTo($work)) {
                throw new RuntimeException('Could not stage the release archive.');
            }
        } finally {
            $zip->close();
        }
    }

    private function installRelease($source, $version, $root)
    {
        $modules = app('modules')->getPath();
        $current = $modules.'/Mcp';
        $suffix = bin2hex(random_bytes(8));
        $staged = $modules.'/.mcp-next-'.$suffix;
        $previous = $modules.'/.mcp-previous-'.$suffix;
        $backup = $root.'/backup-'.gmdate('Ymd-His').'-'.$suffix;

        if (!is_dir($current) || is_link($current) || is_dir($current.'/.git') || is_file($current.'/.git')) {
            throw new RuntimeException('Install updates into a deployed module directory.');
        }
        $installed = json_decode(file_get_contents($current.'/module.json'), true);
        if (empty($installed['version']) || !version_compare($version, $installed['version'], '>')) {
            throw new RuntimeException('The approved release must be newer than the installed version.');
        }

        File::makeDirectory($backup, 0700);
        try {
            if (!File::copyDirectory($source, $staged) || !File::copyDirectory($current, $backup.'/Mcp')) {
                throw new RuntimeException('Could not stage the release or back up the module.');
            }
            app(BackupDatabase::class)->create($backup);
            if (!rename($current, $previous)) {
                throw new RuntimeException('Could not set aside the installed module.');
            }
            try {
                if (!rename($staged, $current)) {
                    throw new RuntimeException('Could not activate the staged files.');
                }
                $this->artisan(['cache:clear']);
                $this->artisan(['route:clear']);
                $this->artisan(['module:migrate', 'Mcp', '--force']);
                $active = json_decode(file_get_contents($current.'/module.json'), true);
                if (($active['version'] ?? null) !== $version) {
                    throw new RuntimeException('Installed version mismatch.');
                }
            } catch (Throwable $exception) {
                if (is_dir($current)) {
                    File::deleteDirectory($current);
                }
                if (!rename($previous, $current)) {
                    throw new RuntimeException('Could not restore the module directory. Backup: '.$backup, 0, $exception);
                }
                throw new RuntimeException($exception->getMessage().' Restored module files. If a migration partially applied, review the database backup at '.$backup, 0, $exception);
            }

            File::deleteDirectory($previous);
            $this->info('Installed FreeScout MCP '.$version.'. Previous files: '.$backup);
        } finally {
            File::deleteDirectory($staged);
        }
    }

    private function artisan(array $arguments)
    {
        $command = array_merge([PHP_BINARY, base_path('artisan')], $arguments, ['--no-interaction']);
        $process = new Process(implode(' ', array_map('escapeshellarg', $command)), base_path());
        $process->setTimeout(120);
        $process->run();
        if (!$process->isSuccessful()) {
            throw new RuntimeException('FreeScout command failed: '.$arguments[0].'. '.$process->getOutput().$process->getErrorOutput());
        }
    }
}
