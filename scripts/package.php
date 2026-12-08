<?php

if ($argc < 2 || $argc > 3 || !is_dir($argv[1])) {
    fwrite(STDERR, "Usage: php Modules/Mcp/scripts/package.php <existing output directory> [owner/repository]\n");
    exit(2);
}

$root = dirname(__DIR__);
$output = realpath($argv[1]);
$repository = $argv[2] ?? null;
$manifest = json_decode(file_get_contents($root.'/module.json'), true);
if ($repository !== null) {
    if (!preg_match('#^[A-Za-z0-9][A-Za-z0-9_-]*/[A-Za-z0-9_-][A-Za-z0-9_.-]*$#D', $repository)) {
        fwrite(STDERR, "Provide the GitHub release repository as owner/repository.\n");
        exit(2);
    }

    $releaseUrl = 'https://github.com/'.$repository.'/releases/latest/download/';
    $manifest['latestVersionUrl'] = $releaseUrl.'version.txt';
    $manifest['latestVersionZipUrl'] = $releaseUrl.'freescout-mcp.zip';
}
$manifestJson = json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";

$files = [];
foreach (['Config', 'Console', 'Database', 'Http', 'Providers', 'Public', 'Resources'] as $directory) {
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$directory, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->isFile() && !$file->isLink() && in_array($file->getExtension(), ['php', 'svg'], true)) {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
}
$files = array_merge($files, ['ConversationTags.php', 'ConversationTools.php', 'ConversationWrites.php', 'OAuth.php', 'OAuthClients.php', 'LICENSE', 'README.md', 'module.json']);
sort($files, SORT_STRING);

$name = 'freescout-mcp.zip';
$zip = new ZipArchive();
if ($zip->open($output.'/'.$name, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    throw new RuntimeException('Could not create the release ZIP.');
}
foreach ($files as $file) {
    $archivePath = 'Mcp/'.$file;
    $added = $file === 'module.json'
        ? $zip->addFromString($archivePath, $manifestJson)
        : $zip->addFile($root.'/'.$file, $archivePath);
    if (!$added) {
        throw new RuntimeException('Could not package '.$file);
    }
}
if (!$zip->close()) {
    throw new RuntimeException('Could not finalize the release ZIP.');
}
file_put_contents($output.'/module.json', $manifestJson);
file_put_contents($output.'/version.txt', $manifest['version']."\n");
file_put_contents($output.'/SHA256SUMS', hash_file('sha256', $output.'/'.$name).'  '.$name."\n");
