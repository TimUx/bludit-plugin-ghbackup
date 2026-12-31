<?php

/**
 * Runs the plugin with the real classes of Bludit against a local fake of the
 * GitHub API. Uses dummy tokens and a temporary directory, no network needed.
 *
 * Run: BLUDIT_PATH=/path/to/bludit php tests/bludit-test.php
 */

error_reporting(E_ALL);
$isRequest = getenv('GHBACKUP_TEST_ROOT') !== false; // Child process, see request()
$root = $isRequest ? getenv('GHBACKUP_TEST_ROOT') : sys_get_temp_dir() . '/ghbackup-bludit-' . bin2hex(random_bytes(6)) . '/';
$kernel = rtrim((string)getenv('BLUDIT_PATH'), '/') . '/bl-kernel/';
if (!is_file($kernel . 'abstract/plugin.class.php')) {
    fwrite(STDERR, "Set BLUDIT_PATH to a Bludit checkout.\n");
    exit(2);
}

foreach ([
    'BLUDIT' => true, 'DS' => '/', 'DEBUG_MODE' => false, 'CHARSET' => 'UTF-8', 'DIR_PERMISSIONS' => 0755,
    'LOG_SEP' => ' | ', 'LOG_TYPE_INFO' => '[INFO]', 'LOG_TYPE_WARN' => '[WARN]', 'LOG_TYPE_ERROR' => '[ERROR]',
    'DEBUG_TYPE' => 'INFO', 'DEBUG_FILE' => $root . 'debug.txt', 'DOMAIN_BASE' => 'https://example.test/',
    'PATH_CONTENT' => $root . 'bl-content/', 'PATH_PLUGINS' => $root . 'bl-plugins/', 'PATH_THEMES' => $root . 'bl-themes/',
    'PATH_PLUGINS_DATABASES' => $root . 'bl-content/databases/plugins/', 'PATH_WORKSPACES' => $root . 'bl-content/workspaces/'
] as $name => $value) {
    define($name, $value);
}
foreach (['abstract/dbjson', 'abstract/plugin', 'helpers/sanitize', 'helpers/log', 'helpers/filesystem'] as $file) {
    require $kernel . $file . '.class.php';
}

if ($isRequest) {
    // One public page request, optionally to the HTTP scheduler.
    register_shutdown_function(function () {
        fwrite(STDERR, (string)http_response_code());
    });
    http_response_code(200);
    if (getenv('GHBACKUP_TEST_TOKEN') !== false) {
        $_GET['ghbackup_scheduler'] = '1';
        $_SERVER['HTTP_X_GHBACKUP_TOKEN'] = getenv('GHBACKUP_TEST_TOKEN');
    }
    require PATH_PLUGINS . 'ghbackup/plugin.php';
    (new pluginGhbackup())->beforeSiteLoad();
    exit;
}

function start($command, array $environment, array $descriptors, &$pipes = null)
{
    return proc_open('exec ' . $command, $descriptors, $pipes, null, $environment + getenv());
}

// Returns [HTTP status, decoded JSON or null, raw output].
function request($token = null)
{
    global $root;
    $environment = ['GHBACKUP_TEST_ROOT' => $root] + ($token !== null ? ['GHBACKUP_TEST_TOKEN' => $token] : []);
    $process = start(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__), $environment, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    $status = stream_get_contents($pipes[2]);
    proc_close($process);
    return [(int)$status, json_decode($output, true), $output];
}

function check($label, $condition)
{
    global $failures;
    echo ($condition ? 'ok   ' : 'FAIL ') . $label . "\n";
    $failures += $condition ? 0 : 1;
}

// A new instance reads the database again, like the next page request does.
function value($field)
{
    return (new pluginGhbackup())->getValue($field);
}

function status()
{
    return (string)@file_get_contents(PATH_WORKSPACES . 'ghbackup/status.txt');
}

function submit(array $fields)
{
    global $form;
    $_POST = $fields + $form;
    return (new pluginGhbackup())->post();
}

function call($plugin, $method, ...$arguments)
{
    $reflection = new ReflectionMethod($plugin, $method);
    if (PHP_VERSION_ID < 80100) {
        $reflection->setAccessible(true);
    }
    return $reflection->invoke($plugin, ...$arguments);
}

function setLast($lastBackup, $lastAttempt = 0)
{
    $plugin = new pluginGhbackup();
    $plugin->setField('lastBackup', $lastBackup);
    $plugin->setField('lastAttempt', $lastAttempt);
}

$failures = 0;
$fake = $root . 'github/';
foreach ([$fake, PATH_PLUGINS_DATABASES, PATH_PLUGINS . 'ghbackup', PATH_THEMES . 'alternative', PATH_CONTENT . 'pages/about'] as $directory) {
    mkdir($directory, 0700, true);
}
file_put_contents(PATH_CONTENT . 'pages/about/index.txt', 'About');

$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr(stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);

// The copy under test differs from the plugin only in the API address.
$source = file_get_contents(__DIR__ . '/../ghbackup/plugin.php');
$source = str_replace('https://api.github.com/', 'http://127.0.0.1:' . $port . '/', $source, $replaced);
if ($replaced !== 1) {
    fwrite(STDERR, "Expected exactly one API address in plugin.php.\n");
    exit(2);
}
file_put_contents(PATH_PLUGINS . 'ghbackup/plugin.php', $source);
copy(__DIR__ . '/../ghbackup/metadata.json', PATH_PLUGINS . 'ghbackup/metadata.json');

$server = start(
    escapeshellarg(PHP_BINARY) . ' -S 127.0.0.1:' . $port . ' ' . escapeshellarg(__DIR__ . '/fake-github.php'),
    ['FAKE_GITHUB_DIR' => $fake],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']]
);
register_shutdown_function(function () use ($root, &$server) {
    proc_terminate($server);
    proc_close($server);
    Filesystem::deleteRecursive($root);
});
for ($i = 0; $i < 100 && !($connection = @fsockopen('127.0.0.1', $port)); $i++) {
    usleep(50000);
}

require PATH_PLUGINS . 'ghbackup/plugin.php';
(new pluginGhbackup())->install();

$form = [
    'token' => '', 'owner' => 'owner', 'repo' => 'repo', 'branch' => 'main', 'prefix' => 'bludit-backup',
    'backupContent' => '1', 'backupPlugins' => '1', 'backupThemes' => '1',
    'autoEnabled' => '0', 'autoInterval' => '86400', 'actionsEnabled' => '0', 'actionsInterval' => '86400'
];

// Settings
submit(['token' => 'DUMMY-GITHUB-TOKEN']);
check('token is saved', value('token') === 'DUMMY-GITHUB-TOKEN');
check('saving reports success to Bludit', submit([]) === true);
check('empty token field keeps the token', value('token') === 'DUMMY-GITHUB-TOKEN');
submit(['token' => 'DUMMY-GITHUB-TOKEN-2']);
check('a new token replaces the old one', value('token') === 'DUMMY-GITHUB-TOKEN-2');

// Manual backup
$before = time();
submit(['runBackup' => '1']);
check('Backup now reports success', strpos(status(), 'Backup successful') === 0);
check('Backup now stores the time', (int)value('lastBackup') >= $before);
check('Backup now keeps and uses the token', value('token') === 'DUMMY-GITHUB-TOKEN-2'
    && file_get_contents($fake . 'auth') === 'Bearer DUMMY-GITHUB-TOKEN-2');

// A backup that started before the settings were changed must not undo the change.
$running = new pluginGhbackup();
submit(['token' => 'DUMMY-GITHUB-TOKEN-3']);
check('a running backup keeps a token saved meanwhile', call($running, 'runBackup') === true
    && value('token') === 'DUMMY-GITHUB-TOKEN-3');
setLast(0);
$waiting = new pluginGhbackup();
setLast($recent = time() - 100);
check('no second backup if another request was faster', call($waiting, 'runScheduledBackup', 86400, true) === null
    && (int)value('lastBackup') === $recent);

// Visitor scheduler
setLast(0);
request();
check('visitor scheduler does nothing while disabled', (int)value('lastBackup') === 0);
submit(['autoEnabled' => '1']);
request();
check('visitor scheduler runs a due backup', (int)value('lastBackup') >= $before);
setLast($recent = time() - 80000);
request();
check('visitor scheduler skips a backup that is not due', (int)value('lastBackup') === $recent);
touch($fake . 'fail');
setLast(0);
$result = request();
check('failed visitor backup does not break the page', $result[0] === 200 && $result[2] === '' && strpos(status(), 'Error: ') === 0);
unlink($fake . 'fail');
request();
check('visitor scheduler waits after a failure', (int)value('lastBackup') === 0);
setLast(0, time() - 3601);
request();
check('visitor scheduler retries after the delay', (int)value('lastBackup') >= $before);

// HTTP scheduler
// The value is trimmed to an empty string, proc_open() would drop an empty variable.
check('HTTP scheduler rejects an empty token while none is stored', request(' ')[0] === 401);
submit(['actionsEnabled' => '1']);
$token = value('schedulerToken');
check('scheduler token is generated and saved', strlen($token) === 43);
check('workflow does not contain the token', strpos(file_get_contents($fake . 'workflow'), $token) === false);
submit(['actionsEnabled' => '1']);
check('scheduler token stays the same', value('schedulerToken') === $token);
check('HTTP scheduler rejects a wrong token', request('wrong')[0] === 401);

setLast(0);
$result = request($token);
check('HTTP scheduler runs a due backup', $result[0] === 200 && $result[1]['ok'] === true && $result[1]['backup'] === true
    && (int)value('lastBackup') >= $before);
$result = request($token);
check('HTTP scheduler answers 200 if not due', $result[0] === 200 && $result[1]['ok'] === true && $result[1]['backup'] === false);
setLast(time() - 86400 + 120);
check('HTTP scheduler tolerates a slightly early run', request($token)[1]['backup'] === true);

$lock = fopen(PATH_WORKSPACES . 'ghbackup/backup.lock', 'c+');
flock($lock, LOCK_EX);
setLast(0);
$result = request($token);
check('HTTP scheduler answers 200 if a backup is running', $result[0] === 200 && $result[1]['backup'] === false);
fclose($lock);

touch($fake . 'fail');
setLast(0);
$result = request($token);
check('HTTP scheduler answers 500 after a failure', $result[0] === 500 && $result[1]['ok'] === false);
unlink($fake . 'fail');
check('HTTP scheduler can retry at once', request($token)[1]['backup'] === true);
submit(['actionsEnabled' => '0']);
check('HTTP scheduler answers 503 while disabled', request($token)[0] === 503);

// Neither token may ever have been uploaded, in no backup made above.
$leaks = 0;
$blobs = glob($fake . 'blob-*');
foreach ($blobs as $blob) {
    $content = file_get_contents($blob);
    $leaks += (int)(strpos($content, 'DUMMY-GITHUB-TOKEN') !== false || strpos($content, $token) !== false);
}
check('no token in any backup', count($blobs) > 0 && $leaks === 0);

echo $failures ? "FAILED: $failures\n" : "OK\n";
exit($failures ? 1 : 0);
