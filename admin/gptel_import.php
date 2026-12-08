<?php
/**
 * Admin interface for GPT-EL background bulk folder ingestion.
 */

if (!defined('ROOT_DIR')) {
    include_once(dirname(__DIR__) . '/config/config.inc.php');
}
include_once(ROOT_DIR . '/includes/client.inc.php');
include_once(ROOT_DIR . '/includes/user.inc.php');
include_once(ROOT_DIR . '/includes/navbar.inc.php');
include_once(ROOT_DIR . '/includes/csrf.inc.php');
include_once(ROOT_DIR . '/includes/collection.inc.php');
include_once(ROOT_DIR . '/includes/gptel_import_manager.inc.php');
include_once(ROOT_DIR . '/includes/gptel_importer.inc.php');

$user = new User($client);
if ($user->checkSession() === false) {
    $loginUrl = (defined('BASE_URL') ? BASE_URL : '') . '/user/login.php?redir=' . urlencode((defined('BASE_URL') ? BASE_URL : '') . '/admin/gptel_import.php');
    header("Location: $loginUrl");
    exit();
}

if (!$user->isAdmin()) {
    header('HTTP/1.0 403 Forbidden');
    die('Insufficient rights, forbidden access.');
}

$adminMode = true;
$baseUrl = defined('BASE_URL') ? BASE_URL : '';
$tokenManager = new CsrfTokenManager();
$csrfToken = $tokenManager->getToken();

$entityLabels = GptElImporter::getAvailableEntityLabels();
$collectionManager = new CollectionManager($client);
$accessibleCollections = $collectionManager->listAccessibleCollections($user->neoId ? (int)$user->neoId : null, TEXTSAREPUBLIC);
$allCollections = array_merge($accessibleCollections['project'] ?? [], $accessibleCollections['personal'] ?? []);
$initialJobs = GptElImportManager::listJobs(25);
?>
<!DOCTYPE html>
<html lang="en" dir="ltr">
  <head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>GPT-EL bulk import - <?php echo htmlspecialchars(PROJECTNAME, ENT_QUOTES, 'UTF-8'); ?></title>
    <?php if (class_exists('ConfigModelManager')) { echo ConfigModelManager::renderSiteIconLink($baseUrl); } ?>
    <link rel="stylesheet" href="<?php echo $baseUrl; ?>/CSS/stylePublic.css">
    <link rel="stylesheet" href="<?php echo $baseUrl; ?>/CSS/overlaystyling.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
  </head>
  <body class="bg-slate-100 text-slate-800 w-full antialiased min-h-screen">
    <?php
      $navbar = new Navbar($adminMode);
      echo $navbar->getNav();
      include_once('admin_tasks.php');
    ?>

    <main class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pb-12 space-y-6">
      <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
          <h1 class="text-2xl font-bold tracking-tight text-slate-900">GPT-EL bulk folder import</h1>
          <p class="mt-1 text-sm text-slate-500">
            Select a folder of GPT-EL <code>.json</code> files on your computer and run the import asynchronously in the background.
          </p>
        </div>
      </div>

      <!-- New import configuration card -->
      <section class="bg-white rounded-xl border border-slate-200/80 shadow-xs p-6 space-y-6">
        <div class="flex items-center justify-between border-b border-slate-100 pb-4">
          <div class="flex items-center gap-2.5">
            <span class="w-8 h-8 rounded-lg bg-indigo-50 text-indigo-600 flex items-center justify-center text-sm">
              <i class="fas fa-folder-open"></i>
            </span>
            <div>
              <h2 class="text-sm font-bold text-slate-900">Start background import</h2>
              <p class="text-xs text-slate-500">Once files are queued, you can close or leave this page while LATTE finishes importing.</p>
            </div>
          </div>
        </div>

        <!-- Local folder dropzone -->
        <div id="gptelDropzone" class="border-dashed border-2 border-slate-300 hover:border-indigo-500 p-8 text-center cursor-pointer bg-slate-50 hover:bg-indigo-50/40 rounded-xl transition">
          <i class="fas fa-folder-plus text-3xl text-slate-400 mb-2 block"></i>
          <p class="font-semibold text-slate-700 text-sm">Click to select a local folder, or drop a GPT-EL output folder here</p>
          <p class="text-xs text-slate-500 mt-1">Only UTF-8 <code>.json</code> files are queued; non-JSON files in the folder are ignored.</p>
          <input type="file" id="gptelFolderInput" class="hidden" webkitdirectory directory multiple accept=".json,application/json">
        </div>

        <div id="gptelSelectionSummary" class="hidden p-4 rounded-xl bg-indigo-50/60 border border-indigo-200 text-xs text-slate-700 flex flex-wrap items-center justify-between gap-3">
          <div class="flex items-center gap-2">
            <i class="fas fa-check-circle text-indigo-600"></i>
            <span id="gptelSelectionText" class="font-semibold text-slate-900"></span>
          </div>
          <button type="button" id="gptelClearFolderBtn" class="text-xs font-semibold text-rose-600 hover:text-rose-800 underline cursor-pointer">
            Clear selection
          </button>
        </div>

        <!-- Import mode selection -->
        <div class="space-y-2.5">
          <label class="block text-xs font-bold uppercase tracking-wider text-slate-500">Import mode</label>
          <div class="grid grid-cols-1 md:grid-cols-3 gap-3">
            <label class="p-4 rounded-xl border border-slate-200 bg-slate-50/60 hover:border-indigo-400 cursor-pointer flex items-start gap-3">
              <input type="radio" name="gptel_import_mode" value="all_suggestions" class="mt-0.5 text-indigo-600 focus:ring-indigo-500">
              <div class="text-xs">
                <div class="font-bold text-slate-900">All as LATTE suggestions</div>
                <p class="text-slate-500 mt-1">Stage every entity mention in <code>latte_suggestions</code> without creating entities or confirmed annotations automatically.</p>
              </div>
            </label>

            <label class="p-4 rounded-xl border border-slate-200 bg-slate-50/60 hover:border-indigo-400 cursor-pointer flex items-start gap-3">
              <input type="radio" name="gptel_import_mode" value="custom" class="mt-0.5 text-indigo-600 focus:ring-indigo-500">
              <div class="text-xs">
                <div class="font-bold text-slate-900">Custom type mapping</div>
                <p class="text-slate-500 mt-1">Choose which GPT-EL types map to which LATTE entity labels, or stage specific types as suggestions.</p>
              </div>
            </label>

            <label class="p-4 rounded-xl border border-indigo-300 bg-indigo-50/40 hover:border-indigo-400 cursor-pointer flex items-start gap-3">
              <input type="radio" name="gptel_import_mode" value="auto" checked class="mt-0.5 text-indigo-600 focus:ring-indigo-500">
              <div class="text-xs">
                <div class="font-bold text-slate-900">Auto</div>
                <p class="text-slate-500 mt-1">Automatically link matching types and existing QIDs; unmapped types and <code>NIL</code> mentions become <code>latte_suggestions</code>.</p>
              </div>
            </label>
          </div>
        </div>

        <!-- Custom mapping matrix (visible only in custom mode) -->
        <div id="gptelCustomMappingBox" class="hidden p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-3">
          <div>
            <h3 class="text-xs font-bold text-slate-900">Custom GPT-EL to LATTE entity mapping</h3>
            <p class="text-[11px] text-slate-500">Mentions mapped to "Stage as LATTE suggestion" or carrying <code>NIL</code> will require human confirmation in the text viewer.</p>
          </div>
          <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-3" id="gptelMappingFields"></div>
        </div>

        <!-- Optional collection assignment -->
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <div>
            <label for="gptelCollectionSelect" class="block text-xs font-semibold text-slate-700 mb-1">Assign imported texts to collection (optional)</label>
            <select id="gptelCollectionSelect" class="w-full text-xs px-3 py-2 border border-slate-300 rounded-lg bg-white text-slate-800 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500">
              <option value="">No collection</option>
              <option value="__NEW__">+ Create new project collection...</option>
              <?php foreach ($allCollections as $col): ?>
                <option value="<?php echo (int)$col['collection_id']; ?>">
                  <?php echo htmlspecialchars($col['name'], ENT_QUOTES, 'UTF-8'); ?> (<?php echo htmlspecialchars($col['scope'], ENT_QUOTES, 'UTF-8'); ?>)
                </option>
              <?php endforeach; ?>
            </select>
          </div>
          <div id="gptelNewCollectionWrap" class="hidden">
            <label for="gptelNewCollectionName" class="block text-xs font-semibold text-slate-700 mb-1">New project collection name</label>
            <input id="gptelNewCollectionName" type="text" maxlength="120" placeholder="e.g. GPT-EL batch 2026" class="w-full text-xs px-3 py-2 border border-slate-300 rounded-lg bg-white text-slate-800 focus:ring-2 focus:ring-indigo-500 focus:border-indigo-500">
          </div>
        </div>

        <!-- Upload/staging progress & action bar -->
        <div id="gptelStageProgress" class="hidden p-4 rounded-xl bg-slate-50 border border-slate-200 space-y-2">
          <div class="flex items-center justify-between text-xs font-semibold text-slate-700">
            <span id="gptelStageMessage">Staging files to server...</span>
            <span id="gptelStagePercent" class="font-mono text-indigo-700">0%</span>
          </div>
          <div class="w-full bg-slate-200 rounded-full h-2.5 overflow-hidden">
            <div id="gptelStageBar" class="bg-indigo-600 h-2.5 rounded-full transition-all duration-150" style="width: 0%"></div>
          </div>
        </div>

        <div id="gptelStatusBanner" class="hidden p-3.5 rounded-xl text-xs font-semibold"></div>

        <div class="flex flex-wrap items-center gap-3 pt-1">
          <button type="button" id="gptelStartBtn" disabled class="inline-flex items-center gap-2 px-5 py-2.5 text-xs font-semibold rounded-xl bg-indigo-600 hover:bg-indigo-700 text-white shadow-xs transition disabled:opacity-50 disabled:cursor-not-allowed cursor-pointer">
            <i class="fas fa-play text-[11px]"></i>
            <span>Start background import</span>
          </button>
          <span class="text-xs text-slate-500">
            Imported texts are tagged with <code>LATTE_SOURCE: GPTEL_ingest</code>, and duplicates are skipped and logged in the final report.
          </span>
        </div>
      </section>

      <!-- Background jobs history & monitor -->
      <section class="bg-white rounded-xl border border-slate-200/80 shadow-xs overflow-hidden">
        <div class="px-6 py-4 border-b border-slate-100 flex flex-wrap items-center justify-between gap-3">
          <div class="flex items-center gap-2">
            <h2 class="text-sm font-bold text-slate-900">Background import jobs</h2>
            <span id="gptelPollIndicator" class="hidden text-xs text-indigo-600 font-medium">
              <i class="fas fa-spinner fa-spin mr-1"></i> Live updating...
            </span>
          </div>
          <button type="button" id="gptelRefreshBtn" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-xs font-semibold cursor-pointer">
            <i class="fas fa-sync-alt text-[11px]"></i>
            <span>Refresh</span>
          </button>
        </div>
        <div id="gptelJobsContainer" class="overflow-x-auto"></div>
      </section>

      <!-- Job file details modal -->
      <div id="gptelJobModal" class="hidden fixed inset-0 z-50 bg-slate-900/50 flex items-center justify-center p-4">
        <div class="bg-white rounded-2xl border border-slate-200 shadow-2xl w-full max-w-4xl max-h-[85vh] flex flex-col overflow-hidden">
          <div class="px-6 py-4 bg-slate-50 border-b border-slate-200 flex items-center justify-between">
            <h3 id="gptelJobModalTitle" class="text-sm font-bold text-slate-900">Job file report</h3>
            <button type="button" id="gptelJobModalClose" class="text-slate-400 hover:text-slate-700 p-1 cursor-pointer">
              <i class="fas fa-times"></i>
            </button>
          </div>
          <div id="gptelJobModalBody" class="p-6 overflow-y-auto text-xs space-y-4"></div>
        </div>
      </div>
    </main>

    <script>
      window.gptelConfig = {
        csrfToken: <?php echo json_encode($csrfToken); ?>,
        apiEndpoint: <?php echo json_encode($baseUrl . '/admin/ajax/gptel_import_api.php'); ?>,
        textViewerBase: <?php echo json_encode($baseUrl . '/text/'); ?>,
        entityLabels: <?php echo json_encode($entityLabels); ?>,
        initialJobs: <?php echo json_encode($initialJobs); ?>
      };
    </script>
    <script src="<?php echo $baseUrl; ?>/admin/JS/gptel_import.js?v=<?php echo time(); ?>"></script>
  </body>
</html>
