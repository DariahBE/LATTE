<?php
/**
 * Internal detached background worker for GPT-EL bulk folder import jobs.
 * Invoked exclusively via CLI by GptElImportManager::spawnImportWorker().
 */

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Access denied. This worker runs in background CLI mode only.\n");
}

if (!defined('ROOT_DIR')) {
    define('ROOT_DIR', dirname(__DIR__, 2));
}

include_once(ROOT_DIR . '/config/config.inc.php');
include_once(ROOT_DIR . '/includes/client.inc.php');
include_once(ROOT_DIR . '/includes/gptel_import_manager.inc.php');
include_once(ROOT_DIR . '/includes/gptel_importer.inc.php');

$options = getopt('', ['job-id:']);
$jobId = isset($options['job-id']) ? (int)$options['job-id'] : 0;

if ($jobId <= 0) {
    fwrite(STDERR, "[" . date('Y-m-d H:i:s') . "] Missing or invalid --job-id.\n");
    exit(1);
}

$job = GptElImportManager::getJob($jobId);
if (!$job) {
    fwrite(STDERR, "[" . date('Y-m-d H:i:s') . "] Job #{$jobId} not found.\n");
    exit(1);
}

echo "[" . date('Y-m-d H:i:s') . "] Starting GPT-EL import job #{$jobId} ({$job['source_label']})...\n";

GptElImportManager::markJobStarted($jobId, (int)getmypid());

$jobOptions = json_decode((string)$job['options_json'], true);
if (!is_array($jobOptions)) {
    $jobOptions = [];
}
$jobOptions['import_mode'] = $job['import_mode'];

$importer = new GptElImporter($client, (int)$job['admin_neo_id'], (int)$job['admin_sql_id']);
$files = GptElImportManager::getJobFiles($jobId, 'pending', 50000);

$cancelled = false;
$fatalError = null;

try {
    $importer->preloadCaches();

    foreach ($files as $fileRow) {
        if (GptElImportManager::isCancelRequested($jobId)) {
            $cancelled = true;
            echo "[" . date('Y-m-d H:i:s') . "] Cancellation requested for job #{$jobId}. Stopping cleanly.\n";
            break;
        }

        $fileId = (int)$fileRow['id'];
        $filename = (string)$fileRow['filename'];
        $filePath = (string)$fileRow['file_path'];

        GptElImportManager::setCurrentFile($jobId, $filename);

        if (!is_file($filePath) || !is_readable($filePath)) {
            GptElImportManager::recordFileOutcome($jobId, $fileId, [
                'status' => 'failed',
                'error' => 'Staged file not found or unreadable.',
            ]);
            continue;
        }

        $rawContent = @file_get_contents($filePath);
        if ($rawContent === false) {
            GptElImportManager::recordFileOutcome($jobId, $fileId, [
                'status' => 'failed',
                'error' => 'Failed to read staged JSON file.',
            ]);
            continue;
        }

        try {
            $parsed = GptElImporter::parseDocument($rawContent, $filename);
            $outcome = $importer->importDocument($parsed, $jobOptions);
            GptElImportManager::recordFileOutcome($jobId, $fileId, $outcome);
        } catch (\Throwable $e) {
            GptElImportManager::recordFileOutcome($jobId, $fileId, [
                'status' => 'failed',
                'error' => $e->getMessage(),
            ]);
        }
    }
} catch (\Throwable $e) {
    $fatalError = $e->getMessage();
    fwrite(STDERR, "[" . date('Y-m-d H:i:s') . "] Fatal error in job #{$jobId}: {$fatalError}\n");
}

$updatedJob = GptElImportManager::getJob($jobId);
$finalStatus = 'completed';
if ($fatalError !== null) {
    $finalStatus = 'failed';
} elseif ($cancelled) {
    $finalStatus = 'cancelled';
} elseif ((int)($updatedJob['failed_files'] ?? 0) > 0) {
    $finalStatus = 'completed_with_errors';
}

// Mark job finished first so report header reflects final status, then generate reports.
GptElImportManager::markJobFinished($jobId, $finalStatus, null, null, $fatalError);
$reports = GptElImportManager::writeJobReports($jobId);
GptElImportManager::markJobFinished($jobId, $finalStatus, $reports['json'], $reports['csv'], $fatalError);

// Clean up staged uploaded files while preserving the generated report files.
if (!empty($job['staging_dir'])) {
    GptElImportManager::cleanupStagingDir((string)$job['staging_dir']);
}

echo "[" . date('Y-m-d H:i:s') . "] Finished job #{$jobId} with status '{$finalStatus}'.\n";
exit($fatalError !== null ? 1 : 0);
