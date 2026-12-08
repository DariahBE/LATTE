<?php
/**
 * Admin-only JSON API for GPT-EL background bulk folder imports.
 */

ini_set('display_errors', 0);
error_reporting(E_ALL);

if (!defined('ROOT_DIR')) {
    include_once(dirname(__DIR__, 2) . '/config/config.inc.php');
}

include_once(ROOT_DIR . '/includes/client.inc.php');
include_once(ROOT_DIR . '/includes/user.inc.php');
include_once(ROOT_DIR . '/includes/csrf.inc.php');
include_once(ROOT_DIR . '/includes/collection.inc.php');
include_once(ROOT_DIR . '/includes/gptel_import_manager.inc.php');
include_once(ROOT_DIR . '/includes/gptel_importer.inc.php');

$user = new User($client);
$userId = $user->checkSession();
if ($userId === false || !$user->isAdmin()) {
    header('Content-Type: application/json; charset=utf-8');
    http_response_code(403);
    echo json_encode(['error' => 'Forbidden', 'msg' => 'Administrator access is required.']);
    exit;
}

$action = $_REQUEST['action'] ?? '';

// Handle report file downloads before JSON headers.
if ($action === 'download_report') {
    $jobId = isset($_GET['job_id']) ? (int)$_GET['job_id'] : 0;
    $format = (isset($_GET['format']) && strtolower($_GET['format']) === 'csv') ? 'csv' : 'json';
    $job = GptElImportManager::getJob($jobId);
    if (!$job) {
        http_response_code(404);
        die('Import job not found.');
    }

    $path = ($format === 'csv') ? ($job['report_csv_path'] ?? '') : ($job['report_json_path'] ?? '');
    if ($path === '' || !is_file($path)) {
        $generated = GptElImportManager::writeJobReports($jobId);
        $path = $generated[$format] ?? '';
    }
    if ($path === '' || !is_file($path)) {
        http_response_code(404);
        die('Report file is not available yet.');
    }

    $contentType = ($format === 'csv') ? 'text/csv; charset=utf-8' : 'application/json; charset=utf-8';
    header('Content-Type: ' . $contentType);
    header('Content-Disposition: attachment; filename="gptel_import_job_' . $jobId . '_report.' . $format . '"');
    header('Content-Length: ' . filesize($path));
    readfile($path);
    exit;
}

header('Content-Type: application/json; charset=utf-8');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $tokenManager = new CsrfTokenManager();
    $csrfToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!$tokenManager->checkToken($csrfToken)) {
        http_response_code(403);
        echo json_encode(['error' => 'CSRF error', 'msg' => 'Invalid or expired session token.']);
        exit;
    }
}

try {
    switch ($action) {
        case 'init_staging':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['error' => 'Method not allowed']);
                exit;
            }
            $staged = GptElImportManager::createStagingDir();
            echo json_encode([
                'success' => true,
                'staging_id' => $staged['staging_id'],
            ]);
            exit;

        case 'upload_chunk':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['error' => 'Method not allowed']);
                exit;
            }
            $stagingId = trim((string)($_POST['staging_id'] ?? ''));
            if (empty($_FILES['files'])) {
                http_response_code(400);
                echo json_encode(['error' => 'Missing files', 'msg' => 'No files received in upload chunk.']);
                exit;
            }
            $relPaths = isset($_POST['relpaths']) && is_array($_POST['relpaths']) ? $_POST['relpaths'] : [];
            $res = GptElImportManager::saveUploadedJsonFiles($stagingId, $_FILES['files'], $relPaths);
            echo json_encode([
                'success' => true,
                'saved_count' => count($res['saved']),
                'skipped_count' => count($res['skipped']),
                'skipped' => $res['skipped'],
            ]);
            exit;

        case 'start_job':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['error' => 'Method not allowed']);
                exit;
            }
            $stagingId = trim((string)($_POST['staging_id'] ?? ''));
            $stagingDir = GptElImportManager::resolveStagingDir($stagingId);
            if ($stagingDir === null) {
                http_response_code(400);
                echo json_encode(['error' => 'Invalid staging', 'msg' => 'Staging folder not found.']);
                exit;
            }

            $files = GptElImportManager::collectStagedFiles($stagingDir);
            if (empty($files)) {
                http_response_code(400);
                echo json_encode(['error' => 'No JSON files', 'msg' => 'No valid .json files were found in the selected folder.']);
                exit;
            }

            $importMode = trim((string)($_POST['import_mode'] ?? 'auto'));
            if (!in_array($importMode, ['all_suggestions', 'custom', 'auto'], true)) {
                $importMode = 'auto';
            }

            $typeMapRaw = $_POST['type_map'] ?? '{}';
            $typeMap = is_string($typeMapRaw) ? json_decode($typeMapRaw, true) : (is_array($typeMapRaw) ? $typeMapRaw : []);
            if (!is_array($typeMap)) {
                $typeMap = [];
            }

            $collectionChoice = trim((string)($_POST['collection_id'] ?? ''));
            $newCollectionName = trim((string)($_POST['new_collection_name'] ?? ''));
            $collectionId = 0;

            $collectionManager = new CollectionManager($client);
            if ($collectionChoice === '__NEW__' && $newCollectionName !== '') {
                $createdCol = $collectionManager->createCollection(
                    $user,
                    $newCollectionName,
                    'Created during GPT-EL bulk import',
                    'project'
                );
                $collectionId = (int)$createdCol['collection_id'];
            } elseif (ctype_digit($collectionChoice) && (int)$collectionChoice > 0) {
                $col = $collectionManager->getCollectionByIdentifier((int)$collectionChoice, $user->neoId ?: null, true);
                if (!$col || !$collectionManager->canEditCollectionMembership($user, $col)) {
                    http_response_code(403);
                    echo json_encode(['error' => 'Forbidden collection', 'msg' => 'You do not have permission to add texts to the selected collection.']);
                    exit;
                }
                $collectionId = (int)$col['collection_id'];
            }

            $sourceLabel = trim((string)($_POST['source_label'] ?? 'Local GPT-EL folder'));
            if ($sourceLabel === '') {
                $sourceLabel = 'Local GPT-EL folder';
            }

            $options = [
                'type_map' => $typeMap,
                'collection_id' => $collectionId,
            ];

            $jobId = GptElImportManager::createJob(
                (int)$userId,
                (int)$user->neoId,
                $sourceLabel,
                $stagingDir,
                $stagingId,
                $importMode,
                $options,
                $files
            );

            $dispatched = GptElImportManager::spawnImportWorker($jobId);
            if (!$dispatched) {
                GptElImportManager::markJobFinished($jobId, 'failed', null, null, 'Failed to spawn background worker process.');
                http_response_code(500);
                echo json_encode(['error' => 'Worker error', 'msg' => 'Could not start background import worker.']);
                exit;
            }

            echo json_encode([
                'success' => true,
                'job_id' => $jobId,
                'total_files' => count($files),
                'collection_id' => $collectionId,
                'msg' => 'Background import started. You can safely leave or close this page.',
            ]);
            exit;

        case 'status':
            $jobId = isset($_GET['job_id']) ? (int)$_GET['job_id'] : 0;
            $jobs = GptElImportManager::listJobs(25);
            $resp = [
                'success' => true,
                'jobs' => $jobs,
            ];
            if ($jobId > 0) {
                $resp['selected_job'] = GptElImportManager::getJob($jobId);
                $resp['files'] = GptElImportManager::getJobFiles($jobId, null, 1000);
            }
            echo json_encode($resp);
            exit;

        case 'cancel':
            if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                http_response_code(405);
                echo json_encode(['error' => 'Method not allowed']);
                exit;
            }
            $jobId = isset($_POST['job_id']) ? (int)$_POST['job_id'] : 0;
            $ok = GptElImportManager::requestCancel($jobId);
            echo json_encode([
                'success' => $ok,
                'msg' => $ok ? 'Cancellation requested. Worker will stop after the current file.' : 'Job is not running or cannot be cancelled.',
            ]);
            exit;

        default:
            http_response_code(400);
            echo json_encode(['error' => 'Invalid action']);
            exit;
    }
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'error' => 'Server error',
        'msg' => $e->getMessage(),
    ]);
    exit;
}
