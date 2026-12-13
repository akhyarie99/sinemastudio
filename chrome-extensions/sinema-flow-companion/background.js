// Sinema Flow Companion — Background Service Worker (Manifest V3)
// Handles flow packet storage, download naming, and Direct-to-Google-Drive uploads (0 MB VPS disk load).
let pendingFlowDownload = null;
const activeDriveJobs = new Map();

chrome.runtime.onInstalled.addListener(() => {
    if (chrome.sidePanel && chrome.sidePanel.setPanelBehavior) {
        chrome.sidePanel.setPanelBehavior({ openPanelOnActionClick: true }).catch(() => {});
    }
});

function isFlowMediaUrl(url) {
    if (!url || typeof url !== 'string') return false;
    return (
        url.startsWith('blob:') ||
        url.includes('labs.google') ||
        url.includes('googleapis.com') ||
        url.includes('googleusercontent.com') ||
        url.includes('gvt1.com') ||
        url.includes('gstatic.com')
    );
}

async function fetchDriveUploadSession(studioOrigin, folderName, seriesTitle) {
    if (!studioOrigin) {
        throw new Error('Origin Sinema Studio tidak ditemukan pada paket JSON.');
    }
    const qs = new URLSearchParams();
    if (folderName) qs.set('folder_name', folderName);
    if (seriesTitle) qs.set('series_title', seriesTitle);

    const res = await fetch(`${studioOrigin.replace(/\/+$/, '')}/api/drive/upload-session?${qs.toString()}`, {
        method: 'GET',
        credentials: 'include',
        headers: { Accept: 'application/json' },
    });
    const data = await res.json().catch(() => ({}));
    if (!res.ok || !data?.connected || !data?.access_token) {
        throw new Error(data?.message || `Google Drive belum siap (HTTP ${res.status}).`);
    }
    return data;
}

async function uploadBlobToDrive(session, fileName, mimeType, blob, description = 'Sinema Studio + Google Flow') {
    const initRes = await fetch(
        'https://www.googleapis.com/upload/drive/v3/files?uploadType=resumable&fields=id,name,webViewLink',
        {
            method: 'POST',
            headers: {
                Authorization: `Bearer ${session.access_token}`,
                'Content-Type': 'application/json; charset=UTF-8',
                'X-Upload-Content-Type': mimeType || 'application/octet-stream',
                'X-Upload-Content-Length': String(blob.size),
            },
            body: JSON.stringify({
                name: fileName,
                parents: [session.folder_id],
                description,
            }),
        },
    );

    if (!initRes.ok) {
        const errText = await initRes.text().catch(() => '');
        throw new Error(`Gagal memulai upload Google Drive (${initRes.status}): ${errText.slice(0, 120)}`);
    }

    const uploadUrl = initRes.headers.get('Location');
    if (!uploadUrl) {
        throw new Error('Header Location upload Google Drive tidak dikembalikan.');
    }

    const putRes = await fetch(uploadUrl, {
        method: 'PUT',
        headers: {
            'Content-Type': mimeType || 'application/octet-stream',
        },
        body: blob,
    });

    if (!putRes.ok) {
        const putErr = await putRes.text().catch(() => '');
        throw new Error(`Gagal mengirim file ke Google Drive (${putRes.status}): ${putErr.slice(0, 120)}`);
    }

    return putRes.json();
}

async function fetchDownloadedFileBlob(sourceUrl, localFilePath) {
    if (sourceUrl && sourceUrl.startsWith('https://')) {
        try {
            const res = await fetch(sourceUrl, { credentials: 'include' });
            if (res.ok) {
                return await res.blob();
            }
        } catch {
            // fallback to local file URI below
        }
    }

    if (localFilePath) {
        const normalized = localFilePath.replace(/\\/g, '/');
        const fileUrl = normalized.startsWith('/') ? `file://${normalized}` : `file:///${normalized}`;
        try {
            const res = await fetch(fileUrl);
            if (res.ok) {
                return await res.blob();
            }
        } catch {
            // file:// access disabled by user in chrome://extensions
        }
    }

    throw new Error(
        'Tidak bisa membaca berkas unduhan untuk upload otomatis ke Drive (aktifan "Allow access to file URLs" di detail extension jika Flow memakai URL blob).',
    );
}

chrome.downloads.onDeterminingFilename.addListener((downloadItem, suggest) => {
    const target = pendingFlowDownload;
    if (!target || Date.now() - target.setAt > 180000) {
        pendingFlowDownload = null;
        return;
    }

    const srcUrl = downloadItem.finalUrl || downloadItem.url || '';
    if (!isFlowMediaUrl(srcUrl) && !isFlowMediaUrl(downloadItem.referrer || '')) {
        return;
    }

    let finalName = target.filename;
    let driveFileName = target.driveFileName || target.filename.split('/').pop() || 'shot.mp4';
    const origExtMatch = (downloadItem.filename || '').match(/\.(mp4|webm|gif|png|jpg)$/i);
    if (origExtMatch) {
        const ext = origExtMatch[1].toLowerCase();
        finalName = finalName.replace(/\.[a-z0-9]+$/i, `.${ext}`);
        driveFileName = driveFileName.replace(/\.[a-z0-9]+$/i, `.${ext}`);
    }

    if (target.uploadToDrive) {
        activeDriveJobs.set(downloadItem.id, {
            ...target,
            filename: finalName,
            driveFileName,
            sourceUrl: srcUrl,
            mime: downloadItem.mime || 'video/mp4',
        });
    }

    const shotIndex = target.shotIndex;
    pendingFlowDownload = null;

    suggest({
        filename: finalName,
        conflictAction: 'overwrite',
    });

    chrome.runtime
        .sendMessage({
            type: 'FLOW_DOWNLOAD_STARTED',
            shotIndex,
            filename: finalName,
            downloadId: downloadItem.id,
        })
        .catch(() => {});
});

chrome.downloads.onChanged.addListener(async (delta) => {
    if (!delta?.state || delta.state.current !== 'complete') return;
    const job = activeDriveJobs.get(delta.id);
    if (!job) return;
    activeDriveJobs.delete(delta.id);

    try {
        const items = await chrome.downloads.search({ id: delta.id });
        const dlItem = items[0];
        const blob = await fetchDownloadedFileBlob(job.sourceUrl || dlItem?.finalUrl || dlItem?.url, dlItem?.filename);
        const session = await fetchDriveUploadSession(job.studioOrigin, job.folderName, job.seriesTitle);
        const uploaded = await uploadBlobToDrive(
            session,
            job.driveFileName,
            blob.type || job.mime || 'video/mp4',
            blob,
            `Sinema Studio Flow Shot #${job.shotIndex || ''}`,
        );

        if (job.deleteLocalAfterDrive) {
            try {
                await chrome.downloads.removeFile(delta.id);
                await chrome.downloads.erase({ id: delta.id });
            } catch {
                // ignore if file already moved
            }
        }

        chrome.runtime
            .sendMessage({
                type: 'FLOW_DRIVE_UPLOADED',
                shotIndex: job.shotIndex,
                driveFileName: uploaded.name || job.driveFileName,
                folderPath: session.folder_path,
                webViewLink: uploaded.webViewLink || null,
                deletedLocal: Boolean(job.deleteLocalAfterDrive),
            })
            .catch(() => {});
    } catch (err) {
        chrome.runtime
            .sendMessage({
                type: 'FLOW_DRIVE_FAILED',
                shotIndex: job.shotIndex,
                error: err?.message || 'Gagal mengunggah video ke Google Drive.',
            })
            .catch(() => {});
    }
});

chrome.runtime.onMessage.addListener((message, sender, sendResponse) => {
    if (!message || typeof message.type !== 'string') {
        return false;
    }

    if (message.type === 'SAVE_FLOW_PACKET' && message.packet) {
        const packet = message.packet;
        chrome.storage.local.set(
            {
                sinemaFlowPacket: packet,
                sinemaFlowStatuses: {},
                sinemaFlowUpdatedAt: Date.now(),
            },
            () => {
                chrome.runtime.sendMessage({ type: 'FLOW_PACKET_UPDATED', packet }).catch(() => {});
                if (sender.tab?.windowId && chrome.sidePanel?.open) {
                    chrome.sidePanel.open({ windowId: sender.tab.windowId }).catch(() => {});
                }
                sendResponse({ ok: true });
            },
        );
        return true;
    }

    if (message.type === 'SET_NEXT_DOWNLOAD_NAME' && typeof message.filename === 'string') {
        pendingFlowDownload = {
            filename: message.filename,
            driveFileName: message.driveFileName || null,
            shotIndex: message.shotIndex ?? null,
            uploadToDrive: Boolean(message.uploadToDrive),
            deleteLocalAfterDrive: Boolean(message.deleteLocalAfterDrive),
            studioOrigin: message.studioOrigin || null,
            folderName: message.folderName || null,
            seriesTitle: message.seriesTitle || null,
            setAt: Date.now(),
        };
        sendResponse({ ok: true });
        return false;
    }

    if (message.type === 'CLEAR_NEXT_DOWNLOAD_NAME') {
        pendingFlowDownload = null;
        sendResponse({ ok: true });
        return false;
    }

    if (message.type === 'CHECK_DRIVE_SESSION') {
        fetchDriveUploadSession(message.studioOrigin, message.folderName, message.seriesTitle)
            .then((session) => sendResponse({ ok: true, ...session }))
            .catch((err) => sendResponse({ ok: false, error: err?.message || 'Drive belum terhubung.' }));
        return true;
    }

    if (message.type === 'UPLOAD_DRIVE_TEXT_FILE') {
        (async () => {
            const session = await fetchDriveUploadSession(message.studioOrigin, message.folderName, message.seriesTitle);
            const blob = new Blob([message.content || ''], { type: 'text/plain; charset=utf-8' });
            const uploaded = await uploadBlobToDrive(
                session,
                message.fileName || '00_naskah_urutan_shot.txt',
                'text/plain',
                blob,
                'Panduan urutan naskah & shot Sinema Studio',
            );
            return { ok: true, folderPath: session.folder_path, webViewLink: uploaded.webViewLink || null };
        })()
            .then((res) => sendResponse(res))
            .catch((err) => sendResponse({ ok: false, error: err?.message || 'Gagal mengunggah catatan naskah ke Drive.' }));
        return true;
    }

    if (message.type === 'FETCH_IMAGE_AS_BASE64' && typeof message.url === 'string') {
        fetch(message.url, { credentials: 'include' })
            .then(async (res) => {
                if (!res.ok) {
                    throw new Error(`HTTP ${res.status}`);
                }
                const blob = await res.blob();
                const buffer = await blob.arrayBuffer();
                const bytes = new Uint8Array(buffer);
                let binary = '';
                const chunk = 0x8000;
                for (let i = 0; i < bytes.length; i += chunk) {
                    binary += String.fromCharCode.apply(null, Array.from(bytes.subarray(i, i + chunk)));
                }
                sendResponse({
                    ok: true,
                    mime: blob.type || 'image/png',
                    base64: btoa(binary),
                });
            })
            .catch((err) => {
                sendResponse({ ok: false, error: err?.message || 'Gagal mengambil gambar.' });
            });
        return true;
    }

    return false;
});
