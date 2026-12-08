<?php
/**
 * Background job manager for GPT-EL bulk folder ingestion.
 * Persists job/file state in SQLite and spawns detached background workers.
 */

if (!defined('ROOT_DIR')) {
    define('ROOT_DIR', dirname(__DIR__));
}

include_once(ROOT_DIR . '/includes/config_model_manager.inc.php');

class GptElImportManager {
    protected static $pdoInstance = null;

    /**
     * Get the SQLite PDO connection and ensure import tables exist.
     */
    public static function getPdo(): PDO {
        if (self::$pdoInstance === null) {
            $pdo = ConfigModelManager::getPdo();
            self::initSchema($pdo);
            self::$pdoInstance = $pdo;
        }
        return self::$pdoInstance;
    }

    /**
     * Initialize SQLite tables for GPT-EL bulk import jobs and per-file outcomes.
     */
    public static function initSchema(PDO $pdo): void {
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS gptel_import_jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                staging_id TEXT NOT NULL,
                admin_sql_id INTEGER NOT NULL,
                admin_neo_id INTEGER NOT NULL,
                source_label TEXT NOT NULL,
                staging_dir TEXT NOT NULL,
                import_mode TEXT NOT NULL DEFAULT 'auto',
                options_json TEXT NOT NULL DEFAULT '{}',
                status TEXT NOT NULL DEFAULT 'pending',
                cancel_requested INTEGER NOT NULL DEFAULT 0,
                total_files INTEGER NOT NULL DEFAULT 0,
                processed_files INTEGER NOT NULL DEFAULT 0,
                succeeded_files INTEGER NOT NULL DEFAULT 0,
                skipped_files INTEGER NOT NULL DEFAULT 0,
                failed_files INTEGER NOT NULL DEFAULT 0,
                texts_created INTEGER NOT NULL DEFAULT 0,
                annotations_created INTEGER NOT NULL DEFAULT 0,
                entities_created INTEGER NOT NULL DEFAULT 0,
                variants_created INTEGER NOT NULL DEFAULT 0,
                nils_staged INTEGER NOT NULL DEFAULT 0,
                current_file TEXT DEFAULT NULL,
                report_json_path TEXT DEFAULT NULL,
                report_csv_path TEXT DEFAULT NULL,
                pid INTEGER DEFAULT NULL,
                error_message TEXT DEFAULT NULL,
                created_at TEXT NOT NULL,
                started_at TEXT DEFAULT NULL,
                completed_at TEXT DEFAULT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_gptel_jobs_status ON gptel_import_jobs (status, id DESC);

            CREATE TABLE IF NOT EXISTS gptel_import_files (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                job_id INTEGER NOT NULL,
                filename TEXT NOT NULL,
                file_path TEXT NOT NULL,
                status TEXT NOT NULL DEFAULT 'pending',
                text_neo_id INTEGER DEFAULT NULL,
                text_prop_id INTEGER DEFAULT NULL,
                duplicate_of_text_id INTEGER DEFAULT NULL,
                duplicate_reason TEXT DEFAULT NULL,
                annotations_count INTEGER NOT NULL DEFAULT 0,
                entities_created_count INTEGER NOT NULL DEFAULT 0,
                variants_created_count INTEGER NOT NULL DEFAULT 0,
                suggestions_count INTEGER NOT NULL DEFAULT 0,
                error_message TEXT DEFAULT NULL,
                processed_at TEXT DEFAULT NULL
            );
            CREATE INDEX IF NOT EXISTS idx_gptel_files_job ON gptel_import_files (job_id, status, id ASC);
        ");
    }

    /**
     * Return the base directory under storage for staged GPT-EL files and reports.
     */
    public static function getBaseImportsDir(): string {
        $dir = ROOT_DIR . '/storage/gptel_imports';
        if (!is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $reportsDir = $dir . '/reports';
        if (!is_dir($reportsDir)) {
            @mkdir($reportsDir, 0775, true);
        }
        return $dir;
    }

    /**
     * Create a new isolated staging directory for browser folder uploads.
     */
    public static function createStagingDir(): array {
        $base = self::getBaseImportsDir();
        $stagingId = 'stg_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4));
        $dir = $base . '/' . $stagingId;
        if (!@mkdir($dir, 0775, true)) {
            throw new \RuntimeException('Failed to create staging directory.');
        }
        return [
            'staging_id' => $stagingId,
            'staging_dir' => $dir,
        ];
    }

    /**
     * Safely resolve an existing staging directory from its identifier.
     */
    public static function resolveStagingDir(string $stagingId): ?string {
        if (!preg_match('/^stg_[a-zA-Z0-9_]+$/', $stagingId)) {
            return null;
        }
        $base = realpath(self::getBaseImportsDir());
        $target = realpath(self::getBaseImportsDir() . '/' . $stagingId);
        if (!$base || !$target || strpos($target, $base) !== 0 || !is_dir($target)) {
            return null;
        }
        return $target;
    }

    /**
     * Sanitize a relative filename or path from a browser folder upload.
     */
    public static function sanitizeRelativeFilename(string $rawName): string {
        $normalized = str_replace('\\', '/', trim($rawName));
        $parts = array_filter(explode('/', $normalized), function ($seg) {
            return $seg !== '' && $seg !== '.' && $seg !== '..';
        });
        $cleaned = [];
        foreach ($parts as $part) {
            $safe = preg_replace('/[^a-zA-Z0-9._-]/', '_', $part);
            if ($safe !== '') {
                $cleaned[] = $safe;
            }
        }
        return implode('/', $cleaned);
    }

    /**
     * Store a batch of uploaded .json files inside the staging directory.
     */
    public static function saveUploadedJsonFiles(string $stagingId, array $filesInput, array $relativePaths = []): array {
        $stagingDir = self::resolveStagingDir($stagingId);
        if ($stagingDir === null) {
            throw new \InvalidArgumentException('Invalid staging identifier.');
        }

        $saved = [];
        $skipped = [];

        $names = $filesInput['name'] ?? [];
        $tmpNames = $filesInput['tmp_name'] ?? [];
        $errors = $filesInput['error'] ?? [];

        if (!is_array($names)) {
            $names = [$names];
            $tmpNames = [$tmpNames];
            $errors = [$errors];
        }

        foreach ($names as $idx => $origName) {
            $errCode = (int)($errors[$idx] ?? UPLOAD_ERR_NO_FILE);
            $tmp = (string)($tmpNames[$idx] ?? '');
            $rel = isset($relativePaths[$idx]) && trim((string)$relativePaths[$idx]) !== ''
                ? (string)$relativePaths[$idx]
                : (string)$origName;

            if ($errCode !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
                $skipped[] = ['file' => (string)$origName, 'reason' => 'Upload error code ' . $errCode];
                continue;
            }

            if (!preg_match('/\.json$/i', $origName)) {
                $skipped[] = ['file' => (string)$origName, 'reason' => 'Non-JSON file ignored'];
                continue;
            }

            $safeRel = self::sanitizeRelativeFilename($rel);
            if ($safeRel === '' || !preg_match('/\.json$/i', $safeRel)) {
                $safeRel = 'doc_' . $idx . '_' . bin2hex(random_bytes(3)) . '.json';
            }

            // Flatten nested path separators into a unique safe filename to avoid deep subdirectory permissions.
            $flatName = str_replace('/', '__', $safeRel);
            $destPath = $stagingDir . '/' . $flatName;
            if (file_exists($destPath)) {
                $destPath = $stagingDir . '/' . pathinfo($flatName, PATHINFO_FILENAME) . '_' . bin2hex(random_bytes(2)) . '.json';
            }

            if (!@move_uploaded_file($tmp, $destPath)) {
                $skipped[] = ['file' => (string)$origName, 'reason' => 'Failed to move staged file'];
                continue;
            }

            $saved[] = [
                'display_name' => $rel,
                'staged_path' => $destPath,
            ];
        }

        return [
            'saved' => $saved,
            'skipped' => $skipped,
        ];
    }

    /**
     * Collect all .json files currently inside a staging directory.
     */
    public static function collectStagedFiles(string $stagingDir): array {
        if (!is_dir($stagingDir)) {
            return [];
        }
        $entries = @scandir($stagingDir);
        if (!is_array($entries)) {
            return [];
        }
        sort($entries, SORT_NATURAL | SORT_FLAG_CASE);
        $files = [];
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $stagingDir . '/' . $entry;
            if (is_file($full) && preg_match('/\.json$/i', $entry)) {
                $files[] = [
                    'filename' => str_replace('__', '/', $entry),
                    'file_path' => $full,
                ];
            }
        }
        return $files;
    }

    /**
     * Create a persisted import job and enqueue all staged files.
     */
    public static function createJob(
        int $adminSqlId,
        int $adminNeoId,
        string $sourceLabel,
        string $stagingDir,
        string $stagingId,
        string $importMode,
        array $options,
        array $files
    ): int {
        $pdo = self::getPdo();
        $pdo->beginTransaction();

        try {
            $jobStmt = $pdo->prepare("
                INSERT INTO gptel_import_jobs (
                    staging_id, admin_sql_id, admin_neo_id, source_label, staging_dir,
                    import_mode, options_json, status, total_files, created_at
                ) VALUES (
                    :staging_id, :admin_sql_id, :admin_neo_id, :source_label, :staging_dir,
                    :import_mode, :options_json, 'pending', :total_files, datetime('now')
                )
            ");
            $jobStmt->execute([
                ':staging_id' => $stagingId,
                ':admin_sql_id' => $adminSqlId,
                ':admin_neo_id' => $adminNeoId,
                ':source_label' => $sourceLabel,
                ':staging_dir' => $stagingDir,
                ':import_mode' => $importMode,
                ':options_json' => json_encode($options, JSON_UNESCAPED_UNICODE),
                ':total_files' => count($files),
            ]);

            $jobId = (int)$pdo->lastInsertId();

            $fileStmt = $pdo->prepare("
                INSERT INTO gptel_import_files (job_id, filename, file_path, status)
                VALUES (:job_id, :filename, :file_path, 'pending')
            ");
            foreach ($files as $f) {
                $fileStmt->execute([
                    ':job_id' => $jobId,
                    ':filename' => (string)$f['filename'],
                    ':file_path' => (string)$f['file_path'],
                ]);
            }

            $pdo->commit();
            return $jobId;
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Resolve a PHP CLI binary path safe even when web requests run under Apache mod_php.
     */
    public static function resolvePhpCliBinary(): string {
        $candidates = [];
        if (defined('PHP_BINARY') && PHP_BINARY) {
            $base = strtolower(basename(PHP_BINARY));
            if (strpos($base, 'php') !== false) {
                $candidates[] = PHP_BINARY;
            }
            $candidates[] = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . (DIRECTORY_SEPARATOR === '\\' ? 'php.exe' : 'php');
        }
        if (DIRECTORY_SEPARATOR === '\\') {
            $candidates[] = 'C:\\Workdir\\MyApps\\xampp\\php\\php.exe';
            $candidates[] = 'C:\\xampp\\php\\php.exe';
            $candidates[] = 'php.exe';
        } else {
            $candidates[] = '/usr/local/bin/php';
            $candidates[] = '/usr/bin/php';
        }

        foreach ($candidates as $cand) {
            if ($cand && @is_file($cand)) {
                return $cand;
            }
        }
        return 'php';
    }

    /**
     * Spawn the detached background worker process for a job without blocking the UI.
     */
    public static function spawnImportWorker(int $jobId): bool {
        $scriptPath = ROOT_DIR . '/admin/workers/gptel_import_worker.php';
        $logPath = ROOT_DIR . '/storage/gptel_import.log';

        $logDir = dirname($logPath);
        if (!is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }

        $phpBin = self::resolvePhpCliBinary();
        $arg = '--job-id ' . (int)$jobId;

        if (strtoupper(substr(PHP_OS, 0, 3)) === 'WIN') {
            $cmd = "start /B \"\" \"{$phpBin}\" \"{$scriptPath}\" {$arg} >> \"{$logPath}\" 2>&1";
            $handle = @popen($cmd, 'r');
            if ($handle !== false) {
                @pclose($handle);
                return true;
            }
            return false;
        }

        $cmd = escapeshellcmd($phpBin) . ' ' . escapeshellarg($scriptPath) . ' ' . $arg . ' >> ' . escapeshellarg($logPath) . ' 2>&1 &';
        @exec($cmd);
        return true;
    }

    /**
     * Mark a job as running and store the worker PID.
     */
    public static function markJobStarted(int $jobId, int $pid): void {
        $pdo = self::getPdo();
        $stmt = $pdo->prepare("
            UPDATE gptel_import_jobs
            SET status = 'running', pid = :pid, started_at = datetime('now'), error_message = NULL
            WHERE id = :id
        ");
        $stmt->execute([':pid' => $pid, ':id' => $jobId]);
    }

    /**
     * Update the currently active filename on a running job.
     */
    public static function setCurrentFile(int $jobId, ?string $filename): void {
        $pdo = self::getPdo();
        $stmt = $pdo->prepare("UPDATE gptel_import_jobs SET current_file = :file WHERE id = :id");
        $stmt->execute([':file' => $filename, ':id' => $jobId]);
    }

    /**
     * Record a single file outcome and update aggregate job counters atomically.
     */
    public static function recordFileOutcome(int $jobId, int $fileId, array $outcome): void {
        $pdo = self::getPdo();
        $pdo->beginTransaction();

        try {
            $status = (string)($outcome['status'] ?? 'failed');
            $stmt = $pdo->prepare("
                UPDATE gptel_import_files
                SET status = :status,
                    text_neo_id = :text_neo_id,
                    text_prop_id = :text_prop_id,
                    duplicate_of_text_id = :dup_id,
                    duplicate_reason = :dup_reason,
                    annotations_count = :annos,
                    entities_created_count = :entities,
                    variants_created_count = :variants,
                    suggestions_count = :suggestions,
                    error_message = :err,
                    processed_at = datetime('now')
                WHERE id = :file_id
            ");
            $stmt->execute([
                ':status' => $status,
                ':text_neo_id' => $outcome['text_neo_id'] ?? null,
                ':text_prop_id' => $outcome['text_prop_id'] ?? null,
                ':dup_id' => $outcome['duplicate_of_text_id'] ?? null,
                ':dup_reason' => $outcome['duplicate_reason'] ?? null,
                ':annos' => (int)($outcome['annotations_count'] ?? 0),
                ':entities' => (int)($outcome['entities_created_count'] ?? 0),
                ':variants' => (int)($outcome['variants_created_count'] ?? 0),
                ':suggestions' => (int)($outcome['suggestions_count'] ?? 0),
                ':err' => isset($outcome['error']) ? mb_substr((string)$outcome['error'], 0, 1000, 'UTF-8') : null,
                ':file_id' => $fileId,
            ]);

            $incSucceeded = ($status === 'imported') ? 1 : 0;
            $incSkipped = ($status === 'duplicate_skipped') ? 1 : 0;
            $incFailed = ($status === 'failed') ? 1 : 0;
            $incTexts = ($status === 'imported') ? 1 : 0;

            $jobStmt = $pdo->prepare("
                UPDATE gptel_import_jobs
                SET processed_files = processed_files + 1,
                    succeeded_files = succeeded_files + :succ,
                    skipped_files = skipped_files + :skip,
                    failed_files = failed_files + :fail,
                    texts_created = texts_created + :texts,
                    annotations_created = annotations_created + :annos,
                    entities_created = entities_created + :ents,
                    variants_created = variants_created + :vars,
                    nils_staged = nils_staged + :sugs
                WHERE id = :job_id
            ");
            $jobStmt->execute([
                ':succ' => $incSucceeded,
                ':skip' => $incSkipped,
                ':fail' => $incFailed,
                ':texts' => $incTexts,
                ':annos' => (int)($outcome['annotations_count'] ?? 0),
                ':ents' => (int)($outcome['entities_created_count'] ?? 0),
                ':vars' => (int)($outcome['variants_created_count'] ?? 0),
                ':sugs' => (int)($outcome['suggestions_count'] ?? 0),
                ':job_id' => $jobId,
            ]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * Mark a job finished and save generated report file paths.
     */
    public static function markJobFinished(
        int $jobId,
        string $status,
        ?string $reportJsonPath = null,
        ?string $reportCsvPath = null,
        ?string $errorMessage = null
    ): void {
        $pdo = self::getPdo();
        if ($status === 'cancelled') {
            $cancelFiles = $pdo->prepare("
                UPDATE gptel_import_files
                SET status = 'cancelled', processed_at = datetime('now')
                WHERE job_id = :id AND status = 'pending'
            ");
            $cancelFiles->execute([':id' => $jobId]);
        }
        $stmt = $pdo->prepare("
            UPDATE gptel_import_jobs
            SET status = :status,
                current_file = NULL,
                report_json_path = :rjson,
                report_csv_path = :rcsv,
                error_message = :err,
                completed_at = datetime('now')
            WHERE id = :id
        ");
        $stmt->execute([
            ':status' => $status,
            ':rjson' => $reportJsonPath,
            ':rcsv' => $reportCsvPath,
            ':err' => $errorMessage !== null ? mb_substr($errorMessage, 0, 1000, 'UTF-8') : null,
            ':id' => $jobId,
        ]);
    }

    /**
     * Check whether cancellation was requested for a job.
     */
    public static function isCancelRequested(int $jobId): bool {
        $pdo = self::getPdo();
        $stmt = $pdo->prepare("SELECT cancel_requested FROM gptel_import_jobs WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $jobId]);
        return ((int)$stmt->fetchColumn()) === 1;
    }

    /**
     * Request graceful cancellation of a pending or running job.
     */
    public static function requestCancel(int $jobId): bool {
        $pdo = self::getPdo();
        $stmt = $pdo->prepare("
            UPDATE gptel_import_jobs
            SET cancel_requested = 1
            WHERE id = :id AND status IN ('pending', 'running')
        ");
        $stmt->execute([':id' => $jobId]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Fetch a single job record by ID.
     */
    public static function getJob(int $jobId): ?array {
        $pdo = self::getPdo();
        $stmt = $pdo->prepare("SELECT * FROM gptel_import_jobs WHERE id = :id LIMIT 1");
        $stmt->execute([':id' => $jobId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * Fetch recent GPT-EL import jobs ordered newest first.
     */
    public static function listJobs(int $limit = 20): array {
        $pdo = self::getPdo();
        $stmt = $pdo->prepare("SELECT * FROM gptel_import_jobs ORDER BY id DESC LIMIT :limit");
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Fetch file entries for a job, optionally filtered by status.
     */
    public static function getJobFiles(int $jobId, ?string $statusFilter = null, int $limit = 1000): array {
        $pdo = self::getPdo();
        $sql = "SELECT * FROM gptel_import_files WHERE job_id = :job_id";
        $params = [':job_id' => $jobId];
        if ($statusFilter !== null && $statusFilter !== '') {
            $sql .= " AND status = :status";
            $params[':status'] = $statusFilter;
        }
        $sql .= " ORDER BY id ASC LIMIT :limit";

        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, is_int($v) ? PDO::PARAM_INT : PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Write JSON and CSV final reports for a job, including ignored duplicates and errors.
     */
    public static function writeJobReports(int $jobId): array {
        $job = self::getJob($jobId);
        if (!$job) {
            return ['json' => null, 'csv' => null];
        }

        $files = self::getJobFiles($jobId, null, 50000);
        $reportsDir = self::getBaseImportsDir() . '/reports';
        if (!is_dir($reportsDir)) {
            @mkdir($reportsDir, 0775, true);
        }

        $jsonPath = $reportsDir . '/job_' . $jobId . '_report.json';
        $csvPath = $reportsDir . '/job_' . $jobId . '_report.csv';

        $duplicates = array_values(array_filter($files, function ($f) {
            return $f['status'] === 'duplicate_skipped';
        }));
        $failures = array_values(array_filter($files, function ($f) {
            return $f['status'] === 'failed';
        }));

        $reportPayload = [
            'job' => [
                'id' => (int)$job['id'],
                'source_label' => $job['source_label'],
                'import_mode' => $job['import_mode'],
                'status' => $job['status'],
                'created_at' => $job['created_at'],
                'started_at' => $job['started_at'],
                'completed_at' => $job['completed_at'],
                'summary' => [
                    'total_files' => (int)$job['total_files'],
                    'processed_files' => (int)$job['processed_files'],
                    'imported_files' => (int)$job['succeeded_files'],
                    'duplicate_skipped_files' => (int)$job['skipped_files'],
                    'failed_files' => (int)$job['failed_files'],
                    'texts_created' => (int)$job['texts_created'],
                    'annotations_created' => (int)$job['annotations_created'],
                    'entities_created' => (int)$job['entities_created'],
                    'variants_created' => (int)$job['variants_created'],
                    'suggestions_staged' => (int)$job['nils_staged'],
                ],
            ],
            'ignored_duplicates' => array_map(function ($f) {
                return [
                    'filename' => $f['filename'],
                    'existing_text_id' => $f['duplicate_of_text_id'] !== null ? (int)$f['duplicate_of_text_id'] : null,
                    'reason' => $f['duplicate_reason'],
                    'processed_at' => $f['processed_at'],
                ];
            }, $duplicates),
            'failed_files' => array_map(function ($f) {
                return [
                    'filename' => $f['filename'],
                    'error' => $f['error_message'],
                    'processed_at' => $f['processed_at'],
                ];
            }, $failures),
            'files' => array_map(function ($f) {
                return [
                    'filename' => $f['filename'],
                    'status' => $f['status'],
                    'text_neo_id' => $f['text_neo_id'] !== null ? (int)$f['text_neo_id'] : null,
                    'text_id' => $f['text_prop_id'] !== null ? (int)$f['text_prop_id'] : null,
                    'duplicate_of_text_id' => $f['duplicate_of_text_id'] !== null ? (int)$f['duplicate_of_text_id'] : null,
                    'duplicate_reason' => $f['duplicate_reason'],
                    'annotations_count' => (int)$f['annotations_count'],
                    'entities_created_count' => (int)$f['entities_created_count'],
                    'variants_created_count' => (int)$f['variants_created_count'],
                    'suggestions_count' => (int)$f['suggestions_count'],
                    'error_message' => $f['error_message'],
                    'processed_at' => $f['processed_at'],
                ];
            }, $files),
        ];

        @file_put_contents(
            $jsonPath,
            json_encode($reportPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
        );

        $fp = @fopen($csvPath, 'wb');
        if ($fp !== false) {
            // Write UTF-8 BOM for clean spreadsheet opening.
            fwrite($fp, "\xEF\xBB\xBF");
            fputcsv($fp, [
                'filename',
                'status',
                'text_id',
                'text_neo_id',
                'duplicate_of_text_id',
                'duplicate_reason',
                'annotations_count',
                'entities_created_count',
                'variants_created_count',
                'suggestions_count',
                'error_message',
                'processed_at',
            ]);
            foreach ($files as $f) {
                fputcsv($fp, [
                    $f['filename'],
                    $f['status'],
                    $f['text_prop_id'],
                    $f['text_neo_id'],
                    $f['duplicate_of_text_id'],
                    $f['duplicate_reason'],
                    $f['annotations_count'],
                    $f['entities_created_count'],
                    $f['variants_created_count'],
                    $f['suggestions_count'],
                    $f['error_message'],
                    $f['processed_at'],
                ]);
            }
            fclose($fp);
        }

        return [
            'json' => file_exists($jsonPath) ? $jsonPath : null,
            'csv' => file_exists($csvPath) ? $csvPath : null,
        ];
    }

    /**
     * Remove temporary staged JSON files inside a staging directory after completion.
     */
    public static function cleanupStagingDir(string $stagingDir): void {
        $base = realpath(self::getBaseImportsDir());
        $target = realpath($stagingDir);
        if (!$base || !$target || $target === $base || strpos($target, $base) !== 0 || !is_dir($target)) {
            return;
        }
        $items = @scandir($target);
        if (is_array($items)) {
            foreach ($items as $item) {
                if ($item === '.' || $item === '..') {
                    continue;
                }
                $p = $target . '/' . $item;
                if (is_file($p)) {
                    @unlink($p);
                }
            }
        }
        @rmdir($target);
    }
}
