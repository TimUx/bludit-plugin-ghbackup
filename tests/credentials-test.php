<?php

/**
 * Checks that the plugin's own credentials never become part of a backup.
 * Uses dummy tokens and a temporary directory, no Bludit and no network needed.
 *
 * Run: php tests/credentials-test.php
 */

// Minimal stand-in for the parts of Bludit's Plugin class used by collectFiles().
abstract class Plugin
{
    public $directoryName;
    public $db = [];
    public $dbFields = [];

    public function __construct($directoryName)
    {
        $this->directoryName = $directoryName;
        $this->init();
        $this->db = $this->dbFields;
    }

    public function getValue($field)
    {
        return $this->db[$field] ?? $this->dbFields[$field];
    }

    public function directoryName()
    {
        return $this->directoryName;
    }
}

function writeFile($path, $content)
{
    if (!is_dir(dirname($path))) {
        mkdir(dirname($path), 0700, true);
    }
    file_put_contents($path, $content);
}

$root = sys_get_temp_dir() . '/ghbackup-test-' . bin2hex(random_bytes(6)) . '/';
define('PATH_CONTENT', $root . 'bl-content/');
define('PATH_PLUGINS', $root . 'bl-plugins/');
define('PATH_THEMES', $root . 'bl-themes/');

register_shutdown_function(function () use ($root) {
    if (!is_dir($root)) {
        return;
    }
    $items = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($items as $item) {
        $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
    }
    rmdir($root);
});

require __DIR__ . '/../ghbackup/plugin.php';

$secrets = ['DUMMY-GITHUB-TOKEN', 'DUMMY-SCHEDULER-TOKEN'];
$failures = [];

// The plugin directory can be renamed, Bludit then uses that name for the database.
foreach (['ghbackup', 'my-backup'] as $directory) {
    $database = PATH_CONTENT . 'databases/plugins/' . $directory . '/';
    writeFile($database . 'db.php', json_encode(['token' => $secrets[0], 'schedulerToken' => $secrets[1]]));
    writeFile($database . 'db.php.bak', $secrets[0]);

    // These files must stay in the backup.
    $expected = [
        'bl-content/databases/plugins/' . $directory . '-other/db.php',
        'bl-content/databases/plugins/about/db.php',
        'bl-content/databases/site.php',
        'bl-content/pages/' . $directory . '/index.txt',
        'bl-plugins/' . $directory . '/plugin.php',
        'bl-themes/alternative/index.php'
    ];
    foreach ($expected as $path) {
        writeFile($root . $path, 'harmless');
    }

    $plugin = new pluginGhbackup($directory);
    $collect = new ReflectionMethod($plugin, 'collectFiles');
    if (PHP_VERSION_ID < 80100) {
        $collect->setAccessible(true);
    }

    $paths = [];
    foreach ($collect->invoke($plugin) as $file) {
        $paths[] = $file['path'];
        foreach ($secrets as $secret) {
            if (strpos(file_get_contents($file['source']), $secret) !== false) {
                $failures[] = $directory . ': credential found in ' . $file['path'];
            }
        }
    }
    foreach ($expected as $path) {
        if (!in_array('bludit-backup/' . $path, $paths, true)) {
            $failures[] = $directory . ': missing from backup: ' . $path;
        }
    }

    // Keep the runs independent of each other.
    unlink($database . 'db.php');
    unlink($database . 'db.php.bak');
}

if ($failures) {
    fwrite(STDERR, "FAILED\n" . implode("\n", $failures) . "\n");
    exit(1);
}
echo "OK\n";
