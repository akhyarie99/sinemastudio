const projectTitleEl = document.getElementById('projectTitle');
const noticeBoxEl = document.getElementById('noticeBox');
const automationCardEl = document.getElementById('automationCard');
const queueDelaySelectEl = document.getElementById('queueDelaySelect');
const maxParallelSelectEl = document.getElementById('maxParallelSelect');
const runAllQueueBtnEl = document.getElementById('runAllQueueBtn');
const runAssistedChainBtnEl = document.getElementById('runAssistedChainBtn');
const stopQueueBtnEl = document.getElementById('stopQueueBtn');
const upscaleQualitySelectEl = document.getElementById('upscaleQualitySelect');
const upscaleDownloadAllBtnEl = document.getElementById('upscaleDownloadAllBtn');
const stopDownloadBtnEl = document.getElementById('stopDownloadBtn');
const downloadTargetHintEl = document.getElementById('downloadTargetHint');
const checkDriveBtnEl = document.getElementById('checkDriveBtn');
const driveStatusTextEl = document.getElementById('driveStatusText');
const driveAutoUploadCheckEl = document.getElementById('driveAutoUploadCheck');
const driveDeleteLocalCheckEl = document.getElementById('driveDeleteLocalCheck');
const uploadScriptNotesBtnEl = document.getElementById('uploadScriptNotesBtn');
const masterRefsCardEl = document.getElementById('masterRefsCard');
const lockSummaryEl = document.getElementById('lockSummary');
const masterButtonsEl = document.getElementById('masterButtons');
const shotsContainerEl = document.getElementById('shotsContainer');
const jsonFileInput = document.getElementById('jsonFileInput');
const togglePasteBtn = document.getElementById('togglePasteBtn');
const pasteContainer = document.getElementById('pasteContainer');
const jsonPasteBox = document.getElementById('jsonPasteBox');
const applyPasteBtn = document.getElementById('applyPasteBtn');
const clearQueueBtn = document.getElementById('clearQueueBtn');

let currentPacket = null;
let shotStatuses = {};
let drivePrefs = { autoUpload: false, deleteLocal: false };
let isAutoRunning = false;
let stopAutoRequested = false;
let isBatchDownloading = false;
let stopDownloadRequested = false;
let downloadStartedResolver = null;

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function showNotice(text, kind = 'info') {
    noticeBoxEl.className = `notice ${kind}`;
    noticeBoxEl.textContent = text;
}

function hideNotice() {
    noticeBoxEl.className = 'notice';
    noticeBoxEl.textContent = '';
}

function safeSlug(text, maxLen = 40) {
    return (text || '')
        .replace(/[^a-z0-9]+/gi, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, maxLen);
}

function safeFolderName(title) {
    const clean = safeSlug((title || 'sinema_project').toLowerCase(), 40);
    return `sinema_flow_${clean || 'video'}`;
}

function formatOrderedShotFileName(shot) {
    const pad = String(shot.index).padStart(2, '0');
    const sceneLabel = safeSlug(shot.speaker_name || shot.speaker || shot.text || '', 28);
    return sceneLabel ? `${pad}_${sceneLabel}_shot${pad}.mp4` : `${pad}_shot_${pad}.mp4`;
}

function saveDrivePrefs() {
    chrome.storage.local.set({ sinemaFlowDrivePrefs: drivePrefs });
}

function savePacketLocally(packet, resetStatuses = false) {
    currentPacket = packet;
    const payload = { sinemaFlowPacket: packet, sinemaFlowUpdatedAt: Date.now() };
    if (resetStatuses) {
        shotStatuses = {};
        payload.sinemaFlowStatuses = {};
    }
    chrome.storage.local.set(payload, renderPacket);
}

function updateShotStatus(index, status) {
    shotStatuses[String(index)] = status;
    chrome.storage.local.set({ sinemaFlowStatuses: shotStatuses }, renderPacket);
}

function downloadFile(url, filename) {
    chrome.downloads.download({ url, filename, saveAs: false }).catch(() => {
        window.open(url, '_blank');
    });
}

async function checkDriveConnection(silent = false) {
    if (!currentPacket?.studio_origin) {
        driveStatusTextEl.textContent = 'Muat paket JSON dari Sinema Studio terlebih dahulu untuk memeriksa Drive.';
        driveStatusTextEl.style.color = '#94a3b8';
        return false;
    }

    driveStatusTextEl.textContent = 'Memeriksa koneksi Google Drive...';
    driveStatusTextEl.style.color = '#94a3b8';

    const res = await chrome.runtime.sendMessage({
        type: 'CHECK_DRIVE_SESSION',
        studioOrigin: currentPacket.studio_origin,
        folderName: currentPacket.title || 'Proyek Flow',
        seriesTitle: currentPacket.series_title || null,
    });

    if (res && res.ok) {
        driveStatusTextEl.textContent = `✓ Terhubung: ${res.drive_email} (${res.folder_path})`;
        driveStatusTextEl.style.color = '#6ee7b7';
        return true;
    }

    const msg = res?.error || 'Google Drive belum terhubung di Sinema Studio.';
    driveStatusTextEl.textContent = `⚠ ${msg}`;
    driveStatusTextEl.style.color = '#fda4af';
    if (!silent) {
        showNotice(msg, 'error');
    }
    return false;
}

function buildScriptNotesText(packet) {
    const lines = [
        `JUDUL PROYEK : ${packet.title || 'Sinema Studio'}`,
        packet.series_title ? `SERI VIDEO   : ${packet.series_title}` : null,
        `RASIO        : ${packet.aspect_ratio || '16:9'}`,
        `TOTAL SHOT   : ${Array.isArray(packet.shots) ? packet.shots.length : 0}`,
        '',
        '=== URUTAN FILE VIDEO & NASKAH ===',
        '',
    ].filter((x) => x !== null);

    (packet.shots || []).forEach((shot) => {
        const fn = formatOrderedShotFileName(shot);
        lines.push(`[#${String(shot.index).padStart(2, '0')}] File: ${fn}`);
        lines.push(`Bagian/Judul : ${shot.speaker_name || shot.speaker || '-'}`);
        lines.push(`Kamera/Durasi: ${shot.camera_angle || 'wide'} · ${((shot.duration_ms || 3000) / 1000).toFixed(1)} dtk`);
        if (shot.text) {
            lines.push(`Narasi       : ${shot.text}`);
        }
        if (shot.flow_prompt) {
            lines.push(`Prompt Flow  : ${shot.flow_prompt}`);
        }
        lines.push('');
    });

    return lines.join('\n');
}

async function uploadScriptNotesToDrive() {
    if (!currentPacket?.studio_origin) {
        showNotice('Muat paket JSON dari Sinema Studio dulu.', 'error');
        return;
    }
    showNotice('Mengunggah file urutan naskah (00_naskah_urutan_shot.txt) ke Google Drive...', 'info');
    const res = await chrome.runtime.sendMessage({
        type: 'UPLOAD_DRIVE_TEXT_FILE',
        studioOrigin: currentPacket.studio_origin,
        folderName: currentPacket.title || 'Proyek Flow',
        seriesTitle: currentPacket.series_title || null,
        fileName: '00_naskah_dan_urutan_shot.txt',
        content: buildScriptNotesText(currentPacket),
    });

    if (res && res.ok) {
        showNotice(`Catatan urutan naskah tersimpan di Google Drive (${res.folderPath}).`, 'info');
    } else {
        showNotice(res?.error || 'Gagal mengunggah urutan naskah ke Drive.', 'error');
    }
}

function isGoogleFlowUrl(url) {
    if (!url || typeof url !== 'string') return false;
    return /^https:\/\/([a-z0-9-]+\.)?(labs\.google(\.com)?|flow\.google(\.com)?)\//i.test(url);
}

async function probeTabForFlowDom(tab) {
    if (!tab?.id) return false;
    const url = tab.url || tab.pendingUrl || '';
    if (!url.startsWith('https://') || url.includes('127.0.0.1') || url.includes('localhost')) {
        return false;
    }
    try {
        const res = await sendMessageToFlowTab(tab.id, { type: 'SCAN_FLOW_PAGE' });
        return Boolean(res && res.ok && (res.hasPromptInput || res.completedCount > 0 || res.activeRenderCount > 0));
    } catch {
        return false;
    }
}

async function findOrOpenFlowTab() {
    const [lastFocusedActive, currentActive, allTabs] = await Promise.all([
        chrome.tabs.query({ active: true, lastFocusedWindow: true }).catch(() => []),
        chrome.tabs.query({ active: true, currentWindow: true }).catch(() => []),
        chrome.tabs.query({}).catch(() => []),
    ]);

    const activeCandidates = [lastFocusedActive[0], currentActive[0]].filter(Boolean);
    for (const tab of activeCandidates) {
        const u = tab.url || tab.pendingUrl || '';
        if (isGoogleFlowUrl(u)) {
            return { tab, newlyOpened: false };
        }
    }

    // Also check if active non-localhost tab actually has Google Flow DOM mounted (handles domain redirects)
    for (const tab of activeCandidates) {
        if (await probeTabForFlowDom(tab)) {
            return { tab, newlyOpened: false };
        }
    }

    // Look across all open tabs in any window for an already-open Google Flow tab
    const existingFlowTab = allTabs.find((t) => t?.id && isGoogleFlowUrl(t.url || t.pendingUrl || ''));
    if (existingFlowTab?.id) {
        if (existingFlowTab.windowId) {
            await chrome.windows.update(existingFlowTab.windowId, { focused: true }).catch(() => {});
        }
        await chrome.tabs.update(existingFlowTab.id, { active: true }).catch(() => {});
        return { tab: existingFlowTab, newlyOpened: false };
    }

    const created = await chrome.tabs.create({ url: 'https://labs.google/fx/tools/flow', active: true });
    return { tab: created, newlyOpened: true };
}

function sendMessageToFlowTab(tabId, message) {
    return new Promise((resolve) => {
        chrome.tabs.sendMessage(tabId, message, async (res) => {
            if (!chrome.runtime.lastError) {
                resolve(res || { ok: false, error: 'Tidak ada respons dari halaman Google Flow.' });
                return;
            }
            try {
                await chrome.scripting.executeScript({
                    target: { tabId },
                    files: ['flow_assistant.js'],
                });
                chrome.tabs.sendMessage(tabId, message, (retryRes) => {
                    if (chrome.runtime.lastError) {
                        resolve({
                            ok: false,
                            error: 'Silakan refresh tab Google Flow Anda sekali lalu coba lagi.',
                        });
                        return;
                    }
                    resolve(retryRes || { ok: false, error: 'Tidak ada respons dari asisten Flow.' });
                });
            } catch {
                resolve({
                    ok: false,
                    error: 'Pastikan Anda sudah masuk ke editor proyek Google Flow (https://labs.google/fx/...) lalu coba lagi.',
                });
            }
        });
    });
}

async function fetchShotImagePayload(shot) {
    if (!shot.image_url) {
        return { imageBase64: null, imageMime: 'image/png' };
    }
    const imgRes = await chrome.runtime.sendMessage({ type: 'FETCH_IMAGE_AS_BASE64', url: shot.image_url });
    if (imgRes && imgRes.ok) {
        return { imageBase64: imgRes.base64, imageMime: imgRes.mime || 'image/png' };
    }
    return { imageBase64: null, imageMime: 'image/png' };
}

async function fillFlowShot(shot, autoSubmit = false) {
    hideNotice();
    const { tab, newlyOpened } = await findOrOpenFlowTab();
    if (!tab || !tab.id) {
        showNotice('Tidak menemukan tab browser aktif.', 'error');
        return { ok: false };
    }
    if (newlyOpened) {
        showNotice('Tab Google Flow baru saja dibuka. Login & buka editor proyek di Google Flow, lalu klik lagi tombolnya.', 'info');
        return { ok: false, newlyOpened: true };
    }

    if (shot.image_url) {
        showNotice(`Mengambil keyframe Shot #${shot.index} & mengirim ke Google Flow...`, 'info');
    }

    const { imageBase64, imageMime } = await fetchShotImagePayload(shot);
    const res = await sendMessageToFlowTab(tab.id, {
        type: autoSubmit ? 'SUBMIT_FLOW_SHOT' : 'FILL_FLOW_SHOT',
        autoSubmit,
        prompt: shot.flow_prompt || '',
        imageBase64,
        imageMime,
        imageFilename: shot.image_filename || `shot_${String(shot.index).padStart(2, '0')}.png`,
    });

    if (!res || !res.ok) {
        showNotice(res?.error || 'Gagal mengisi form Google Flow.', 'error');
        return res || { ok: false };
    }

    updateShotStatus(shot.index, autoSubmit ? 'done' : 'filled');
    const note = autoSubmit
        ? `Shot #${shot.index} otomatis diisi & dikirim ke antrean Google Flow!`
        : res.attachedImage
          ? `Prompt & gambar Shot #${shot.index} berhasil diisi! Klik panah → di Flow.`
          : `Prompt Shot #${shot.index} diisi ke Flow.${res.imageNote ? ' ' + res.imageNote : ''}`;
    showNotice(note, 'info');
    return res;
}

async function upscaleAndDownloadShot(shot, tabId, quality, fallbackIdx) {
    const folder = safeFolderName(currentPacket?.title);
    const orderedFileName = formatOrderedShotFileName(shot);
    const targetPath = `${folder}/${orderedFileName}`;

    await chrome.runtime.sendMessage({
        type: 'SET_NEXT_DOWNLOAD_NAME',
        shotIndex: shot.index,
        filename: targetPath,
        driveFileName: orderedFileName,
        uploadToDrive: Boolean(drivePrefs.autoUpload),
        deleteLocalAfterDrive: Boolean(drivePrefs.autoUpload && drivePrefs.deleteLocal),
        studioOrigin: currentPacket?.studio_origin || null,
        folderName: currentPacket?.title || 'Proyek Flow',
        seriesTitle: currentPacket?.series_title || null,
    });

    const downloadPromise = new Promise((resolve) => {
        const timeoutMs = quality === '720p' ? 20000 : 120000;
        const timer = setTimeout(() => {
            if (downloadStartedResolver === doneFn) {
                downloadStartedResolver = null;
            }
            resolve({ started: false, timedOut: true });
        }, timeoutMs);

        const doneFn = (info) => {
            clearTimeout(timer);
            downloadStartedResolver = null;
            resolve({ started: true, filename: info.filename });
        };

        downloadStartedResolver = doneFn;
    });

    const res = await sendMessageToFlowTab(tabId, {
        type: 'UPSCALE_AND_DOWNLOAD_CARD',
        targetQuality: quality,
        promptHint: shot.flow_prompt || '',
        fallbackIndex: fallbackIdx,
    });

    if (!res || !res.ok) {
        downloadStartedResolver = null;
        await chrome.runtime.sendMessage({ type: 'CLEAR_NEXT_DOWNLOAD_NAME' });
        return { ok: false, error: res?.error, blockingError: res?.blockingError, blockedByCaptcha: res?.blockedByCaptcha };
    }

    showNotice(
        quality === '720p'
            ? `Mengunduh Shot #${shot.index} (720p) → ${targetPath}...`
            : `Mengupscale Shot #${shot.index} ke ${quality === '4k' ? '4K' : '1080p/2K'}... Menunggu unduhan otomatis dimulai (maks 2 mnt)...`,
        'info',
    );

    const dlResult = await downloadPromise;
    if (dlResult.started) {
        updateShotStatus(shot.index, 'downloaded');
        return { ok: true, filename: dlResult.filename };
    }

    if (quality === '720p' && res.videoSrc && res.videoSrc.startsWith('http')) {
        downloadFile(res.videoSrc, targetPath);
        updateShotStatus(shot.index, 'downloaded');
        return { ok: true, filename: targetPath };
    }

    await chrome.runtime.sendMessage({ type: 'CLEAR_NEXT_DOWNLOAD_NAME' });
    return {
        ok: false,
        error: `Shot #${shot.index}: upscale ke ${quality.toUpperCase()} diklik, namun download Chrome belum mulai dalam batas waktu. Periksa apakah Flow masih memproses upscale di tab.`,
    };
}

async function runAllQueueAutomation(assistedMode = false) {
    if (isAutoRunning || !currentPacket || !Array.isArray(currentPacket.shots)) return;

    const pendingShots = currentPacket.shots.filter((s) => {
        const st = shotStatuses[String(s.index)] || 'pending';
        return st === 'pending' || st === 'filled';
    });

    if (pendingShots.length === 0) {
        showNotice('Semua Shot dalam paket ini sudah dikirim atau ditandai selesai.', 'info');
        return;
    }

    const { tab, newlyOpened } = await findOrOpenFlowTab();
    if (!tab || !tab.id) {
        showNotice('Tidak menemukan tab Google Flow aktif.', 'error');
        return;
    }
    if (newlyOpened) {
        showNotice('Tab Google Flow baru dibuka. Silakan masuk ke editor proyek Flow terlebih dahulu lalu klik lagi.', 'info');
        return;
    }

    isAutoRunning = true;
    stopAutoRequested = false;
    updateAutomationButtons();

    try {
        const initScan = await sendMessageToFlowTab(tab.id, { type: 'SCAN_FLOW_PAGE' });
        if (!initScan || initScan.version !== '1.2.6') {
            await chrome.scripting.executeScript({
                target: { tabId: tab.id },
                files: ['flow_assistant.js'],
            });
        }
    } catch {
        // continue with existing script
    }

    const delayMs = Number(queueDelaySelectEl.value) || 12000;
    const maxParallel = Number(maxParallelSelectEl.value) || 2;
    let aborted = false;

    try {
        for (let i = 0; i < pendingShots.length; i++) {
            if (stopAutoRequested) {
                showNotice('Antrian otomatis dijeda oleh pengguna.', 'info');
                break;
            }

            const shot = pendingShots[i];

            if (maxParallel < 50) {
                while (!stopAutoRequested) {
                    const scan = await sendMessageToFlowTab(tab.id, { type: 'SCAN_FLOW_PAGE' });
                    if (scan?.captchaDetected) {
                        showNotice('Antrian dihentikan: terdeteksi CAPTCHA/verifikasi keamanan di Google Flow.', 'error');
                        aborted = true;
                        break;
                    }
                    if (scan?.blockingError) {
                        showNotice(scan.error || scan.blockingError, 'error');
                        aborted = true;
                        break;
                    }
                    const activeCount = Number(scan?.activeRenderCount || 0);
                    if (activeCount < maxParallel) {
                        break;
                    }
                    showNotice(
                        `Menunggu slot Google Flow kosong (${activeCount} video sedang render)... Shot #${shot.index} berikutnya.`,
                        'info',
                    );
                    await sleep(4000);
                }
            }

            if (stopAutoRequested || aborted) break;

            if (assistedMode) {
                showNotice(`Mengisi Shot #${shot.index} (${i + 1}/${pendingShots.length})... Silakan klik tombol panah → di Flow!`, 'info');
                const fillRes = await fillFlowShot(shot, false);
                if (!fillRes || !fillRes.ok) {
                    showNotice(fillRes?.error || `Dihentikan pada Shot #${shot.index}.`, 'error');
                    aborted = true;
                    break;
                }

                showNotice(
                    `Shot #${shot.index} (${i + 1}/${pendingShots.length}) sudah terisi! Klik panah → di Flow — Shot berikutnya otomatis menyusul.`,
                    'info',
                );

                // Wait until user clicks → in Flow (promptLength clears to 0) or pauses
                while (!stopAutoRequested) {
                    await sleep(1000);
                    const scan = await sendMessageToFlowTab(tab.id, { type: 'SCAN_FLOW_PAGE' });
                    if (scan?.blockingError) {
                        showNotice(scan.error || scan.blockingError, 'error');
                        aborted = true;
                        break;
                    }
                    if (scan?.ok && scan.promptLength === 0) {
                        updateShotStatus(shot.index, 'done');
                        break;
                    }
                }
                if (stopAutoRequested || aborted) break;

                if (i < pendingShots.length - 1) {
                    await sleep(Math.min(delayMs, 4000));
                }
            } else {
                showNotice(`Otomatis mengisi & mengirim Shot #${shot.index} (${i + 1}/${pendingShots.length})...`, 'info');
                const submitRes = await fillFlowShot(shot, true);
                if (!submitRes || !submitRes.ok) {
                    showNotice(submitRes?.error || `Dihentikan pada Shot #${shot.index}.`, 'error');
                    aborted = true;
                    break;
                }

                if (i < pendingShots.length - 1 && !stopAutoRequested) {
                    await sleep(delayMs);
                }
            }
        }

        if (!stopAutoRequested && !aborted) {
            showNotice(`Selesai! ${pendingShots.length} Shot berhasil dikirim ke antrean Google Flow.`, 'info');
        }
    } finally {
        isAutoRunning = false;
        stopAutoRequested = false;
        updateAutomationButtons();
    }
}

async function runUpscaleAndDownloadAll() {
    if (isBatchDownloading || !currentPacket || !Array.isArray(currentPacket.shots)) return;

    if (drivePrefs.autoUpload) {
        const okDrive = await checkDriveConnection(false);
        if (!okDrive) {
            return;
        }
    }

    const { tab, newlyOpened } = await findOrOpenFlowTab();
    if (!tab || !tab.id) {
        showNotice('Tidak menemukan tab Google Flow aktif.', 'error');
        return;
    }
    if (newlyOpened) {
        showNotice('Buka tab proyek Google Flow Anda yang berisi video hasil render lalu klik lagi.', 'info');
        return;
    }

    const quality = upscaleQualitySelectEl.value || '1080p';
    const targetShots = currentPacket.shots.filter((s) => {
        const st = shotStatuses[String(s.index)];
        return st !== 'downloaded' && st !== 'drive_uploaded';
    });
    if (targetShots.length === 0) {
        showNotice('Semua Shot sudah diunduh/diunggah ke Drive. Klik Reset Status bila ingin mengulang.', 'info');
        return;
    }

    isBatchDownloading = true;
    stopDownloadRequested = false;
    updateAutomationButtons();

    let downloadedCount = 0;
    try {
        for (let i = 0; i < targetShots.length; i++) {
            if (stopDownloadRequested) {
                showNotice(`Unduhan batch dihentikan. ${downloadedCount} video berhasil diunduh.`, 'info');
                break;
            }

            const shot = targetShots[i];
            const res = await upscaleAndDownloadShot(shot, tab.id, quality, i);
            if (!res.ok) {
                if (res.blockingError || res.blockedByCaptcha) {
                    showNotice(res.error || 'Proses upscale dihentikan karena limit/kredit/verifikasi Flow.', 'error');
                    break;
                }
                showNotice(`${res.error || 'Lewati shot gagal.'} (${downloadedCount} selesai)`, 'error');
                break;
            }

            downloadedCount += 1;
            if (i < targetShots.length - 1 && !stopDownloadRequested) {
                await sleep(2000);
            }
        }

        if (!stopDownloadRequested && downloadedCount > 0) {
            showNotice(
                drivePrefs.autoUpload
                    ? `Selesai mengunduh ${downloadedCount} video (${quality === '4k' ? '4K' : quality === '1080p' ? '1080p/2K' : '720p'}). Proses upload langsung ke Google Drive berjalan otomatis di latar belakang.`
                    : `Selesai! ${downloadedCount} video (${quality === '4k' ? '4K' : quality === '1080p' ? '1080p/2K' : '720p'}) tersimpan urut di folder Downloads/${safeFolderName(currentPacket.title)}/.`,
                'info',
            );
        }
    } finally {
        isBatchDownloading = false;
        stopDownloadRequested = false;
        updateAutomationButtons();
    }
}

function updateAutomationButtons() {
    runAllQueueBtnEl.style.display = isAutoRunning ? 'none' : 'inline-flex';
    runAssistedChainBtnEl.style.display = isAutoRunning ? 'none' : 'inline-flex';
    stopQueueBtnEl.style.display = isAutoRunning ? 'inline-flex' : 'none';
    upscaleDownloadAllBtnEl.style.display = isBatchDownloading ? 'none' : 'inline-flex';
    stopDownloadBtnEl.style.display = isBatchDownloading ? 'inline-flex' : 'none';

    runAllQueueBtnEl.disabled = isBatchDownloading;
    runAssistedChainBtnEl.disabled = isBatchDownloading;
    upscaleDownloadAllBtnEl.disabled = isAutoRunning;
}

function renderPacket() {
    driveAutoUploadCheckEl.checked = Boolean(drivePrefs.autoUpload);
    driveDeleteLocalCheckEl.checked = Boolean(drivePrefs.deleteLocal);
    driveDeleteLocalCheckEl.disabled = !drivePrefs.autoUpload;

    if (!currentPacket || !Array.isArray(currentPacket.shots)) {
        projectTitleEl.textContent = 'Menunggu paket JSON dari Sinema Studio…';
        automationCardEl.style.display = 'none';
        masterRefsCardEl.style.display = 'none';
        shotsContainerEl.innerHTML =
            '<div class="empty">Buka <strong>Video AI / Seri / Motion / Podcast</strong> di Sinema Studio, klik <strong>Kirim JSON ke Chrome Extension</strong> atau muat file <code>.json</code> di atas.</div>';
        return;
    }

    automationCardEl.style.display = 'block';
    const folder = safeFolderName(currentPacket.title);
    downloadTargetHintEl.innerHTML = `Urutan nama file: <code>${folder}/01_judul_shot01.mp4 ...</code>`;
    updateAutomationButtons();

    projectTitleEl.textContent = `${currentPacket.title || 'Sinema Studio'} (${currentPacket.aspect_ratio || '16:9'} • ${currentPacket.shots.length} Shot)`;

    // Master character locks
    const locks = currentPacket.character_lock || {};
    const refs = currentPacket.master_images || {};
    const lockHtml = [];
    if (locks.host) lockHtml.push(`<div class="lock-box"><span class="lock-label">Host/Karakter:</span> ${locks.host}</div>`);
    if (locks.guest) lockHtml.push(`<div class="lock-box"><span class="lock-label">Tamu:</span> ${locks.guest}</div>`);
    if (locks.studio) lockHtml.push(`<div class="lock-box"><span class="lock-label">Studio:</span> ${locks.studio}</div>`);

    masterButtonsEl.innerHTML = '';
    const refEntries = [
        ['Ref Host', refs.host_ref_url, `${folder}/00_ref_host.png`],
        ['Ref Tamu', refs.guest_ref_url, `${folder}/00_ref_tamu.png`],
        ['Ref Studio', refs.studio_ref_url, `${folder}/00_ref_studio.png`],
    ];
    refEntries.forEach(([label, url, fn]) => {
        if (!url) return;
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = `Unduh ${label}`;
        btn.addEventListener('click', () => downloadFile(url, fn));
        masterButtonsEl.appendChild(btn);
    });

    if (lockHtml.length > 0 || masterButtonsEl.children.length > 0) {
        lockSummaryEl.innerHTML = lockHtml.join('');
        masterRefsCardEl.style.display = 'block';
    } else {
        masterRefsCardEl.style.display = 'none';
    }

    shotsContainerEl.innerHTML = '';
    currentPacket.shots.forEach((shot, shotIdx) => {
        const st = shotStatuses[String(shot.index)] || 'pending';
        const card = document.createElement('div');
        card.className = 'card';

        const head = document.createElement('div');
        head.className = 'shot-head';

        const left = document.createElement('div');
        const pill = document.createElement('span');
        const isCompleted = st === 'done' || st === 'downloaded' || st === 'drive_uploaded';
        pill.className = `pill ${isCompleted ? 'done' : ''}`;
        const labelSt =
            st === 'drive_uploaded'
                ? '☁️ Di Drive ✓'
                : st === 'downloaded'
                  ? 'Terunduh ✓'
                  : st === 'done'
                    ? 'Terkirim ke Flow ✓'
                    : st === 'filled'
                      ? 'Diisi ke Flow'
                      : 'Menunggu';
        pill.textContent = `#${shot.index} · ${shot.speaker_name || shot.speaker || 'Shot'} · ${labelSt}`;
        left.appendChild(pill);

        const angleSpan = document.createElement('span');
        angleSpan.style.fontSize = '10px';
        angleSpan.style.color = '#94a3b8';
        angleSpan.textContent = `${shot.camera_angle || 'wide'} · ${((shot.duration_ms || 3000) / 1000).toFixed(1)}d`;

        head.appendChild(left);
        head.appendChild(angleSpan);
        card.appendChild(head);

        if (shot.image_url) {
            const img = document.createElement('img');
            img.src = shot.image_url;
            img.className = 'shot-thumb';
            img.alt = `Shot #${shot.index}`;
            card.appendChild(img);
        }

        if (shot.text) {
            const nar = document.createElement('div');
            nar.style.fontSize = '11px';
            nar.style.color = '#e2e8f0';
            nar.style.marginBottom = '6px';
            nar.textContent = `"${shot.text}"`;
            card.appendChild(nar);
        }

        const promptBox = document.createElement('div');
        promptBox.className = 'prompt-preview';
        promptBox.textContent = shot.flow_prompt || '';
        card.appendChild(promptBox);

        const actions = document.createElement('div');
        actions.className = 'actions';

        const submitBtn = document.createElement('button');
        submitBtn.type = 'button';
        submitBtn.className = 'primary';
        submitBtn.textContent = 'Isi + Generate (→)';
        submitBtn.addEventListener('click', () => fillFlowShot(shot, true));
        actions.appendChild(submitBtn);

        const fillOnlyBtn = document.createElement('button');
        fillOnlyBtn.type = 'button';
        fillOnlyBtn.textContent = 'Isi Saja';
        fillOnlyBtn.addEventListener('click', () => fillFlowShot(shot, false));
        actions.appendChild(fillOnlyBtn);

        const upscaleBtn = document.createElement('button');
        upscaleBtn.type = 'button';
        upscaleBtn.className = 'violet';
        upscaleBtn.textContent = '⬇ Upscale & Unduh';
        upscaleBtn.addEventListener('click', async () => {
            if (drivePrefs.autoUpload) {
                const okDrive = await checkDriveConnection(false);
                if (!okDrive) return;
            }
            const { tab, newlyOpened } = await findOrOpenFlowTab();
            if (!tab?.id || newlyOpened) {
                showNotice('Buka tab proyek Google Flow dulu lalu klik Upscale & Unduh.', 'info');
                return;
            }
            const quality = upscaleQualitySelectEl.value || '1080p';
            const r = await upscaleAndDownloadShot(shot, tab.id, quality, shotIdx);
            if (!r.ok) {
                showNotice(r.error || 'Gagal mengunduh shot.', 'error');
            } else {
                showNotice(
                    drivePrefs.autoUpload
                        ? `Berhasil mengunduh ${r.filename}, mengunggah ke Google Drive...`
                        : `Berhasil mengunduh ${r.filename}`,
                    'info',
                );
            }
        });
        actions.appendChild(upscaleBtn);

        const copyBtn = document.createElement('button');
        copyBtn.type = 'button';
        copyBtn.textContent = 'Copy';
        copyBtn.addEventListener('click', async () => {
            await navigator.clipboard.writeText(shot.flow_prompt || '');
            showNotice(`Prompt Shot #${shot.index} disalin ke clipboard.`, 'info');
        });
        actions.appendChild(copyBtn);

        const doneBtn = document.createElement('button');
        doneBtn.type = 'button';
        doneBtn.className = isCompleted ? '' : 'success';
        doneBtn.textContent = isCompleted ? 'Reset' : 'Selesai ✓';
        doneBtn.addEventListener('click', () => updateShotStatus(shot.index, isCompleted ? 'pending' : 'done'));
        actions.appendChild(doneBtn);

        card.appendChild(actions);
        shotsContainerEl.appendChild(card);
    });
}

checkDriveBtnEl.addEventListener('click', () => {
    void checkDriveConnection(false);
});

driveAutoUploadCheckEl.addEventListener('change', async () => {
    drivePrefs.autoUpload = driveAutoUploadCheckEl.checked;
    driveDeleteLocalCheckEl.disabled = !drivePrefs.autoUpload;
    saveDrivePrefs();
    if (drivePrefs.autoUpload) {
        const ok = await checkDriveConnection(false);
        if (!ok) {
            drivePrefs.autoUpload = false;
            driveAutoUploadCheckEl.checked = false;
            driveDeleteLocalCheckEl.disabled = true;
            saveDrivePrefs();
        }
    }
});

driveDeleteLocalCheckEl.addEventListener('change', () => {
    drivePrefs.deleteLocal = driveDeleteLocalCheckEl.checked;
    saveDrivePrefs();
});

uploadScriptNotesBtnEl.addEventListener('click', uploadScriptNotesToDrive);

runAllQueueBtnEl.addEventListener('click', () => runAllQueueAutomation(false));
runAssistedChainBtnEl.addEventListener('click', () => runAllQueueAutomation(true));
stopQueueBtnEl.addEventListener('click', () => {
    stopAutoRequested = true;
    showNotice('Menghentikan antrian setelah shot saat ini...', 'info');
});

upscaleDownloadAllBtnEl.addEventListener('click', runUpscaleAndDownloadAll);
stopDownloadBtnEl.addEventListener('click', () => {
    stopDownloadRequested = true;
    if (downloadStartedResolver) {
        downloadStartedResolver = null;
    }
    showNotice('Menghentikan unduhan batch...', 'info');
});

togglePasteBtn.addEventListener('click', () => {
    pasteContainer.style.display = pasteContainer.style.display === 'none' ? 'block' : 'none';
});

applyPasteBtn.addEventListener('click', () => {
    try {
        const parsed = JSON.parse(jsonPasteBox.value);
        if (!parsed || !Array.isArray(parsed.shots)) {
            throw new Error('Format JSON harus berisi array "shots".');
        }
        savePacketLocally(parsed, true);
        pasteContainer.style.display = 'none';
        showNotice(`Antrian ${parsed.shots.length} shot berhasil dimuat!`, 'info');
    } catch (err) {
        showNotice(err?.message || 'JSON tidak valid.', 'error');
    }
});

jsonFileInput.addEventListener('change', async (e) => {
    const file = e.target.files?.[0];
    if (!file) return;
    try {
        const parsed = JSON.parse(await file.text());
        if (!parsed || !Array.isArray(parsed.shots)) {
            throw new Error('Format JSON harus berisi array "shots".');
        }
        savePacketLocally(parsed, true);
        showNotice(`Antrian ${parsed.shots.length} shot dimuat dari ${file.name}.`, 'info');
    } catch (err) {
        showNotice(err?.message || 'Gagal membaca file JSON.', 'error');
    }
});

clearQueueBtn.addEventListener('click', () => {
    shotStatuses = {};
    chrome.storage.local.set({ sinemaFlowStatuses: {} }, renderPacket);
});

chrome.runtime.onMessage.addListener((msg) => {
    if (msg && msg.type === 'FLOW_PACKET_UPDATED' && msg.packet) {
        currentPacket = msg.packet;
        shotStatuses = {};
        renderPacket();
        if (drivePrefs.autoUpload) {
            void checkDriveConnection(true);
        }
        showNotice('Antrian JSON baru diterima dari Sinema Studio!', 'info');
    }
    if (msg && msg.type === 'FLOW_DOWNLOAD_STARTED' && downloadStartedResolver) {
        downloadStartedResolver(msg);
    }
    if (msg && msg.type === 'FLOW_DRIVE_UPLOADED') {
        if (msg.shotIndex !== null && msg.shotIndex !== undefined) {
            updateShotStatus(msg.shotIndex, 'drive_uploaded');
        }
        const cleanedNote = msg.deletedLocal ? ' (file lokal dibersihkan)' : '';
        showNotice(`☁️ Shot #${msg.shotIndex} berhasil masuk Google Drive: ${msg.folderPath}/${msg.driveFileName}${cleanedNote}`, 'info');
    }
    if (msg && msg.type === 'FLOW_DRIVE_FAILED') {
        showNotice(`Upload Drive Shot #${msg.shotIndex} gagal: ${msg.error}`, 'error');
    }
});

chrome.storage.local.get(['sinemaFlowPacket', 'sinemaFlowStatuses', 'sinemaFlowDrivePrefs'], (res) => {
    currentPacket = res.sinemaFlowPacket || null;
    shotStatuses = res.sinemaFlowStatuses || {};
    if (res.sinemaFlowDrivePrefs) {
        drivePrefs = {
            autoUpload: Boolean(res.sinemaFlowDrivePrefs.autoUpload),
            deleteLocal: Boolean(res.sinemaFlowDrivePrefs.deleteLocal),
        };
    }
    renderPacket();
    if (drivePrefs.autoUpload && currentPacket) {
        void checkDriveConnection(true);
    }
});
