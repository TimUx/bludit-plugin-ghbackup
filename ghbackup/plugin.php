<?php

/**
 * GitHub Backup for Bludit
 *
 * Creates a complete, versioned Git tree from selected Bludit directories and
 * pushes it to GitHub using the Git Data REST API. No git binary or SSH is used.
 */
class pluginGhbackup extends Plugin
{
    private const API_VERSION = '2022-11-28';
    private const USER_AGENT = 'Bludit-GitHub-Backup/0.2.3';
    private const MAX_FILE_BYTES = 52428800; // 50 MiB
    private const RETRY_DELAY = 3600; // Seconds between failed visitor-triggered attempts

    public function init()
    {
        $this->dbFields = [
            'token' => '',
            'owner' => '',
            'repo' => '',
            'branch' => 'main',
            'prefix' => 'bludit-backup',
            'backupContent' => true,
            'backupPlugins' => true,
            'backupThemes' => true,
            'autoEnabled' => false,
            'autoInterval' => 86400,
            'lastBackup' => 0,
            'lastAttempt' => 0,
            'lastError' => '',
            'actionsEnabled' => false,
            'actionsInterval' => 86400,
            'schedulerToken' => ''
        ];
    }

    public function form()
    {
        $status = $this->getStatus();
        $lastBackup = (int)$this->getValue('lastBackup');

        $html = '<div>';
        $html .= '<p><strong>GitHub Backup</strong></p>';
        $html .= '<p class="tip">Creates one Git commit containing the selected Bludit files. The server does not need Git, SSH or shell access.</p>';
        $html .= '</div>';

        $html .= '<div>';
        $html .= '<label>GitHub Fine-grained Personal Access Token</label>';
        $html .= '<input name="token" type="password" value="" placeholder="' . ($this->getValue('token') ? 'Token already saved — leave empty to keep it' : 'github_pat_...') . '">';
        $html .= '<span class="tip">Use a token restricted to this repository with <strong>Contents: Read and write</strong>.</span>';
        $html .= '</div>';

        $html .= '<div>';
        $html .= '<label>Repository Owner</label>';
        $html .= '<input name="owner" type="text" value="' . htmlspecialchars($this->getValue('owner'), ENT_QUOTES, 'UTF-8') . '" placeholder="TimUx">';
        $html .= '</div>';

        $html .= '<div>';
        $html .= '<label>Repository</label>';
        $html .= '<input name="repo" type="text" value="' . htmlspecialchars($this->getValue('repo'), ENT_QUOTES, 'UTF-8') . '" placeholder="bludit-backup">';
        $html .= '</div>';

        $html .= '<div>';
        $html .= '<label>Branch</label>';
        $html .= '<input name="branch" type="text" value="' . htmlspecialchars($this->getValue('branch'), ENT_QUOTES, 'UTF-8') . '" placeholder="main">';
        $html .= '</div>';

        $html .= '<div>';
        $html .= '<label>Backup path prefix</label>';
        $html .= '<input name="prefix" type="text" value="' . htmlspecialchars($this->getValue('prefix'), ENT_QUOTES, 'UTF-8') . '" placeholder="bludit-backup">';
        $html .= '<span class="tip">The selected directories are stored below this path.</span>';
        $html .= '</div>';

        $html .= '<div style="margin-top:1.5em;padding-top:1em;border-top:1px solid #eee">';
        $html .= '<label>Backup contents</label>';
        $html .= '<label><input type="hidden" name="backupContent" value="0"><input name="backupContent" type="checkbox" value="1" ' . ($this->getValue('backupContent') ? 'checked' : '') . '> bl-content</label>';
        $html .= '<label><input type="hidden" name="backupPlugins" value="0"><input name="backupPlugins" type="checkbox" value="1" ' . ($this->getValue('backupPlugins') ? 'checked' : '') . '> bl-plugins</label>';
        $html .= '<label><input type="hidden" name="backupThemes" value="0"><input name="backupThemes" type="checkbox" value="1" ' . ($this->getValue('backupThemes') ? 'checked' : '') . '> bl-themes</label>';
        $html .= '</div>';

        $html .= '<div style="margin-top:1.5em;padding-top:1em;border-top:1px solid #eee">';
        $html .= '<label>Automatic backup check</label>';
        $html .= '<label><input type="hidden" name="autoEnabled" value="0"><input name="autoEnabled" type="checkbox" value="1" ' . ($this->getValue('autoEnabled') ? 'checked' : '') . '> Enable</label>';
        $html .= '<select name="autoInterval">';
        foreach ([3600 => 'Every hour', 21600 => 'Every 6 hours', 43200 => 'Every 12 hours', 86400 => 'Daily', 604800 => 'Weekly'] as $seconds => $label) {
            $selected = ((int)$this->getValue('autoInterval') === $seconds) ? ' selected' : '';
            $html .= '<option value="' . $seconds . '"' . $selected . '>' . $label . '</option>';
        }
        $html .= '</select>';
        $html .= '<span class="tip">No cron required: a normal public page visit triggers the backup once the interval has elapsed. The first visitor after the due time starts it.</span>';
        $html .= '</div>';

        $html .= '<div style="margin-top:1.5em;padding-top:1em;border-top:1px solid #eee">';
        $html .= '<label>GitHub Actions scheduler</label>';
        $html .= '<label><input type="hidden" name="actionsEnabled" value="0"><input name="actionsEnabled" type="checkbox" value="1" ' . ($this->getValue('actionsEnabled') ? 'checked' : '') . '> Enable GitHub Actions</label>';
        $html .= '<select name="actionsInterval">';
        foreach ([3600 => 'Every hour', 21600 => 'Every 6 hours', 43200 => 'Every 12 hours', 86400 => 'Daily', 604800 => 'Weekly'] as $seconds => $label) {
            $selected = ((int)$this->getValue('actionsInterval') === $seconds) ? ' selected' : '';
            $html .= '<option value="' . $seconds . '"' . $selected . '>' . $label . '</option>';
        }
        $html .= '</select>';
        $html .= '<span class="tip">Creates or updates the GitHub Actions workflow on the repository default branch. The backup itself uses the configured backup branch.</span>';
        $html .= '</div>';

        $html .= '<div style="margin-top:1.5em;padding:1em;border:1px solid #ddd;background:#f8f9fa">';
        $html .= '<strong>GitHub Actions / Scheduler – Token-Hilfe</strong>';
        $html .= '<p class="tip">Normales Backup: Fine-grained Personal Access Token für dieses Repository mit <strong>Contents: Read and write</strong>.</p>';
        $html .= '<p class="tip">Für GitHub Actions zusätzlich <strong>Workflows: Read and write</strong> und <strong>Secrets: Read and write</strong>. Das Plugin erzeugt das Secret <code>GHBACKUP_SCHEDULER_TOKEN</code> automatisch.</p>';
        $html .= '<p class="tip">KUMA, curl und andere HTTP-Dienste verwenden den automatisch erzeugten Scheduler-Token über den Header <code>X-GHBackup-Token</code>. Der Token wird nicht im Workflow gespeichert.</p>';
        $html .= '</div>';
        $html .= '<div style="margin-top:1.5em;padding-top:1em;border-top:1px solid #eee">';
        $html .= '<input name="testConnection" type="submit" class="btn btn-secondary" value="Test GitHub connection">';
        $html .= '<input name="runBackup" type="submit" class="btn btn-primary" value="Backup now" style="margin-left:.5em">';
        $html .= '</div>';

        if ($lastBackup > 0) {
            $html .= '<p class="tip">Last successful backup: ' . htmlspecialchars(date('Y-m-d H:i:s', $lastBackup), ENT_QUOTES, 'UTF-8') . '</p>';
        }

        if ($status !== '') {
            $isError = stripos($status, 'Error') === 0;
            $html .= '<div class="alert ' . ($isError ? 'alert-danger' : 'alert-success') . '" role="alert">' . htmlspecialchars($status, ENT_QUOTES, 'UTF-8') . '</div>';
        }

        return $html;
    }

    public function post()
    {
        // The form never shows the saved token. An empty field means "keep it",
        // so it must not reach parent::post(), which would overwrite the token.
        if (trim((string)($_POST['token'] ?? '')) === '') {
            unset($_POST['token']);
        }
        $saved = parent::post();

        if (empty($_POST['testConnection']) && empty($_POST['runBackup'])) {
            try {
                $this->syncGitHubActionsWorkflow();
            } catch (Throwable $e) {
                $this->setStatus('Error: ' . $e->getMessage());
            }
        }

        if (!empty($_POST['testConnection'])) {
            $this->testConnection();
        }

        if (!empty($_POST['runBackup'])) {
            $this->runBackup();
        }

        return $saved;
    }

    /**
     * Shared-hosting friendly scheduler. No cron is required.
     * Runs on normal public page requests, so the admin area is not required.
     */
    public function beforeSiteLoad()
    {
        if ($this->handleHttpSchedulerRequest()) {
            return;
        }
        $this->runScheduledBackup();
    }

    /**
     * Keep the admin hook as a fallback for sites without public traffic.
     */
    public function afterAdminLoad()
    {
        $this->runScheduledBackup();
    }

    private function handleHttpSchedulerRequest()
    {
        $requested = isset($_GET['ghbackup_scheduler']) || isset($_GET['ghbackup_run']);
        if (!$requested) { return false; }
        $configuredToken = trim((string)$this->getValue('schedulerToken'));
        $providedToken = isset($_SERVER['HTTP_X_GHBACKUP_TOKEN']) ? trim((string)$_SERVER['HTTP_X_GHBACKUP_TOKEN']) : '';
        if ($providedToken === '' && function_exists('getallheaders')) {
            foreach ((array)getallheaders() as $name => $value) {
                if (strcasecmp($name, 'X-GHBackup-Token') === 0) { $providedToken = trim((string)$value); break; }
            }
        }
        if ($providedToken === '' && isset($_GET['ghbackup_token'])) { $providedToken = trim((string)$_GET['ghbackup_token']); }
        if ($configuredToken === '' || $providedToken === '' || !hash_equals($configuredToken, $providedToken)) {
            $this->sendSchedulerResponse(401, ['ok' => false, 'error' => 'Unauthorized']); return true;
        }
        if (!$this->isConfigured() || !$this->getValue('actionsEnabled')) {
            $this->sendSchedulerResponse(503, ['ok' => false, 'error' => 'HTTP scheduler is not enabled or GitHub settings are incomplete']); return true;
        }
        $result = $this->runScheduledBackup((int)$this->getValue('actionsInterval'), true);
        // null means there was nothing to do, which is not an error for the caller.
        $this->sendSchedulerResponse($result === false ? 500 : 200, ['ok' => $result !== false, 'backup' => $result === true, 'timestamp' => date('c'), 'lastBackup' => (int)$this->getValue('lastBackup'), 'status' => $this->getStatus()]);
        return true;
    }

    private function sendSchedulerResponse($status, array $payload)
    {
        if (!headers_sent()) {
            http_response_code($status);
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store, no-cache, must-revalidate');
        }
        echo json_encode($payload, JSON_UNESCAPED_SLASHES);
        exit;
    }

    /**
     * Returns true after a successful backup, false after a failed one and null
     * if there was nothing to do (not due, disabled or already running).
     *
     * $external is true for the HTTP scheduler, which sets the pace itself.
     */
    private function runScheduledBackup($interval = null, $external = false)
    {
        if ((!$external && !$this->getValue('autoEnabled')) || !$this->isConfigured()) {
            return null;
        }

        $now = time();
        $last = (int)$this->getValue('lastBackup');
        $interval = max(3600, (int)($interval !== null ? $interval : $this->getValue('autoInterval')));

        if ($external) {
            // Cron runs start with some jitter and lastBackup is the end of the
            // previous run. Without tolerance every second run would be skipped.
            $interval -= intdiv($interval, 10);
        } else {
            // Do not let every visitor wait for a new attempt after a failure.
            $lastAttempt = (int)$this->getValue('lastAttempt');
            if ($lastAttempt > $last && ($now - $lastAttempt) < self::RETRY_DELAY) {
                return null;
            }
        }

        if ($last > 0 && ($now - $last) < $interval) {
            return null;
        }

        $lockPath = $this->workspace() . 'scheduler.lock';
        $lock = @fopen($lockPath, 'c+');
        if (!$lock) {
            $this->setStatus('Error: Unable to open the lock file in the plugin workspace.');
            return false;
        }
        if (!@flock($lock, LOCK_EX | LOCK_NB)) {
            @fclose($lock);
            return null;
        }

        try {
            // Another request may have finished a backup before we got the lock.
            $this->reloadSettings();
            $last = (int)$this->getValue('lastBackup');
            if ($last > 0 && ($now - $last) < $interval) {
                return null;
            }

            $this->storeField('lastAttempt', $now);
            return $this->runBackup(true);
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
        }
    }

    private function runBackup($automatic = false)
    {
        if (!$this->isConfigured()) {
            $this->setStatus('Error: GitHub settings are incomplete.');
            return false;
        }

        $lockPath = $this->workspace() . 'backup.lock';
        $lock = @fopen($lockPath, 'c+');
        if (!$lock) {
            $this->setStatus('Error: Unable to open the lock file in the plugin workspace.');
            return false;
        }
        if (!@flock($lock, LOCK_EX | LOCK_NB)) {
            @fclose($lock);
            return null;
        }

        try {
            $files = $this->collectFiles();
            if (empty($files)) {
                throw new Exception('No files selected or found.');
            }

            $remote = $this->getBranchState();
            $baseTreeSha = $remote['tree_sha'];
            $treeEntries = [];

            foreach ($files as $file) {
                if ($file['size'] > self::MAX_FILE_BYTES) {
                    throw new Exception('File is larger than 50 MiB: ' . $file['source']);
                }

                $data = @file_get_contents($file['source']);
                if ($data === false) {
                    throw new Exception('Unable to read file: ' . $file['source']);
                }

                $blob = $this->githubRequest('POST', '/git/blobs', [
                    'content' => base64_encode($data),
                    'encoding' => 'base64'
                ]);

                if (!isset($blob['sha'])) {
                    throw new Exception('GitHub did not return a blob SHA for ' . $file['path']);
                }

                $treeEntries[] = [
                    'path' => $file['path'],
                    'mode' => '100644',
                    'type' => 'blob',
                    'sha' => $blob['sha']
                ];
            }

            // Delete files from the previous backup tree that no longer exist locally.
            $existing = $baseTreeSha ? $this->getExistingBackupPaths($baseTreeSha) : [];
            $wanted = [];
            foreach ($treeEntries as $entry) {
                $wanted[$entry['path']] = true;
            }

            foreach ($existing as $path) {
                if (!isset($wanted[$path])) {
                    $treeEntries[] = [
                        'path' => $path,
                        'mode' => '100644',
                        'type' => 'blob',
                        'sha' => null
                    ];
                }
            }

            $treePayload = ['tree' => $treeEntries];
            if ($baseTreeSha !== null) {
                $treePayload['base_tree'] = $baseTreeSha;
            }
            $tree = $this->githubRequest('POST', '/git/trees', $treePayload);

            if (!isset($tree['sha'])) {
                throw new Exception('GitHub did not return a tree SHA.');
            }

            // If the tree did not change, do not create a noisy commit.
            if ($baseTreeSha !== null && !empty($tree['sha']) && $tree['sha'] === $baseTreeSha) {
                $this->storeField('lastBackup', time());
                $this->setStatus('Backup skipped: no file changes detected.');
                return true;
            }

            $message = ($automatic ? 'chore(backup): automatic Bludit backup' : 'chore(backup): Bludit backup') . ' — ' . date('Y-m-d H:i:s');

            $commitPayload = ['message' => $message, 'tree' => $tree['sha']];
            if (!empty($remote['commit_sha'])) {
                $commitPayload['parents'] = [$remote['commit_sha']];
            }
            $commit = $this->githubRequest('POST', '/git/commits', $commitPayload);

            if (!isset($commit['sha'])) {
                throw new Exception('GitHub did not return a commit SHA.');
            }

            if (empty($remote['commit_sha'])) {
                $this->githubRequest('POST', '/git/refs', [
                    'ref' => 'refs/heads/' . $this->getValue('branch'),
                    'sha' => $commit['sha']
                ]);
            } else {
                $this->githubRequest('PATCH', '/git/refs/heads/' . rawurlencode($this->getValue('branch')), [
                    'sha' => $commit['sha'],
                    'force' => false
                ]);
            }

            $this->storeField('lastBackup', time());
            $this->setStatus('Backup successful: ' . count($files) . ' files committed as ' . substr($commit['sha'], 0, 12) . '.');

            return true;
        } catch (Throwable $e) {
            $this->setStatus('Error: ' . $e->getMessage());
            return false;
        } finally {
            @flock($lock, LOCK_UN);
            @fclose($lock);
            @unlink($lockPath);
        }
    }

    private function testConnection()
    {
        try {
            $result = $this->githubRequest('GET', '');
            if (isset($result['full_name'])) {
                $this->setStatus('GitHub connection successful: ' . $result['full_name']);
            } else {
                $this->setStatus('GitHub connection successful.');
            }
        } catch (Throwable $e) {
            $this->setStatus('Error: ' . $e->getMessage());
        }
    }

    private function getBranchState()
    {
        $branch = $this->getValue('branch');

        try {
            $ref = $this->githubRequest('GET', '/git/ref/heads/' . rawurlencode($branch));
        } catch (Exception $e) {
            if (strpos($e->getMessage(), 'GitHub API (404)') === false) {
                throw $e;
            }

            // A missing ref can mean either an empty repository or a typo in
            // the configured branch. Only treat it as empty when no branches
            // exist at all.
            $branches = $this->githubRequest('GET', '/branches?per_page=1');
            if (!empty($branches)) {
                throw new Exception('Branch not found: ' . $branch);
            }

            return ['commit_sha' => null, 'tree_sha' => null];
        }

        if (!isset($ref['object']['sha'])) {
            throw new Exception('Branch not found: ' . $branch);
        }

        $commitSha = $ref['object']['sha'];
        $commit = $this->githubRequest('GET', '/git/commits/' . $commitSha);

        if (!isset($commit['tree']['sha'])) {
            throw new Exception('Unable to read branch tree.');
        }

        return ['commit_sha' => $commitSha, 'tree_sha' => $commit['tree']['sha']];
    }

    private function getExistingBackupPaths($baseTreeSha)
    {
        $prefix = $this->normalisePrefix();
        $tree = $this->githubRequest('GET', '/git/trees/' . $baseTreeSha . '?recursive=1');
        $paths = [];

        if (empty($tree['tree']) || $prefix === '') {
            return $paths;
        }

        $prefixSlash = $prefix . '/';
        foreach ($tree['tree'] as $entry) {
            if (($entry['type'] ?? '') === 'blob' && strpos($entry['path'], $prefixSlash) === 0) {
                $paths[] = $entry['path'];
            }
        }

        return $paths;
    }

    private function collectFiles()
    {
        $roots = [];

        if ($this->getValue('backupContent')) {
            $roots[] = ['name' => 'bl-content', 'path' => defined('PATH_CONTENT') ? PATH_CONTENT : dirname(BLUDIT_ROOT) . '/bl-content/'];
        }

        if ($this->getValue('backupPlugins')) {
            $roots[] = ['name' => 'bl-plugins', 'path' => defined('PATH_PLUGINS') ? PATH_PLUGINS : dirname(BLUDIT_ROOT) . '/bl-plugins/'];
        }

        if ($this->getValue('backupThemes')) {
            $roots[] = ['name' => 'bl-themes', 'path' => defined('PATH_THEMES') ? PATH_THEMES : dirname(BLUDIT_ROOT) . '/bl-themes/'];
        }

        $files = [];
        foreach ($roots as $root) {
            if (!is_dir($root['path'])) {
                continue;
            }

            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($root['path'], FilesystemIterator::SKIP_DOTS)
            );

            foreach ($iterator as $item) {
                if (!$item->isFile() || $item->isLink()) {
                    continue;
                }

                $source = $item->getPathname();
                $relative = substr($source, strlen(rtrim($root['path'], '/\\')) + 1);
                $relative = str_replace('\\', '/', $relative);

                if ($this->isExcluded($root['name'] . '/' . $relative)) {
                    continue;
                }

                $files[] = [
                    'source' => $source,
                    'path' => $this->normalisePrefix() . '/' . $root['name'] . '/' . ltrim($relative, '/'),
                    'size' => $item->getSize()
                ];
            }
        }

        return $files;
    }

    private function isExcluded($path)
    {
        $path = str_replace('\\', '/', $path);

        // The plugin's own database holds the GitHub and scheduler tokens in
        // plain text and must never be part of a backup.
        if (strpos($path, 'bl-content/databases/plugins/' . $this->directoryName() . '/') === 0) {
            return true;
        }

        $excluded = [
            '/.DS_Store',
            '/.git/',
            '/cache/',
            '/caches/',
            '/sessions/',
            '/session/',
            '/tmp/',
            '/temp/',
            '/logs/',
            '/log/'
        ];

        foreach ($excluded as $needle) {
            if ($needle[0] === '/' && substr($needle, -1) === '/') {
                if (strpos('/' . $path . '/', $needle) !== false) {
                    return true;
                }
            } elseif (substr($path, -strlen($needle)) === $needle) {
                return true;
            }
        }

        return false;
    }

    private function normalisePrefix()
    {
        $prefix = trim((string)$this->getValue('prefix'));
        $prefix = trim(str_replace('\\', '/', $prefix), '/');
        $prefix = preg_replace('#[^A-Za-z0-9._/-]+#', '-', $prefix);
        $prefix = preg_replace('#/+#', '/', $prefix);
        return $prefix !== '' ? $prefix : 'bludit-backup';
    }

    private function githubRequest($method, $endpoint, $data = null)
    {
        $token = trim((string)$this->getValue('token'));
        $owner = trim((string)$this->getValue('owner'));
        $repo = trim((string)$this->getValue('repo'));

        if ($token === '' || $owner === '' || $repo === '') {
            throw new Exception('GitHub settings are incomplete.');
        }

        $url = 'https://api.github.com/repos/' . rawurlencode($owner) . '/' . rawurlencode($repo) . $endpoint;

        $ch = curl_init($url);
        if ($ch === false) {
            throw new Exception('Unable to initialize cURL.');
        }

        $headers = [
            'Authorization: Bearer ' . $token,
            'Accept: application/vnd.github+json',
            'X-GitHub-Api-Version: ' . self::API_VERSION,
            'User-Agent: ' . self::USER_AGENT,
            'Content-Type: application/json'
        ];

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 120
        ]);

        if ($method === 'POST' || $method === 'PATCH' || $method === 'PUT') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_UNESCAPED_SLASHES));
        } elseif ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
        }

        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        if ($response === false) {
            throw new Exception('cURL: ' . ($error ?: 'unknown error'));
        }

        if ($httpCode === 204 && trim($response) === '') {
            return [];
        }

        $decoded = json_decode($response, true);
        if (!is_array($decoded)) {
            throw new Exception('GitHub returned an invalid JSON response (HTTP ' . $httpCode . ').');
        }

        if ($httpCode < 200 || $httpCode >= 300) {
            $message = isset($decoded['message']) ? $decoded['message'] : ('HTTP ' . $httpCode);
            throw new Exception('GitHub API (' . $httpCode . '): ' . $message);
        }

        return $decoded;
    }

    private function syncGitHubActionsWorkflow()
    {
        if (!$this->getValue('actionsEnabled') && trim((string)$this->getValue('schedulerToken')) === '') { return; }
        if (!function_exists('sodium_crypto_box_seal')) { throw new Exception('PHP sodium extension is required for GitHub Actions secrets.'); }
        if (!$this->isConfigured()) {
            if ($this->getValue('actionsEnabled')) { throw new Exception('GitHub settings are incomplete.'); }
            return;
        }
        $token = trim((string)$this->getValue('schedulerToken'));
        if ($token === '') {
            $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $this->storeField('schedulerToken', $token);
        }
        $this->ensureSchedulerSecret($token);
        $workflow = $this->buildActionsWorkflow((bool)$this->getValue('actionsEnabled'));
        $path = '.github/workflows/bludit-ghbackup.yml';
        $branch = $this->getDefaultBranch();
        try {
            $existing = $this->githubRequest('GET', '/contents/' . $path . '?ref=' . rawurlencode($branch));
            $payload = ['message' => 'chore(backup): update GitHub Actions scheduler', 'content' => base64_encode($workflow), 'sha' => $existing['sha'], 'branch' => $branch];
        } catch (Exception $e) {
            if (strpos($e->getMessage(), 'GitHub API (404)') === false) { throw $e; }
            $payload = ['message' => 'chore(backup): add GitHub Actions scheduler', 'content' => base64_encode($workflow), 'branch' => $branch];
        }
        $this->githubRequest('PUT', '/contents/' . $path, $payload);
    }

    private function ensureSchedulerSecret($token)
    {
        $key = $this->githubRequest('GET', '/actions/secrets/public-key');
        if (empty($key['key']) || empty($key['key_id'])) { throw new Exception('GitHub did not return the Actions secrets public key.'); }
        $publicKey = base64_decode($key['key'], true);
        if ($publicKey === false) { throw new Exception('Invalid GitHub Actions public key.'); }
        $encrypted = sodium_crypto_box_seal($token, $publicKey);
        $this->githubRequest('PUT', '/actions/secrets/GHBACKUP_SCHEDULER_TOKEN', ['encrypted_value' => base64_encode($encrypted), 'key_id' => $key['key_id']]);
    }

    private function buildActionsWorkflow($enabled)
    {
        $url = $this->getSchedulerUrl();
        if ($url === '') { throw new Exception('Unable to determine the public scheduler URL.'); }
        $yaml = "# Managed by Bludit GitHub Backup plugin.\n";
        $yaml .= "# Manual edits may be overwritten when the plugin settings are saved.\n";
        $yaml .= "name: Bludit GitHub Backup\n\n";
        $yaml .= "on:\n";
        if ($enabled) { $yaml .= "  schedule:\n    - cron: '" . $this->actionsCron((int)$this->getValue('actionsInterval')) . "'\n"; }
        $yaml .= "  workflow_dispatch:\n\n";
        $yaml .= "jobs:\n  backup:\n    runs-on: ubuntu-latest\n    timeout-minutes: 15\n    steps:\n";
        $yaml .= "      - name: Trigger Bludit backup\n        env:\n          GHBACKUP_TOKEN: __DOLLAR__{{ secrets.GHBACKUP_SCHEDULER_TOKEN }}\n        run: |\n";
        $yaml .= "          curl --fail --silent --show-error --retry 3 --retry-delay 5 --max-time 120 \\\n";
        $yaml .= "            -H \"X-GHBackup-Token: __DOLLAR__{GHBACKUP_TOKEN}\" \\\n";
        $yaml .= "            \"" . str_replace('"', '\\"', $url) . "\"\n";
        return str_replace('__DOLLAR__', chr(36), $yaml);
    }

    private function actionsCron($seconds)
    {
        switch ($seconds) {
            case 3600: return '17 * * * *';
            case 21600: return '17 */6 * * *';
            case 43200: return '17 */12 * * *';
            case 604800: return '17 2 * * 0';
            case 86400:
            default: return '17 2 * * *';
        }
    }

    private function getDefaultBranch()
    {
        $repository = $this->githubRequest('GET', '');
        if (empty($repository['default_branch'])) {
            throw new Exception('GitHub did not return the repository default branch.');
        }
        return $repository['default_branch'];
    }
    private function getSchedulerUrl()
    {
        $base = defined('DOMAIN_BASE') ? trim((string)DOMAIN_BASE) : '';
        if ($base === '' && isset($_SERVER['HTTP_HOST'])) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $base = $scheme . '://' . $_SERVER['HTTP_HOST'];
        }
        return $base !== '' ? rtrim($base, '/') . '/?ghbackup_scheduler=1' : '';
    }
    private function isConfigured()
    {
        return trim((string)$this->getValue('token')) !== ''
            && trim((string)$this->getValue('owner')) !== ''
            && trim((string)$this->getValue('repo')) !== '';
    }

    /**
     * setField() writes all settings at once. A backup can take minutes, so read
     * them again first to keep changes saved in the meantime, e.g. a new token.
     */
    private function storeField($field, $value)
    {
        $this->reloadSettings();
        return $this->setField($field, $value);
    }

    private function reloadSettings()
    {
        $database = new dbJSON($this->filenameDb);
        if (!empty($database->db)) {
            $this->db = $database->db;
        }
    }

    private function setStatus($message)
    {
        @file_put_contents($this->workspace() . 'status.txt', $message);
    }

    private function getStatus()
    {
        $file = $this->workspace() . 'status.txt';
        return is_file($file) ? (string)@file_get_contents($file) : '';
    }
}
