(function () {
	'use strict';

	const cfg = window.vsaWpmConfig || {};
	let useAjaxFallback = false;
	let activeJobId = null;
	let activeJobKind = null;
	let cancelRequested = false;
	let isTaskActive = false;
	let targetPct = 0;
	let displayPct = 0;
	let taskStartMs = 0;
	let progressTicker = null;

	window.addEventListener('beforeunload', function (e) {
		if (!isTaskActive) return;
		e.preventDefault();
		e.returnValue = 'A backup or restore operation is currently in progress. Leaving this page may interrupt it.';
		return e.returnValue;
	});

	function qs(id) {
		return document.getElementById(id);
	}

	// Fill %s, %1$s and %2$s in a translated text.
	function fillText(text) {
		const args = Array.prototype.slice.call(arguments, 1);
		let next = 0;
		return String(text).replace(/%(?:(\d)\$)?s/g, function (match, pos) {
			return String(args[pos ? pos - 1 : next++]);
		});
	}

	function setPathStatus(id, text, ok) {
		const el = qs(id);
		if (!el) return;
		el.textContent = text;
		el.classList.toggle('is-ok', !!ok);
		el.classList.toggle('is-bad', !ok);
	}

	// Top dismissible confirmation banner with smooth scroll-to-top.
	function showTopNotice(message, type) {
		const box = qs('vsa-top-notice');
		const txt = qs('vsa-top-notice-text');
		if (!box || !txt) return;
		box.classList.remove('is-success', 'is-error');
		box.classList.add(type === 'error' ? 'is-error' : 'is-success');
		txt.textContent = message;
		box.style.display = 'flex';
		box.scrollIntoView({ behavior: 'smooth', block: 'center' });
	}

	document.querySelectorAll('.vsa-top-notice-close').forEach(function (btn) {
		btn.addEventListener('click', function () {
			const parent = btn.closest('.vsa-top-notice');
			if (parent) parent.style.display = 'none';
		});
	});

	// Smart button enabling/disabling based on readiness & active running tasks.
	let credsDirty = false;
	function syncButtonStates() {
		document.querySelectorAll('.vsa-action-btn, .vsa-restore-local, .vsa-delete-local, .vsa-gd-restore-id').forEach(function (btn) {
			btn.disabled = isTaskActive;
		});

		if (!isTaskActive) {
			const upInput = qs('vsa-restore-file-input');
			const upBtn = qs('vsa-start-upload-restore');
			if (upBtn) {
				const hasValidFile = upInput && upInput.files && upInput.files.length > 0 && upInput.files[0].name.toLowerCase().endsWith('.vsabackup');
				upBtn.disabled = !hasValidFile;
			}

			const gdPathInput = qs('vsa-gdrive-restore-path');
			const gdPathBtn = qs('vsa-start-gdrive-path-restore');
			if (gdPathBtn) {
				gdPathBtn.disabled = !(gdPathInput && gdPathInput.value.trim().length > 0);
			}
		}

		const valBtn = qs('vsa-validate-backup-path');
		const customPath = qs('vsa-backup-custom-path');
		if (valBtn && customPath) {
			valBtn.disabled = isTaskActive || (customPath.value.trim().length === 0);
		}

		const cidInput = qs('vsa-gd-client-id');
		const saveCredsBtn = qs('vsa-gd-save-creds');
		if (saveCredsBtn && cidInput) {
			saveCredsBtn.disabled = isTaskActive || (cidInput.value.trim().length === 0);
		}

		const connectBtn = qs('vsa-gd-connect');
		if (connectBtn && credsDirty) {
			connectBtn.disabled = true;
		}

		const schedCard = qs('vsa-schedule-card');
		const schedEnabled = qs('vsa-sched-enabled');
		const schedSave = qs('vsa-save-schedule-btn');
		if (schedCard && schedEnabled) {
			const gdReady = schedCard.dataset.gdriveConnected === '1';
			schedEnabled.disabled = !gdReady || isTaskActive;
			if (schedSave) schedSave.disabled = !gdReady || isTaskActive;
			['vsa-sched-freq', 'vsa-sched-folder', 'vsa-sched-retention'].forEach(function (id) {
				const el = qs(id);
				if (el) el.disabled = !gdReady || !schedEnabled.checked || isTaskActive;
			});
		}
	}

	async function apiRequest(route, method = 'GET', payload = null) {
		if (!useAjaxFallback && cfg.restUrl) {
			try {
				let url = cfg.restUrl + route;
				const opts = {
					method: method,
					credentials: 'same-origin',
					cache: 'no-store',
					headers: { 'X-WP-Nonce': cfg.restNonce }
				};
				if (method === 'GET' && payload) {
					const sp = new URLSearchParams(payload);
					url += '?' + sp.toString();
				} else if (payload !== null) {
					opts.headers['Content-Type'] = 'application/json';
					opts.body = JSON.stringify(payload);
				}

				const res = await fetch(url, opts);
				const ct = res.headers.get('content-type') || '';
				if (ct.includes('application/json')) {
					const data = await res.json();
					if (!res.ok) {
						if (res.status === 404 || res.status === 401) {
							useAjaxFallback = true;
							return apiRequest(route, method, payload);
						}
						throw new Error(data.message || ('HTTP ' + res.status));
					}
					return data;
				}
				useAjaxFallback = true;
			} catch (err) {
				if (!useAjaxFallback) {
					useAjaxFallback = true;
					return apiRequest(route, method, payload);
				}
				throw err;
			}
		}

		// Fallback via admin-ajax.php
		const form = new FormData();
		form.append('action', 'vsa_wpm_dispatch');
		form.append('nonce', cfg.ajaxNonce);
		form.append('route', route);
		if (payload !== null) {
			form.append('payload', JSON.stringify(payload));
		}

		const res = await fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: form
		});
		const ajaxCt = res.headers.get('content-type') || '';
		if (!ajaxCt.includes('application/json')) {
			const txt = await res.text();
			throw new Error('Server returned non-JSON response (HTTP ' + res.status + '): ' + txt.replace(/<[^>]+>/g, ' ').trim().slice(0, 180));
		}
		const json = await res.json();
		if (!json.success) {
			throw new Error((json.data && json.data.message) ? json.data.message : 'Request failed');
		}
		return json.data;
	}

	async function uploadChunk(makeFormData) {
		if (!useAjaxFallback && cfg.restUrl) {
			try {
				const res = await fetch(cfg.restUrl + '/restore/upload-chunk', {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'X-WP-Nonce': cfg.restNonce },
					body: makeFormData()
				});
				const ct = res.headers.get('content-type') || '';
				if (ct.includes('application/json')) {
					const data = await res.json();
					if (!res.ok) {
						throw new Error(data.message || ('Upload HTTP ' + res.status));
					}
					return data;
				}
				useAjaxFallback = true;
			} catch (err) {
				if (!useAjaxFallback) {
					useAjaxFallback = true;
					return uploadChunk(makeFormData);
				}
				throw err;
			}
		}

		const fd = makeFormData();
		fd.append('action', 'vsa_wpm_dispatch');
		fd.append('nonce', cfg.ajaxNonce);
		fd.append('route', '/restore/upload-chunk');

		const res = await fetch(cfg.ajaxUrl, {
			method: 'POST',
			credentials: 'same-origin',
			body: fd
		});
		const ajaxCt = res.headers.get('content-type') || '';
		if (!ajaxCt.includes('application/json')) {
			const txt = await res.text();
			throw new Error('Upload chunk failed (HTTP ' + res.status + '): ' + txt.replace(/<[^>]+>/g, ' ').trim().slice(0, 180));
		}
		const json = await res.json();
		if (!json.success) {
			throw new Error((json.data && json.data.message) ? json.data.message : 'Chunk upload failed');
		}
		return json.data;
	}

	// Tabs navigation
	function switchTab(tabName) {
		document.querySelectorAll('.vsa-tabs .nav-tab').forEach(function (el) {
			el.classList.toggle('nav-tab-active', el.dataset.tab === tabName);
		});
		document.querySelectorAll('.vsa-tab-panel').forEach(function (panel) {
			panel.classList.toggle('is-active', panel.id === 'vsa-tab-' + tabName);
		});
		if (tabName === 'restore') {
			loadLocalBackups();
		}
	}

	document.querySelectorAll('.vsa-tabs .nav-tab, .vsa-goto-tab').forEach(function (el) {
		el.addEventListener('click', function (e) {
			e.preventDefault();
			switchTab(el.dataset.tab);
		});
	});

	// Job UI helpers
	function formatElapsed(ms) {
		const sec = Math.max(0, Math.floor(ms / 1000));
		const m = Math.floor(sec / 60);
		const s = sec % 60;
		return m + ':' + (s < 10 ? '0' : '') + s;
	}

	function stopProgressTicker() {
		if (progressTicker) {
			clearInterval(progressTicker);
			progressTicker = null;
		}
		isTaskActive = false;
		const bar = qs('vsa-progress-bar');
		if (bar) bar.classList.remove('is-running');
		syncButtonStates();
	}

	function startProgressTicker() {
		stopProgressTicker();
		isTaskActive = true;
		syncButtonStates();
		taskStartMs = Date.now();
		const bar = qs('vsa-progress-bar');
		if (bar) bar.classList.add('is-running');

		progressTicker = setInterval(function () {
			if (!isTaskActive) return;
			const ceiling = Math.min(99.4, targetPct + 3.5);
			if (displayPct < targetPct) {
				displayPct = Math.min(targetPct, displayPct + Math.max(0.35, (targetPct - displayPct) * 0.35));
			} else if (displayPct < ceiling) {
				displayPct = Math.min(ceiling, displayPct + 0.08);
			}
			const shown = displayPct.toFixed(1);
			qs('vsa-progress-bar').style.width = shown + '%';
			qs('vsa-job-percent').textContent = shown + '% (' + formatElapsed(Date.now() - taskStartMs) + ')';
		}, 250);
	}

	function setTargetProgress(pct) {
		const val = Math.max(0, Math.min(100, parseFloat(pct) || 0));
		if (val > targetPct) {
			targetPct = val;
		}
		if (val >= 100) {
			displayPct = 100;
			qs('vsa-progress-bar').style.width = '100%';
			qs('vsa-job-percent').textContent = '100% (' + formatElapsed(Date.now() - taskStartMs) + ')';
		}
	}

	function showJobPanel(title) {
		targetPct = 0;
		displayPct = 0;
		qs('vsa-job-panel').style.display = 'block';
		qs('vsa-job-title').textContent = title;
		qs('vsa-job-percent').textContent = '0.0% (0:00)';
		qs('vsa-progress-bar').style.width = '0%';
		qs('vsa-job-message').textContent = '';
		qs('vsa-job-logs').textContent = '';
		qs('vsa-download-result').style.display = 'none';
		qs('vsa-cancel-job').style.display = 'inline-block';
		qs('vsa-cancel-job').disabled = false;
		startProgressTicker();
	}

	function renderJobState(job) {
		const pct = Math.max(0, Math.min(100, parseFloat(job.progress || 0)));
		setTargetProgress(pct);
		qs('vsa-job-message').textContent = job.message || '';

		if (Array.isArray(job.logs)) {
			qs('vsa-job-logs').textContent = job.logs.map(function (l) {
				return '[' + l.time + '] [' + l.level.toUpperCase() + '] ' + l.text;
			}).join('\n');
			qs('vsa-job-logs').scrollTop = qs('vsa-job-logs').scrollHeight;
		}

		if (job.status === 'completed') {
			stopProgressTicker();
			setTargetProgress(100);
			qs('vsa-cancel-job').style.display = 'none';
			if (job.result && job.result.download_url) {
				const dl = qs('vsa-download-result');
				dl.href = job.result.download_url;
				dl.style.display = 'inline-block';
			}
			loadLocalBackups();
			showTopNotice(job.message || 'Operation completed successfully!', 'success');
		} else if (job.status === 'failed' || job.status === 'cancelled') {
			stopProgressTicker();
			qs('vsa-cancel-job').style.display = 'none';
			showTopNotice(job.message || 'Operation stopped.', 'error');
		}
	}

	async function runJobLoop(jobId, kind) {
		activeJobId = jobId;
		activeJobKind = kind;
		cancelRequested = false;
		const stepRoute = (kind === 'backup') ? '/backup/step' : '/restore/step';
		let retries = 0;

		while (!cancelRequested) {
			try {
				const job = await apiRequest(stepRoute, 'POST', { job_id: jobId });
				retries = 0;
				renderJobState(job);
				if (job.status !== 'running') {
					activeJobId = null;
					stopProgressTicker();
					break;
				}
			} catch (err) {
				retries += 1;
				if (retries > 4) {
					stopProgressTicker();
					qs('vsa-job-message').textContent = 'Error: ' + err.message;
					qs('vsa-cancel-job').style.display = 'none';
					activeJobId = null;
					break;
				}
				await new Promise(function (r) { setTimeout(r, retries * 1500); });
			}
		}
	}

	if (qs('vsa-cancel-job')) {
		qs('vsa-cancel-job').addEventListener('click', async function () {
			if (!activeJobId) return;
			cancelRequested = true;
			stopProgressTicker();
			qs('vsa-cancel-job').disabled = true;
			try {
				const res = await apiRequest('/backup/cancel', 'POST', { job_id: activeJobId });
				renderJobState(res);
			} catch (err) {
				qs('vsa-job-message').textContent = err.message;
			}
			activeJobId = null;
		});
	}

	// Destination radio toggle
	document.querySelectorAll('input[name="vsa_file_dest"]').forEach(function (radio) {
		radio.addEventListener('change', function () {
			qs('vsa-server-path-box').style.display = (this.value === 'server') ? 'block' : 'none';
			qs('vsa-reset-backup-path').style.display = (this.value === 'server') ? 'inline-block' : 'none';
		});
	});

	function gatherBackupOptions() {
		const excludePaths = (qs('vsa-exclude-paths') ? qs('vsa-exclude-paths').value : '')
			.split('\n').map(function (s) { return s.trim(); }).filter(Boolean);
		const excludeTables = [];
		document.querySelectorAll('.vsa-exclude-table:checked').forEach(function (cb) {
			excludeTables.push(cb.value);
		});
		return {
			compression: qs('vsa-opt-compression').checked ? 1 : 0,
			exclude_cache: qs('vsa-opt-exclude-cache').checked ? 1 : 0,
			exclude_inactive_themes: qs('vsa-opt-exclude-themes').checked ? 1 : 0,
			exclude_inactive_plugins: qs('vsa-opt-exclude-plugins').checked ? 1 : 0,
			exclude_paths: excludePaths,
			exclude_tables: excludeTables
		};
	}

	// Start Simple File Backup
	if (qs('vsa-start-file-backup')) {
		qs('vsa-start-file-backup').addEventListener('click', async function () {
			const destEl = document.querySelector('input[name="vsa_file_dest"]:checked');
			const destination = destEl ? destEl.value : 'download';
			const payload = Object.assign(gatherBackupOptions(), {
				mode: 'file',
				destination: destination,
				storage_path: destination === 'server' ? qs('vsa-backup-custom-path').value.trim() : ''
			});

			showJobPanel('File Backup (.vsabackup)');
			qs('vsa-job-message').textContent = cfg.i18n.startingBackup;
			try {
				const job = await apiRequest('/backup/start', 'POST', payload);
				renderJobState(job);
				await runJobLoop(job.id, 'backup');
			} catch (err) {
				stopProgressTicker();
				qs('vsa-job-message').textContent = 'Error: ' + err.message;
				qs('vsa-cancel-job').style.display = 'none';
			}
		});
	}

	// Start Google Drive Backup
	if (qs('vsa-start-gdrive-backup')) {
		qs('vsa-start-gdrive-backup').addEventListener('click', async function () {
			const payload = Object.assign(gatherBackupOptions(), {
				mode: 'gdrive',
				destination: 'gdrive',
				gdrive_folder_path: qs('vsa-gdrive-backup-folder').value.trim()
			});

			showJobPanel('Google Drive Backup (.vsabackup)');
			qs('vsa-job-message').textContent = cfg.i18n.startingBackup;
			try {
				const job = await apiRequest('/backup/start', 'POST', payload);
				renderJobState(job);
				await runJobLoop(job.id, 'backup');
			} catch (err) {
				stopProgressTicker();
				qs('vsa-job-message').textContent = 'Error: ' + err.message;
				qs('vsa-cancel-job').style.display = 'none';
			}
		});
	}

	// Validate custom server paths
	async function validatePath(inputId, msgId) {
		const path = qs(inputId).value.trim();
		try {
			const res = await apiRequest('/backups/validate-path', 'POST', { path: path });
			const text = cfg.i18n.pathVerified + ' ' + (res.outside ? cfg.i18n.pathOutside + ' ' : '') + fillText(cfg.i18n.pathStored, res.path);
			setPathStatus(msgId, text, true);
			showTopNotice(text, 'success');
		} catch (err) {
			setPathStatus(msgId, err.message, false);
			showTopNotice(err.message, 'error');
		}
	}

	if (qs('vsa-validate-backup-path')) {
		qs('vsa-validate-backup-path').addEventListener('click', function () {
			validatePath('vsa-backup-custom-path', 'vsa-path-status-msg');
		});
	}
	if (qs('vsa-set-validate-path')) {
		qs('vsa-set-validate-path').addEventListener('click', function () {
			validatePath('vsa-set-storage-path', 'vsa-set-path-msg');
		});
	}

	// Reset to default path
	if (qs('vsa-reset-backup-path')) {
		qs('vsa-reset-backup-path').addEventListener('click', function () {
			qs('vsa-backup-custom-path').value = cfg.activeDir;
			setPathStatus('vsa-path-status-msg', fillText(cfg.i18n.pathReset, cfg.activeDir), true);
			syncButtonStates();
		});
	}
	if (qs('vsa-set-reset-path')) {
		qs('vsa-set-reset-path').addEventListener('click', function () {
			qs('vsa-set-storage-path').value = '';
			setPathStatus('vsa-set-path-msg', fillText(cfg.i18n.settingsPathReset, cfg.defaultDir), true);
		});
	}

	// Dropzone + Chunked Upload Restore
	const fileInput = qs('vsa-restore-file-input');
	const dropzone = qs('vsa-dropzone');
	if (dropzone && fileInput) {
		dropzone.addEventListener('dragover', function (e) {
			e.preventDefault();
			dropzone.classList.add('is-dragover');
		});
		dropzone.addEventListener('dragleave', function () {
			dropzone.classList.remove('is-dragover');
		});
		dropzone.addEventListener('drop', function (e) {
			e.preventDefault();
			dropzone.classList.remove('is-dragover');
			if (e.dataTransfer.files && e.dataTransfer.files.length) {
				fileInput.files = e.dataTransfer.files;
				qs('vsa-selected-file-label').textContent = e.dataTransfer.files[0].name;
				syncButtonStates();
			}
		});
		fileInput.addEventListener('change', function () {
			if (fileInput.files && fileInput.files.length) {
				qs('vsa-selected-file-label').textContent = fileInput.files[0].name;
			}
			syncButtonStates();
		});
	}

	if (qs('vsa-start-upload-restore')) {
		qs('vsa-start-upload-restore').addEventListener('click', async function () {
			if (!fileInput || !fileInput.files || !fileInput.files.length) {
				alert(cfg.i18n.selectFileFirst);
				return;
			}
			const file = fileInput.files[0];
			if (!file.name.toLowerCase().endsWith('.vsabackup')) {
				alert(cfg.i18n.invalidExtension);
				return;
			}
			if (!confirm(cfg.i18n.confirmRestore)) return;

			const chunkSize = Math.max(512 * 1024, parseInt(cfg.chunkSize, 10) || (2 * 1024 * 1024));
			const totalChunks = Math.max(1, Math.ceil(file.size / chunkSize));
			const uploadId = 'up-' + Date.now() + '-' + Math.random().toString(36).slice(2, 10);

			showJobPanel('Restore from Uploaded .vsabackup');
			qs('vsa-job-message').textContent = cfg.i18n.uploadingChunks;

			try {
				for (let i = 0; i < totalChunks; i++) {
					const start = i * chunkSize;
					const end = Math.min(file.size, start + chunkSize);
					const sliceBlob = file.slice(start, end);
					const makeFd = function () {
						const fd = new FormData();
						fd.append('upload_id', uploadId);
						fd.append('chunk_index', String(i));
						fd.append('total_chunks', String(totalChunks));
						fd.append('chunk', sliceBlob, file.name);
						return fd;
					};

					await uploadChunk(makeFd);
					const pct = ((i + 1) / totalChunks) * 20;
					setTargetProgress(pct);
					qs('vsa-job-message').textContent = 'Uploaded chunk ' + (i + 1) + ' / ' + totalChunks;
				}

				qs('vsa-job-message').textContent = cfg.i18n.startingRestore;
				const job = await apiRequest('/restore/start', 'POST', {
					source: 'upload',
					upload_id: uploadId
				});
				renderJobState(job);
				await runJobLoop(job.id, 'restore');
			} catch (err) {
				stopProgressTicker();
				qs('vsa-job-message').textContent = 'Error: ' + err.message;
				qs('vsa-cancel-job').style.display = 'none';
			}
		});
	}

	// Local Server Backups List
	async function loadLocalBackups() {
		const container = qs('vsa-local-backups-container');
		if (!container) return null;

		try {
			const data = await apiRequest('/backups', 'GET');
			if (qs('vsa-local-backups-dir')) qs('vsa-local-backups-dir').textContent = data.directory;
			if (!data.backups || !data.backups.length) {
				container.innerHTML = '<p>' + escapeHtml(cfg.i18n.noBackups) + '</p>';
				return data;
			}
			let html = '<table class="widefat striped"><thead><tr><th>File</th><th>Folder</th><th>Size</th><th>Modified</th><th>Actions</th></tr></thead><tbody>';
			data.backups.forEach(function (b) {
				const mb = (b.size / (1024 * 1024)).toFixed(2) + ' MB';
				html += '<tr>' +
					'<td class="vsa-break"><code>' + escapeHtml(b.name) + '</code></td>' +
					'<td class="vsa-break">' + escapeHtml(b.directory) + '</td>' +
					'<td>' + escapeHtml(mb) + '</td>' +
					'<td>' + escapeHtml(b.modified_text) + '</td>' +
					'<td>' +
					'<a class="button button-small" href="' + escapeAttr(b.download_url) + '">Download</a> ' +
					'<button type="button" class="button button-small button-primary vsa-restore-local" data-file="' + escapeAttr(b.name) + '">Restore</button> ' +
					'<button type="button" class="button button-small button-link-delete vsa-delete-local" data-file="' + escapeAttr(b.name) + '">Delete</button>' +
					'</td></tr>';
			});
			html += '</tbody></table>';
			container.innerHTML = html;

			container.querySelectorAll('.vsa-restore-local').forEach(function (btn) {
				btn.addEventListener('click', async function () {
					if (!confirm(cfg.i18n.confirmRestore)) return;
					showJobPanel('Restore Server Backup: ' + btn.dataset.file);
					try {
						const job = await apiRequest('/restore/start', 'POST', {
							source: 'server',
							file: btn.dataset.file
						});
						renderJobState(job);
						await runJobLoop(job.id, 'restore');
					} catch (err) {
						stopProgressTicker();
						qs('vsa-job-message').textContent = 'Error: ' + err.message;
					}
				});
			});

			container.querySelectorAll('.vsa-delete-local').forEach(function (btn) {
				btn.addEventListener('click', async function () {
					if (!confirm(cfg.i18n.confirmDelete)) return;
					try {
						await apiRequest('/backups/delete', 'POST', { file: btn.dataset.file });
						loadLocalBackups();
						showTopNotice('Deleted backup file: ' + btn.dataset.file, 'success');
					} catch (err) {
						showTopNotice(err.message, 'error');
					}
				});
			});
			syncButtonStates();
			return data;
		} catch (err) {
			container.innerHTML = '<p>Error: ' + escapeHtml(err.message) + '</p>';
			return null;
		}
	}

	if (qs('vsa-refresh-local-backups')) {
		qs('vsa-refresh-local-backups').addEventListener('click', async function () {
			const btn = qs('vsa-refresh-local-backups');
			const label = btn.textContent;
			btn.disabled = true;
			btn.textContent = cfg.i18n.refreshing;
			setPathStatus('vsa-refresh-msg', '', true);
			const data = await loadLocalBackups();
			btn.disabled = false;
			btn.textContent = label;
			if (data) {
				setPathStatus('vsa-refresh-msg', fillText(cfg.i18n.refreshed, data.checked_at, data.backups.length), true);
			}
		});
	}

	// Google Drive Restore (by path or browser)
	if (qs('vsa-start-gdrive-path-restore')) {
		qs('vsa-start-gdrive-path-restore').addEventListener('click', async function () {
			const path = qs('vsa-gdrive-restore-path').value.trim();
			if (!path) return;
			if (!confirm(cfg.i18n.confirmRestore)) return;
			showJobPanel('Restore from Google Drive');
			try {
				const job = await apiRequest('/restore/start', 'POST', {
					source: 'gdrive',
					gdrive_path: path
				});
				renderJobState(job);
				await runJobLoop(job.id, 'restore');
			} catch (err) {
				stopProgressTicker();
				qs('vsa-job-message').textContent = 'Error: ' + err.message;
			}
		});
	}

	async function browseGDriveFolder(folderPath) {
		const listBox = qs('vsa-gdrive-file-list');
		if (!listBox) return;
		listBox.innerHTML = '<p>Loading Google Drive folder...</p>';
		try {
			const data = await apiRequest('/gdrive/list', 'GET', { path: folderPath });
			let html = '';
			if (data.folders && data.folders.length) {
				data.folders.forEach(function (f) {
					html += '<div style="margin:4px 0;"><button type="button" class="button button-small vsa-gd-open-folder" data-path="' + escapeAttr(f.path) + '">&#128193; ' + escapeHtml(f.name) + '</button></div>';
				});
			}
			if (data.files && data.files.length) {
				html += '<table class="widefat striped"><thead><tr><th>Backup File</th><th>Size</th><th>Action</th></tr></thead><tbody>';
				data.files.forEach(function (f) {
					const mb = (f.size / (1024 * 1024)).toFixed(2) + ' MB';
					html += '<tr><td><code>' + escapeHtml(f.name) + '</code></td><td>' + escapeHtml(mb) + '</td><td>' +
						'<button type="button" class="button button-small button-primary vsa-gd-restore-id" data-id="' + escapeAttr(f.id) + '" data-path="' + escapeAttr(f.path) + '">Restore</button>' +
						'</td></tr>';
				});
				html += '</tbody></table>';
			} else if (!data.folders || !data.folders.length) {
				html += '<p>No .vsabackup files found in <code>' + escapeHtml(data.path) + '</code>.</p>';
			}
			listBox.innerHTML = html;

			listBox.querySelectorAll('.vsa-gd-open-folder').forEach(function (btn) {
				btn.addEventListener('click', function () {
					qs('vsa-gdrive-browse-folder').value = btn.dataset.path;
					browseGDriveFolder(btn.dataset.path);
				});
			});
			listBox.querySelectorAll('.vsa-gd-restore-id').forEach(function (btn) {
				btn.addEventListener('click', async function () {
					if (!confirm(cfg.i18n.confirmRestore)) return;
					showJobPanel('Restore from Google Drive: ' + btn.dataset.path);
					try {
						const job = await apiRequest('/restore/start', 'POST', {
							source: 'gdrive',
							gdrive_file_id: btn.dataset.id,
							gdrive_path: btn.dataset.path
						});
						renderJobState(job);
						await runJobLoop(job.id, 'restore');
					} catch (err) {
						stopProgressTicker();
						qs('vsa-job-message').textContent = 'Error: ' + err.message;
					}
				});
			});
		} catch (err) {
			listBox.innerHTML = '<p style="color:#b32d2e;">' + escapeHtml(err.message) + '</p>';
		}
	}

	if (qs('vsa-gdrive-browse-btn')) {
		qs('vsa-gdrive-browse-btn').addEventListener('click', function () {
			browseGDriveFolder(qs('vsa-gdrive-browse-folder').value.trim());
		});
	}

	// Copy Redirect URI helper
	if (qs('vsa-copy-redirect-uri')) {
		qs('vsa-copy-redirect-uri').addEventListener('click', function () {
			const codeEl = qs('vsa-redirect-uri-code');
			const uri = codeEl ? codeEl.textContent.trim() : '';
			if (!uri) return;
			if (navigator.clipboard && navigator.clipboard.writeText) {
				navigator.clipboard.writeText(uri).then(function () {
					qs('vsa-copy-redirect-uri').textContent = 'Copied!';
					showTopNotice('Redirect URI copied to clipboard! Paste it under Authorized redirect URIs in Google Cloud.', 'success');
					setTimeout(function () { qs('vsa-copy-redirect-uri').textContent = 'Copy Redirect URI'; }, 2000);
				});
			}
		});
	}

	// Import Google Cloud OAuth client_secret_*.json file
	if (qs('vsa-gd-json-file')) {
		qs('vsa-gd-json-file').addEventListener('change', function () {
			const input = qs('vsa-gd-json-file');
			if (!input.files || !input.files.length) return;
			const reader = new FileReader();
			reader.onload = function (ev) {
				try {
					const parsed = JSON.parse(String(ev.target.result || '{}'));
					const creds = parsed.web || parsed.installed || parsed;
					if (!creds || !creds.client_id || !creds.client_secret) {
						throw new Error('Invalid Google OAuth JSON file: missing client_id or client_secret.');
					}
					qs('vsa-gd-client-id').value = String(creds.client_id).trim();
					qs('vsa-gd-client-secret').value = String(creds.client_secret).trim();
					credsDirty = true;
					syncButtonStates();

					const expectedUri = qs('vsa-redirect-uri-code') ? qs('vsa-redirect-uri-code').textContent.trim() : '';
					const uris = Array.isArray(creds.redirect_uris) ? creds.redirect_uris : [];
					if (expectedUri && uris.length > 0 && uris.indexOf(expectedUri) === -1) {
						showTopNotice('Credentials loaded from JSON, but notice your Authorized Redirect URI in Google Cloud does not list ' + expectedUri + ' yet.', 'error');
					} else {
						showTopNotice('Google OAuth JSON imported! Click "Save Credentials" below, then "Connect with Google".', 'success');
					}
				} catch (err) {
					showTopNotice(err.message || 'Could not parse OAuth JSON file.', 'error');
				}
			};
			reader.readAsText(input.files[0]);
		});
	}

	// Google Drive Credentials & OAuth
	['vsa-gd-client-id', 'vsa-gd-client-secret'].forEach(function (id) {
		const el = qs(id);
		if (el) {
			el.addEventListener('input', function () {
				credsDirty = true;
				syncButtonStates();
			});
		}
	});
	['vsa-gdrive-restore-path', 'vsa-backup-custom-path'].forEach(function (id) {
		const el = qs(id);
		if (el) el.addEventListener('input', syncButtonStates);
	});
	if (qs('vsa-sched-enabled')) {
		qs('vsa-sched-enabled').addEventListener('change', syncButtonStates);
	}

	if (qs('vsa-gd-save-creds')) {
		qs('vsa-gd-save-creds').addEventListener('click', async function () {
			const msg = qs('vsa-gd-msg');
			try {
				await apiRequest('/gdrive/save-credentials', 'POST', {
					client_id: qs('vsa-gd-client-id').value.trim(),
					client_secret: qs('vsa-gd-client-secret').value.trim(),
					scope_mode: qs('vsa-gd-scope').value
				});
				credsDirty = false;
				msg.textContent = 'Credentials saved! You can now click "Connect with Google".';
				msg.style.color = '#005c12';
				qs('vsa-gd-connect').disabled = false;
				syncButtonStates();
				showTopNotice('Google Cloud credentials saved! Now click "Connect with Google".', 'success');
			} catch (err) {
				msg.textContent = err.message;
				msg.style.color = '#b32d2e';
				showTopNotice(err.message, 'error');
			}
		});
	}

	if (qs('vsa-gd-connect')) {
		qs('vsa-gd-connect').addEventListener('click', async function () {
			try {
				const res = await apiRequest('/gdrive/auth-url', 'GET');
				window.location.href = res.auth_url;
			} catch (err) {
				qs('vsa-gd-msg').textContent = err.message;
				qs('vsa-gd-msg').style.color = '#b32d2e';
				showTopNotice(err.message, 'error');
			}
		});
	}

	if (qs('vsa-gd-test')) {
		qs('vsa-gd-test').addEventListener('click', async function () {
			const msg = qs('vsa-gd-msg');
			try {
				const res = await apiRequest('/gdrive/test', 'POST');
				const email = res.user && res.user.emailAddress ? res.user.emailAddress : 'Connected';
				msg.textContent = 'Connection OK: ' + email;
				msg.style.color = '#005c12';
				showTopNotice('Google Drive connection verified: ' + email, 'success');
			} catch (err) {
				msg.textContent = err.message;
				msg.style.color = '#b32d2e';
				showTopNotice(err.message, 'error');
			}
		});
	}

	if (qs('vsa-gd-disconnect')) {
		qs('vsa-gd-disconnect').addEventListener('click', async function () {
			if (!confirm(cfg.i18n.confirmDisconnect)) return;
			await apiRequest('/gdrive/disconnect', 'POST');
			window.location.reload();
		});
	}

	// Save Schedule Settings
	if (qs('vsa-save-schedule-btn')) {
		qs('vsa-save-schedule-btn').addEventListener('click', async function () {
			try {
				await apiRequest('/settings/save', 'POST', {
					schedule_enabled: qs('vsa-sched-enabled').checked ? 1 : 0,
					schedule_frequency: qs('vsa-sched-freq').value,
					gdrive_folder_path: qs('vsa-sched-folder').value.trim(),
					gdrive_retention: parseInt(qs('vsa-sched-retention').value || '5', 10)
				});
				showTopNotice('Automatic Google Drive backup schedule settings saved.', 'success');
			} catch (err) {
				showTopNotice(err.message, 'error');
			}
		});
	}

	function emailFormat() {
		const el = document.querySelector('input[name="vsa_email_format"]:checked');
		return el ? el.value : 'html';
	}

	// Save General Settings
	if (qs('vsa-save-general-settings')) {
		qs('vsa-save-general-settings').addEventListener('click', async function () {
			const msg = qs('vsa-settings-msg');
			try {
				const saved = await apiRequest('/settings/save', 'POST', {
					storage_path: qs('vsa-set-storage-path').value.trim(),
					local_retention: parseInt(qs('vsa-set-local-retention').value || '5', 10),
					email_format: emailFormat(),
					email_notifications: qs('vsa-set-email-notify') && qs('vsa-set-email-notify').checked ? 1 : 0,
					notification_email: qs('vsa-set-notify-email') ? qs('vsa-set-notify-email').value.trim() : ''
				});
				// Show the new default path on the other tabs without reloading the page.
				cfg.activeDir = saved.active_dir;
				qs('vsa-set-storage-path').value = saved.settings.storage_path;
				qs('vsa-backup-custom-path').value = saved.active_dir;
				qs('vsa-default-path-text').textContent = saved.active_dir;
				setPathStatus('vsa-path-status-msg', '', true);
				setPathStatus('vsa-set-path-msg', '', true);
				msg.textContent = 'Settings saved successfully.';
				msg.style.color = '#005c12';
				showTopNotice('Storage & email notification settings saved successfully.', 'success');
			} catch (err) {
				msg.textContent = err.message;
				msg.style.color = '#b32d2e';
				showTopNotice(err.message, 'error');
			}
		});
	}

	// Send Test Notification Email
	if (qs('vsa-send-test-email')) {
		qs('vsa-send-test-email').addEventListener('click', async function () {
			const msg = qs('vsa-settings-msg');
			const btn = qs('vsa-send-test-email');
			btn.disabled = true;
			try {
				const res = await apiRequest('/settings/test-email', 'POST', {
					email_format: emailFormat(),
					notification_email: qs('vsa-set-notify-email') ? qs('vsa-set-notify-email').value.trim() : ''
				});
				const text = 'Test notification email sent to ' + (res.recipient || 'admin email') + '.';
				msg.textContent = text;
				msg.style.color = '#005c12';
				showTopNotice(text, 'success');
			} catch (err) {
				msg.textContent = err.message;
				msg.style.color = '#b32d2e';
				showTopNotice(err.message, 'error');
			} finally {
				btn.disabled = false;
			}
		});
	}

	function escapeHtml(str) {
		return String(str).replace(/[&<>"']/g, function (s) {
			return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[s];
		});
	}

	function escapeAttr(str) {
		return escapeHtml(str);
	}

	// Initial button state sync + load local backups if on Restore tab.
	syncButtonStates();
	if (qs('vsa-tab-restore') && qs('vsa-tab-restore').classList.contains('is-active')) {
		loadLocalBackups();
	}
})();
