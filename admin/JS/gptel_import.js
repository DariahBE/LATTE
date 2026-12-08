/**
 * Client-side controller for the GPT-EL background bulk folder importer.
 */
(function () {
  'use strict';

  const cfg = window.gptelConfig || {};
  const apiUrl = cfg.apiEndpoint || 'ajax/gptel_import_api.php';
  const csrfToken = cfg.csrfToken || '';
  const entityLabels = Array.isArray(cfg.entityLabels) ? cfg.entityLabels : [];

  const dropzone = document.getElementById('gptelDropzone');
  const folderInput = document.getElementById('gptelFolderInput');
  const selectionSummary = document.getElementById('gptelSelectionSummary');
  const selectionText = document.getElementById('gptelSelectionText');
  const clearBtn = document.getElementById('gptelClearFolderBtn');
  const customBox = document.getElementById('gptelCustomMappingBox');
  const mappingFields = document.getElementById('gptelMappingFields');
  const collectionSelect = document.getElementById('gptelCollectionSelect');
  const newCollectionWrap = document.getElementById('gptelNewCollectionWrap');
  const newCollectionName = document.getElementById('gptelNewCollectionName');
  const stageProgress = document.getElementById('gptelStageProgress');
  const stageMessage = document.getElementById('gptelStageMessage');
  const stagePercent = document.getElementById('gptelStagePercent');
  const stageBar = document.getElementById('gptelStageBar');
  const statusBanner = document.getElementById('gptelStatusBanner');
  const startBtn = document.getElementById('gptelStartBtn');
  const jobsContainer = document.getElementById('gptelJobsContainer');
  const pollIndicator = document.getElementById('gptelPollIndicator');
  const refreshBtn = document.getElementById('gptelRefreshBtn');
  const jobModal = document.getElementById('gptelJobModal');
  const jobModalTitle = document.getElementById('gptelJobModalTitle');
  const jobModalBody = document.getElementById('gptelJobModalBody');
  const jobModalClose = document.getElementById('gptelJobModalClose');

  let selectedJsonFiles = []; // Array of { file: File, relPath: string }
  let folderDisplayName = 'Selected local folder';
  let pollTimer = null;
  let isUploading = false;

  function escapeHtml(str) {
    return String(str === null || str === undefined ? '' : str)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function showBanner(msg, type) {
    statusBanner.classList.remove('hidden', 'bg-emerald-50', 'border-emerald-200', 'text-emerald-800', 'bg-rose-50', 'border-rose-200', 'text-rose-800', 'border');
    if (type === 'error') {
      statusBanner.classList.add('bg-rose-50', 'border', 'border-rose-200', 'text-rose-800');
    } else {
      statusBanner.classList.add('bg-emerald-50', 'border', 'border-emerald-200', 'text-emerald-800');
    }
    statusBanner.textContent = msg;
  }

  function hideBanner() {
    statusBanner.classList.add('hidden');
  }

  function getSelectedMode() {
    const checked = document.querySelector('input[name="gptel_import_mode"]:checked');
    return checked ? checked.value : 'auto';
  }

  function guessDefaultMapping(gptelType) {
    const lowerLabels = {};
    entityLabels.forEach(l => { lowerLabels[l.toLowerCase()] = l; });
    if (gptelType === 'PER') return lowerLabels.person || lowerLabels.people || '__SUGGESTION__';
    if (gptelType === 'LOC') return lowerLabels.place || lowerLabels.location || '__SUGGESTION__';
    if (gptelType === 'GRP') return lowerLabels.organization || lowerLabels.organisation || lowerLabels.group || '__SUGGESTION__';
    return '__SUGGESTION__';
  }

  function renderCustomMappingFields() {
    mappingFields.innerHTML = '';
    const types = [
      { key: 'PER', desc: 'Person mentions' },
      { key: 'LOC', desc: 'Location / place mentions' },
      { key: 'GRP', desc: 'Organization / group mentions' },
      { key: 'UNK', desc: 'Unknown / untyped mentions' }
    ];

    types.forEach(t => {
      const wrap = document.createElement('div');
      wrap.className = 'space-y-1';

      const lbl = document.createElement('label');
      lbl.className = 'block text-xs font-semibold text-slate-700';
      lbl.textContent = `${t.key} (${t.desc})`;

      const sel = document.createElement('select');
      sel.dataset.gptelType = t.key;
      sel.className = 'w-full text-xs px-2.5 py-2 border border-slate-300 rounded-lg bg-white text-slate-800';

      const sugOpt = document.createElement('option');
      sugOpt.value = '__SUGGESTION__';
      sugOpt.textContent = 'Stage as LATTE suggestion';
      sel.appendChild(sugOpt);

      const defaultTarget = guessDefaultMapping(t.key);
      entityLabels.forEach(lblName => {
        const opt = document.createElement('option');
        opt.value = lblName;
        opt.textContent = `Entity: ${lblName}`;
        if (defaultTarget === lblName) {
          opt.selected = true;
        }
        sel.appendChild(opt);
      });

      wrap.appendChild(lbl);
      wrap.appendChild(sel);
      mappingFields.appendChild(wrap);
    });
  }

  function collectCustomTypeMap() {
    const map = {};
    mappingFields.querySelectorAll('select[data-gptel-type]').forEach(sel => {
      map[sel.dataset.gptelType] = sel.value;
    });
    return map;
  }

  function updateSelectedFiles(fileItems) {
    selectedJsonFiles = fileItems.filter(item => item.file && item.file.name.toLowerCase().endsWith('.json'));
    const ignoredCount = fileItems.length - selectedJsonFiles.length;

    if (selectedJsonFiles.length === 0) {
      selectionSummary.classList.add('hidden');
      startBtn.disabled = true;
      showBanner('No .json files found in the selected folder.', 'error');
      return;
    }

    hideBanner();
    const firstRel = selectedJsonFiles[0].relPath || selectedJsonFiles[0].file.name;
    const topDir = firstRel.includes('/') ? firstRel.split('/')[0] : 'Selected local folder';
    folderDisplayName = topDir || 'Selected local folder';

    const totalKb = selectedJsonFiles.reduce((acc, it) => acc + it.file.size, 0) / 1024;
    let info = `Folder "${folderDisplayName}": ${selectedJsonFiles.length} .json file(s) ready (${totalKb.toFixed(1)} KB)`;
    if (ignoredCount > 0) {
      info += ` — ${ignoredCount} non-JSON file(s) ignored`;
    }
    selectionText.textContent = info;
    selectionSummary.classList.remove('hidden');
    startBtn.disabled = false;
  }

  async function collectEntriesRecursive(entry, prefix = '') {
    if (entry.isFile) {
      return new Promise(resolve => {
        entry.file(
          file => resolve([{ file, relPath: prefix ? `${prefix}/${file.name}` : file.name }]),
          () => resolve([])
        );
      });
    }
    if (entry.isDirectory) {
      const reader = entry.createReader();
      const allEntries = [];
      const readBatch = () => new Promise(resolve => {
        reader.readEntries(entries => resolve(entries), () => resolve([]));
      });
      let batch = await readBatch();
      while (batch.length > 0) {
        allEntries.push(...batch);
        batch = await readBatch();
      }
      const nextPrefix = prefix ? `${prefix}/${entry.name}` : entry.name;
      const nested = await Promise.all(allEntries.map(child => collectEntriesRecursive(child, nextPrefix)));
      return nested.flat();
    }
    return [];
  }

  async function startBackgroundImport() {
    if (isUploading || selectedJsonFiles.length === 0) return;

    const mode = getSelectedMode();
    if (collectionSelect.value === '__NEW__' && !newCollectionName.value.trim()) {
      showBanner('Please enter a name for the new project collection.', 'error');
      return;
    }

    isUploading = true;
    startBtn.disabled = true;
    hideBanner();
    stageProgress.classList.remove('hidden');
    stageMessage.textContent = 'Preparing server staging folder...';
    stagePercent.textContent = '0%';
    stageBar.style.width = '0%';

    try {
      const initForm = new FormData();
      initForm.append('action', 'init_staging');
      initForm.append('csrf_token', csrfToken);
      const initRes = await fetch(apiUrl, { method: 'POST', body: initForm });
      const initData = await initRes.json();
      if (!initRes.ok || !initData.success) {
        throw new Error(initData.msg || initData.error || 'Failed to initialize staging.');
      }

      const stagingId = initData.staging_id;
      const maxFilesPerChunk = 15;
      const maxBytesPerChunk = 5 * 1024 * 1024;
      let idx = 0;

      while (idx < selectedJsonFiles.length) {
        const chunk = [];
        let chunkBytes = 0;
        while (idx < selectedJsonFiles.length && chunk.length < maxFilesPerChunk) {
          const item = selectedJsonFiles[idx];
          if (chunk.length > 0 && chunkBytes + item.file.size > maxBytesPerChunk) {
            break;
          }
          chunk.push(item);
          chunkBytes += item.file.size;
          idx++;
        }

        const chunkForm = new FormData();
        chunkForm.append('action', 'upload_chunk');
        chunkForm.append('staging_id', stagingId);
        chunkForm.append('csrf_token', csrfToken);
        chunk.forEach(item => {
          chunkForm.append('files[]', item.file, item.file.name);
          chunkForm.append('relpaths[]', item.relPath || item.file.name);
        });

        const upRes = await fetch(apiUrl, { method: 'POST', body: chunkForm });
        const upData = await upRes.json();
        if (!upRes.ok || !upData.success) {
          throw new Error(upData.msg || upData.error || 'Chunk upload failed.');
        }

        const pct = Math.round((idx / selectedJsonFiles.length) * 100);
        stageMessage.textContent = `Uploading folder files to staging (${idx} / ${selectedJsonFiles.length})...`;
        stagePercent.textContent = `${pct}%`;
        stageBar.style.width = `${pct}%`;
      }

      stageMessage.textContent = 'Dispatching background import worker...';
      const startForm = new FormData();
      startForm.append('action', 'start_job');
      startForm.append('staging_id', stagingId);
      startForm.append('source_label', folderDisplayName);
      startForm.append('import_mode', mode);
      startForm.append('type_map', JSON.stringify(mode === 'custom' ? collectCustomTypeMap() : {}));
      startForm.append('collection_id', collectionSelect.value);
      startForm.append('new_collection_name', newCollectionName.value.trim());
      startForm.append('csrf_token', csrfToken);

      const startRes = await fetch(apiUrl, { method: 'POST', body: startForm });
      const startData = await startRes.json();
      if (!startRes.ok || !startData.success) {
        throw new Error(startData.msg || startData.error || 'Could not start background job.');
      }

      stageProgress.classList.add('hidden');
      showBanner(
        `Background job #${startData.job_id} started (${startData.total_files} files). You may now close or navigate away from this page.`,
        'success'
      );

      selectedJsonFiles = [];
      folderInput.value = '';
      selectionSummary.classList.add('hidden');
      await refreshJobs();
    } catch (err) {
      stageProgress.classList.add('hidden');
      showBanner(err.message || 'Failed to start background import.', 'error');
      startBtn.disabled = selectedJsonFiles.length === 0;
    } finally {
      isUploading = false;
    }
  }

  function renderStatusBadge(status) {
    const map = {
      pending: 'bg-amber-50 text-amber-700 border-amber-200',
      running: 'bg-indigo-50 text-indigo-700 border-indigo-200',
      completed: 'bg-emerald-50 text-emerald-700 border-emerald-200',
      completed_with_errors: 'bg-amber-50 text-amber-800 border-amber-300',
      failed: 'bg-rose-50 text-rose-700 border-rose-200',
      cancelled: 'bg-slate-100 text-slate-700 border-slate-300',
      imported: 'bg-emerald-50 text-emerald-700 border-emerald-200',
      duplicate_skipped: 'bg-amber-50 text-amber-700 border-amber-200'
    };
    const cls = map[status] || 'bg-slate-100 text-slate-700 border-slate-200';
    return `<span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold border ${cls}">${escapeHtml(status.replace(/_/g, ' '))}</span>`;
  }

  function renderJobsTable(jobs) {
    if (!Array.isArray(jobs) || jobs.length === 0) {
      jobsContainer.innerHTML = '<div class="p-8 text-center text-xs text-slate-500">No GPT-EL bulk import jobs have been run yet.</div>';
      stopPolling();
      return;
    }

    const hasActive = jobs.some(j => j.status === 'pending' || j.status === 'running');
    if (hasActive) {
      startPolling();
      pollIndicator.classList.remove('hidden');
    } else {
      stopPolling();
      pollIndicator.classList.add('hidden');
    }

    const rows = jobs.map(job => {
      const total = parseInt(job.total_files || 0, 10);
      const processed = parseInt(job.processed_files || 0, 10);
      const pct = total > 0 ? Math.min(100, Math.round((processed / total) * 100)) : 0;
      const isRunning = job.status === 'pending' || job.status === 'running';
      const reportJsonUrl = `${apiUrl}?action=download_report&job_id=${encodeURIComponent(job.id)}&format=json`;
      const reportCsvUrl = `${apiUrl}?action=download_report&job_id=${encodeURIComponent(job.id)}&format=csv`;

      return `
        <tr class="border-b border-slate-100 hover:bg-slate-50/75">
          <td class="px-4 py-3 font-mono font-semibold text-slate-700">#${escapeHtml(job.id)}</td>
          <td class="px-4 py-3">
            <div class="font-semibold text-slate-900">${escapeHtml(job.source_label)}</div>
            <div class="text-[11px] text-slate-500">Mode: <code>${escapeHtml(job.import_mode)}</code> • ${escapeHtml(job.created_at || '')}</div>
            ${job.current_file && isRunning ? `<div class="text-[11px] text-indigo-600 mt-0.5 truncate max-w-xs">Processing: ${escapeHtml(job.current_file)}</div>` : ''}
          </td>
          <td class="px-4 py-3">${renderStatusBadge(job.status)}</td>
          <td class="px-4 py-3 min-w-[160px]">
            <div class="flex items-center justify-between text-[11px] text-slate-600 mb-1">
              <span>${processed} / ${total} files</span>
              <span class="font-mono">${pct}%</span>
            </div>
            <div class="w-full bg-slate-100 rounded-full h-2 overflow-hidden">
              <div class="${job.status === 'failed' ? 'bg-rose-500' : (isRunning ? 'bg-indigo-600' : 'bg-emerald-600')} h-2 rounded-full transition-all" style="width: ${pct}%"></div>
            </div>
          </td>
          <td class="px-4 py-3 text-[11px] text-slate-600 space-y-0.5">
            <div>Texts: <strong class="text-slate-900">${escapeHtml(job.texts_created)}</strong> • Entities: <strong class="text-slate-900">${escapeHtml(job.entities_created)}</strong> • Variants: <strong class="text-slate-900">${escapeHtml(job.variants_created)}</strong></div>
            <div>Annotations: <strong class="text-slate-900">${escapeHtml(job.annotations_created)}</strong> • Suggestions: <strong class="text-slate-900">${escapeHtml(job.nils_staged)}</strong> • Duplicates skipped: <strong class="text-amber-700">${escapeHtml(job.skipped_files)}</strong>${parseInt(job.failed_files || 0, 10) > 0 ? ` • Failed: <strong class="text-rose-700">${escapeHtml(job.failed_files)}</strong>` : ''}</div>
          </td>
          <td class="px-4 py-3 text-right whitespace-nowrap space-x-1">
            <button type="button" data-action="details" data-job-id="${escapeHtml(job.id)}" class="px-2.5 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 text-slate-700 text-[11px] font-semibold cursor-pointer">
              Details
            </button>
            ${isRunning ? `
              <button type="button" data-action="cancel" data-job-id="${escapeHtml(job.id)}" class="px-2.5 py-1 rounded-lg bg-rose-50 hover:bg-rose-100 text-rose-700 border border-rose-200 text-[11px] font-semibold cursor-pointer">
                Cancel
              </button>
            ` : `
              <a href="${reportJsonUrl}" class="inline-block px-2.5 py-1 rounded-lg bg-indigo-50 hover:bg-indigo-100 text-indigo-700 border border-indigo-200 text-[11px] font-semibold">JSON</a>
              <a href="${reportCsvUrl}" class="inline-block px-2.5 py-1 rounded-lg bg-emerald-50 hover:bg-emerald-100 text-emerald-700 border border-emerald-200 text-[11px] font-semibold">CSV</a>
            `}
          </td>
        </tr>
      `;
    }).join('');

    jobsContainer.innerHTML = `
      <table class="w-full text-left border-collapse text-xs">
        <thead>
          <tr class="bg-slate-50 border-b border-slate-200 text-slate-500 font-bold uppercase tracking-wider text-[11px]">
            <th class="px-4 py-3">Job</th>
            <th class="px-4 py-3">Folder & mode</th>
            <th class="px-4 py-3">Status</th>
            <th class="px-4 py-3">Progress</th>
            <th class="px-4 py-3">Graph summary</th>
            <th class="px-4 py-3 text-right">Actions & reports</th>
          </tr>
        </thead>
        <tbody>${rows}</tbody>
      </table>
    `;
  }

  async function refreshJobs() {
    try {
      const res = await fetch(`${apiUrl}?action=status`);
      const data = await res.json();
      if (data && data.success) {
        renderJobsTable(data.jobs);
      }
    } catch (err) {
      console.error('Failed to poll import jobs:', err);
    }
  }

  async function openJobDetails(jobId) {
    jobModalTitle.textContent = `Job #${jobId} file report`;
    jobModalBody.innerHTML = '<div class="text-slate-500 py-6 text-center"><i class="fas fa-spinner fa-spin mr-2"></i>Loading job file details...</div>';
    jobModal.classList.remove('hidden');

    try {
      const res = await fetch(`${apiUrl}?action=status&job_id=${encodeURIComponent(jobId)}`);
      const data = await res.json();
      const files = Array.isArray(data.files) ? data.files : [];
      if (files.length === 0) {
        jobModalBody.innerHTML = '<p class="text-slate-500">No file records found for this job.</p>';
        return;
      }

      const rows = files.map(f => {
        let info = '';
        if (f.status === 'imported' && f.text_prop_id) {
          info = `<a href="${escapeHtml(cfg.textViewerBase + f.text_prop_id)}" target="_blank" class="text-indigo-600 hover:underline font-semibold">Open text #${escapeHtml(f.text_prop_id)}</a>`;
        } else if (f.status === 'duplicate_skipped') {
          const dupId = f.duplicate_of_text_id ? `<a href="${escapeHtml(cfg.textViewerBase + f.duplicate_of_text_id)}" target="_blank" class="text-amber-700 underline">Text #${escapeHtml(f.duplicate_of_text_id)}</a>` : 'existing text';
          info = `${escapeHtml(f.duplicate_reason || 'Duplicate')} (${dupId})`;
        } else if (f.status === 'failed') {
          info = `<span class="text-rose-700">${escapeHtml(f.error_message || 'Error')}</span>`;
        }

        return `
          <tr class="border-b border-slate-100">
            <td class="py-2 pr-3 font-mono text-slate-800">${escapeHtml(f.filename)}</td>
            <td class="py-2 pr-3">${renderStatusBadge(f.status)}</td>
            <td class="py-2 pr-3 text-slate-600">${escapeHtml(f.annotations_count)} annos / ${escapeHtml(f.suggestions_count)} sugs</td>
            <td class="py-2 text-slate-600">${info}</td>
          </tr>
        `;
      }).join('');

      jobModalBody.innerHTML = `
        <table class="w-full text-left border-collapse text-xs">
          <thead>
            <tr class="border-b border-slate-200 text-slate-500 font-bold uppercase text-[11px]">
              <th class="py-2 pr-3">File</th>
              <th class="py-2 pr-3">Status</th>
              <th class="py-2 pr-3">Counts</th>
              <th class="py-2">Details</th>
            </tr>
          </thead>
          <tbody>${rows}</tbody>
        </table>
      `;
    } catch (err) {
      jobModalBody.innerHTML = `<p class="text-rose-600">${escapeHtml(err.message || 'Failed to load details.')}</p>`;
    }
  }

  async function cancelJob(jobId) {
    const fd = new FormData();
    fd.append('action', 'cancel');
    fd.append('job_id', String(jobId));
    fd.append('csrf_token', csrfToken);
    try {
      const res = await fetch(apiUrl, { method: 'POST', body: fd });
      const data = await res.json();
      showBanner(data.msg || 'Cancellation requested.', data.success ? 'success' : 'error');
      await refreshJobs();
    } catch (err) {
      showBanner('Failed to cancel job.', 'error');
    }
  }

  function startPolling() {
    if (pollTimer !== null) return;
    pollTimer = setInterval(refreshJobs, 2500);
  }

  function stopPolling() {
    if (pollTimer !== null) {
      clearInterval(pollTimer);
      pollTimer = null;
    }
  }

  // Event wiring.
  dropzone.addEventListener('click', () => folderInput.click());
  folderInput.addEventListener('change', () => {
    const items = Array.from(folderInput.files || []).map(f => ({
      file: f,
      relPath: f.webkitRelativePath || f.name
    }));
    updateSelectedFiles(items);
  });

  dropzone.addEventListener('dragover', e => {
    e.preventDefault();
    e.stopPropagation();
    dropzone.classList.add('border-indigo-500', 'bg-indigo-50/60');
  });
  dropzone.addEventListener('dragleave', e => {
    e.preventDefault();
    e.stopPropagation();
    dropzone.classList.remove('border-indigo-500', 'bg-indigo-50/60');
  });
  dropzone.addEventListener('drop', async e => {
    e.preventDefault();
    e.stopPropagation();
    dropzone.classList.remove('border-indigo-500', 'bg-indigo-50/60');
    const items = Array.from(e.dataTransfer.items || []);
    const entries = items.map(it => (it.webkitGetAsEntry ? it.webkitGetAsEntry() : null)).filter(Boolean);
    if (entries.length > 0) {
      const nested = await Promise.all(entries.map(ent => collectEntriesRecursive(ent)));
      updateSelectedFiles(nested.flat());
    } else if (e.dataTransfer.files && e.dataTransfer.files.length > 0) {
      const fallback = Array.from(e.dataTransfer.files).map(f => ({ file: f, relPath: f.name }));
      updateSelectedFiles(fallback);
    }
  });

  clearBtn.addEventListener('click', () => {
    selectedJsonFiles = [];
    folderInput.value = '';
    selectionSummary.classList.add('hidden');
    startBtn.disabled = true;
    hideBanner();
  });

  document.querySelectorAll('input[name="gptel_import_mode"]').forEach(radio => {
    radio.addEventListener('change', () => {
      if (getSelectedMode() === 'custom') {
        customBox.classList.remove('hidden');
      } else {
        customBox.classList.add('hidden');
      }
    });
  });

  collectionSelect.addEventListener('change', () => {
    if (collectionSelect.value === '__NEW__') {
      newCollectionWrap.classList.remove('hidden');
    } else {
      newCollectionWrap.classList.add('hidden');
    }
  });

  startBtn.addEventListener('click', startBackgroundImport);
  refreshBtn.addEventListener('click', refreshJobs);
  jobModalClose.addEventListener('click', () => jobModal.classList.add('hidden'));
  jobModal.addEventListener('click', e => {
    if (e.target === jobModal) jobModal.classList.add('hidden');
  });

  jobsContainer.addEventListener('click', e => {
    const btn = e.target.closest('button[data-action]');
    if (!btn) return;
    const action = btn.dataset.action;
    const jobId = btn.dataset.jobId;
    if (action === 'details') openJobDetails(jobId);
    if (action === 'cancel') cancelJob(jobId);
  });

  renderCustomMappingFields();
  renderJobsTable(cfg.initialJobs || []);
})();
