// Human-in-the-loop & 1-click queue helper running inside user's signed-in Google Flow tab (https://labs.google/*).
// Fills prompts, attaches keyframes, submits queue safely, scans completed cards, and triggers 1080p/2K or 4K upscale downloads.
// Stops immediately on CAPTCHA / human verification gates or blocking credit/rate-limit notices.
(() => {
    const ASSISTANT_VERSION = '1.2.6';
    if (window.__sinemaFlowAssistantVersion === ASSISTANT_VERSION) {
        return;
    }
    if (window.__sinemaFlowMessageHandler && chrome.runtime?.onMessage?.removeListener) {
        try {
            chrome.runtime.onMessage.removeListener(window.__sinemaFlowMessageHandler);
        } catch {
            // ignore
        }
    }
    window.__sinemaFlowAssistantVersion = ASSISTANT_VERSION;
    window.__sinemaFlowAssistantLoaded = true;

    const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

    function queryAllDeep(selector, root = document) {
        const results = [];
        try {
            results.push(...root.querySelectorAll(selector));
        } catch {
            // ignore invalid selector
        }
        const treeWalker = document.createTreeWalker(root instanceof Document ? root.documentElement || root : root, NodeFilter.SHOW_ELEMENT);
        let node = treeWalker.currentNode;
        while (node) {
            if (node.shadowRoot) {
                results.push(...queryAllDeep(selector, node.shadowRoot));
            }
            node = treeWalker.nextNode();
        }
        return results;
    }

    function isElementVisible(el) {
        if (!el || !el.isConnected) return false;
        const style = window.getComputedStyle(el);
        if (style.display === 'none' || style.visibility === 'hidden' || style.opacity === '0') {
            return false;
        }
        const rect = el.getBoundingClientRect();
        return rect.width > 0 && rect.height > 0;
    }

    function hasHumanVerificationGate() {
        const captchaFrame = document.querySelector(
            'iframe[src*="recaptcha"], iframe[src*="turnstile"], iframe[src*="hcaptcha"], [id*="captcha" i]',
        );
        return Boolean(captchaFrame && isElementVisible(captchaFrame));
    }

    function detectBlockingError() {
        const nodes = document.querySelectorAll(
            '[role="alert"], [aria-live="assertive"], [class*="toast" i], [class*="snackbar" i], div[role="dialog"]',
        );
        for (const el of nodes) {
            if (!isElementVisible(el)) continue;
            const txt = (el.innerText || el.textContent || '').trim();
            if (!txt || txt.length > 500) continue;
            if (/hampir habis|running low/i.test(txt)) continue;

            if (/(kredit.*(habis|tidak cukup|kurang)|out of credits|insufficient credits|not enough credits)/i.test(txt)) {
                return `Kredit Google Flow tidak mencukupi: ${txt.slice(0, 140)}`;
            }
            if (/(terlalu banyak permintaan|too many requests|rate limit|antrean penuh|queue.*full|limit reached)/i.test(txt)) {
                return `Batas antrean Google Flow tercapai: ${txt.slice(0, 140)}`;
            }
        }
        return null;
    }

    function findPromptInput() {
        const candidates = [
            'textarea[placeholder*="buat" i]',
            'textarea[placeholder*="create" i]',
            'textarea[placeholder*="prompt" i]',
            'textarea[placeholder*="describe" i]',
            'textarea[placeholder*="video" i]',
            'textarea',
            'div[contenteditable="true"][data-placeholder*="buat" i]',
            'div[contenteditable="true"][data-placeholder*="create" i]',
            'div[contenteditable="true"][aria-label*="buat" i]',
            'div[contenteditable="true"][aria-label*="prompt" i]',
            'div[contenteditable="true"][role="textbox"]',
            'div[contenteditable="true"]',
        ];

        for (const selector of candidates) {
            const list = queryAllDeep(selector);
            const visible = list.find((el) => {
                const rect = el.getBoundingClientRect();
                return isElementVisible(el) && rect.width > 90 && rect.height >= 18;
            });
            if (visible) {
                return visible;
            }
        }
        return null;
    }

    function setReactCompatibleValue(el, value) {
        if (el.tagName === 'TEXTAREA' || el.tagName === 'INPUT') {
            el.focus();
            const proto = el.tagName === 'TEXTAREA' ? HTMLTextAreaElement.prototype : HTMLInputElement.prototype;
            const setter = Object.getOwnPropertyDescriptor(proto, 'value')?.set;
            if (setter) {
                setter.call(el, value);
            } else {
                el.value = value;
            }
            el.dispatchEvent(new Event('input', { bubbles: true }));
            el.dispatchEvent(new Event('change', { bubbles: true }));
            return true;
        }

        if (el.isContentEditable) {
            try {
                window.focus();
            } catch {
                // ignore
            }
            dispatchRealisticClick(el);
            el.focus();
            const selection = window.getSelection();
            const range = document.createRange();
            range.selectNodeContents(el);
            selection?.removeAllRanges();
            selection?.addRange(range);

            try {
                document.execCommand('selectAll', false);
                document.execCommand('delete', false);
            } catch {
                // ignore
            }

            let inserted = false;
            try {
                inserted = document.execCommand('insertText', false, value);
            } catch {
                inserted = false;
            }

            // Fallback: try synthetic paste event (Slate/Lexical handle paste cleanly)
            const tailCheck = value.slice(-30).trim();
            const hasTail = () => (tailCheck ? (el.textContent || '').includes(tailCheck) : (el.textContent || '').length > 0);

            if (!inserted || !hasTail()) {
                try {
                    const dt = new DataTransfer();
                    dt.setData('text/plain', value);
                    el.dispatchEvent(new ClipboardEvent('paste', { bubbles: true, cancelable: true, clipboardData: dt }));
                } catch {
                    // ignore
                }
            }

            if (!hasTail()) {
                el.textContent = value;
                try {
                    el.dispatchEvent(
                        new InputEvent('beforeinput', { bubbles: true, cancelable: true, data: value, inputType: 'insertText' }),
                    );
                } catch {
                    // ignore
                }
                el.dispatchEvent(new InputEvent('input', { bubbles: true, data: value, inputType: 'insertText' }));
            }
            return true;
        }

        return false;
    }

    function readPromptValue(el) {
        if (!el) return '';
        if (el.tagName === 'TEXTAREA' || el.tagName === 'INPUT') {
            return (el.value || '').trim();
        }
        return (el.innerText || el.textContent || '').trim();
    }

    function dispatchRealisticClick(el) {
        if (!el) return;
        const rect = el.getBoundingClientRect();
        const clientX = rect.left + rect.width / 2;
        const clientY = rect.top + rect.height / 2;
        const baseOpts = {
            bubbles: true,
            composed: true,
            cancelable: true,
            view: window,
            clientX,
            clientY,
            button: 0,
            buttons: 1,
            detail: 1,
        };
        try {
            el.focus({ preventScroll: true });
        } catch {
            // ignore
        }
        if (typeof PointerEvent === 'function') {
            el.dispatchEvent(new PointerEvent('pointerdown', { ...baseOpts, isPrimary: true, pointerType: 'mouse' }));
        }
        el.dispatchEvent(new MouseEvent('mousedown', baseOpts));
        if (typeof PointerEvent === 'function') {
            el.dispatchEvent(new PointerEvent('pointerup', { ...baseOpts, isPrimary: true, pointerType: 'mouse', buttons: 0 }));
        }
        el.dispatchEvent(new MouseEvent('mouseup', { ...baseOpts, buttons: 0 }));
        el.dispatchEvent(new MouseEvent('click', { ...baseOpts, buttons: 0 }));
        try {
            el.click();
        } catch {
            // ignore
        }
    }

    function dispatchEnterKey(el) {
        if (!el) return;
        try {
            el.focus({ preventScroll: true });
        } catch {
            // ignore
        }
        const keyOpts = { key: 'Enter', code: 'Enter', keyCode: 13, which: 13, bubbles: true, cancelable: true };
        el.dispatchEvent(new KeyboardEvent('keydown', keyOpts));
        el.dispatchEvent(new KeyboardEvent('keypress', keyOpts));
        el.dispatchEvent(new KeyboardEvent('keyup', keyOpts));
    }

    function findSubmitButton(promptEl) {
        if (!promptEl) return null;
        const promptRect = promptEl.getBoundingClientRect();
        const isExcludedMeta = (meta) =>
            /tambah|add|upload|close|tutup|clear|hapus|bersihkan|remove|reset|dismiss|cancel|batal|pengaturan|setting|model|aspect|ratio|720p|1080p|x1|x2|x3|x4|×|✕/i.test(
                meta,
            );

        let container = promptEl.parentElement || promptEl.getRootNode()?.host;
        for (let depth = 0; depth < 7 && container; depth++) {
            const cRect = container.getBoundingClientRect();
            if (cRect.height > 460 && depth >= 2) {
                break;
            }
            const buttons = queryAllDeep('button, [role="button"]', container).filter((btn) => isElementVisible(btn));
            if (buttons.length >= 2) {
                const candidates = buttons.filter((btn) => {
                    const meta = `${btn.getAttribute('aria-label') || ''} ${btn.getAttribute('title') || ''} ${btn.innerText || ''}`.trim();
                    if (isExcludedMeta(meta)) {
                        return false;
                    }
                    const r = btn.getBoundingClientRect();
                    if (r.width > 74 || r.height > 74) {
                        return false; // ignore wide setting pills like "Video · 720p · 8 dtk · x1"
                    }
                    // Exclude the top-right '×' clear button even if it has no aria-label
                    const isTopClearZone = r.bottom <= promptRect.top + 36 && r.top <= promptRect.top + 12 && r.width <= 44;
                    return !isTopClearZone;
                });

                const sortBottomRight = (a, b) => {
                    const ar = a.getBoundingClientRect();
                    const br = b.getBoundingClientRect();
                    if (Math.abs(br.bottom - ar.bottom) > 10) {
                        return br.bottom - ar.bottom;
                    }
                    return br.right - ar.right;
                };

                // Priority 1: explicit generate / submit / arrow label or type="submit" (compact, rightmost bottom)
                const explicit = candidates
                    .filter((btn) => {
                        const meta = `${btn.getAttribute('aria-label') || ''} ${btn.getAttribute('title') || ''} ${btn.innerText || ''}`.trim();
                        return btn.type === 'submit' || /arrow_forward|kirim|buat|generate|create|submit|send|→/i.test(meta);
                    })
                    .sort(sortBottomRight);

                if (explicit.length > 0) {
                    return explicit[0];
                }

                // Priority 2: compact circular icon button positioned at the BOTTOM-RIGHT of the prompt box
                const iconButtons = candidates
                    .filter((btn) => {
                        const r = btn.getBoundingClientRect();
                        const txt = (btn.innerText || '').trim();
                        const isCompact = r.width >= 24 && r.width <= 68 && r.height >= 24 && r.height <= 68;
                        const hasSvgOrArrow = Boolean(btn.querySelector('svg, i, span')) || /→|arrow_forward/i.test(txt);
                        const isNotPlusOrBadge = !/^\+$/.test(txt) && !/video|image|x\d/i.test(txt);
                        const isBottomRight = r.left >= promptRect.left + 40 && r.bottom >= promptRect.bottom - 14;
                        return isCompact && hasSvgOrArrow && isNotPlusOrBadge && isBottomRight;
                    })
                    .sort(sortBottomRight);

                if (iconButtons.length > 0) {
                    return iconButtons[0];
                }
            }
            container = container.parentElement || container.getRootNode()?.host;
        }
        return null;
    }

    function findFileInput() {
        const inputs = queryAllDeep('input[type="file"]');
        return inputs.find((inp) => !inp.disabled) || null;
    }

    function attachBase64Image(fileInput, base64, mime, filename) {
        const binary = atob(base64);
        const bytes = new Uint8Array(binary.length);
        for (let i = 0; i < binary.length; i++) {
            bytes[i] = binary.charCodeAt(i);
        }
        const file = new File([bytes], filename || 'keyframe.png', { type: mime || 'image/png' });
        const dt = new DataTransfer();
        dt.items.add(file);
        fileInput.files = dt.files;
        fileInput.dispatchEvent(new Event('change', { bubbles: true }));
        fileInput.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function getMediaCardsSnapshot() {
        const allCards = [];
        const seenRoots = new Set();

        const videos = queryAllDeep('video');
        for (const video of videos) {
            if (!isElementVisible(video)) continue;
            let root = video.parentElement;
            for (let depth = 0; depth < 6 && root; depth++) {
                const r = root.getBoundingClientRect();
                if (r.width >= 150 && r.height >= 100 && r.width <= window.innerWidth * 0.9) {
                    const siblingVideos = root.querySelectorAll('video').length;
                    if (siblingVideos === 1) {
                        const parentVideos = root.parentElement ? root.parentElement.querySelectorAll('video').length : 2;
                        if (parentVideos > 1 || depth >= 3) {
                            break;
                        }
                    }
                }
                root = root.parentElement;
            }
            if (!root || seenRoots.has(root)) continue;
            seenRoots.add(root);

            const text = (root.innerText || '').trim();
            const isRendering = /\b\d{1,3}%\b/.test(text) || /(meningkatkan resolusi|upscaling|generating|mengantre)/i.test(text);
            const rect = root.getBoundingClientRect();

            allCards.push({
                root,
                video,
                cardIndex: allCards.length,
                captionText: text.replace(/\s+/g, ' ').trim(),
                videoSrc: video.currentSrc || video.src || '',
                isRendering,
                top: rect.top + window.scrollY,
                left: rect.left,
            });
        }

        // Count progress-only skeleton cards that may not have <video> mounted yet
        let activeRenderCount = allCards.filter((c) => c.isRendering).length;
        const pctNodes = Array.from(document.querySelectorAll('div, span')).filter((el) => {
            if (!isElementVisible(el) || el.children.length > 0) return false;
            const t = (el.textContent || '').trim();
            if (!/^\d{1,3}%$/.test(t)) return false;
            return !Array.from(seenRoots).some((r) => r.contains(el));
        });
        activeRenderCount += pctNodes.length;

        return { allCards, activeRenderCount };
    }

    function normalizeForMatch(text) {
        return (text || '')
            .toLowerCase()
            .replace(/\[character lock:[^\]]*\]/gi, '')
            .replace(/[^a-z0-9\u0600-\u06ff\s]+/gi, ' ')
            .replace(/\s+/g, ' ')
            .trim();
    }

    function pickCardForPrompt(completedCards, promptHint, fallbackIndex) {
        if (completedCards.length === 0) return null;
        const cleanHint = normalizeForMatch(promptHint);
        if (cleanHint.length >= 12) {
            const words = cleanHint.split(' ').filter((w) => w.length >= 4).slice(0, 12);
            let bestCard = null;
            let bestScore = 0;
            for (const card of completedCards) {
                const cap = normalizeForMatch(card.captionText);
                if (!cap) continue;
                let score = 0;
                for (const w of words) {
                    if (cap.includes(w)) score += 1;
                }
                if (score > bestScore) {
                    bestScore = score;
                    bestCard = card;
                }
            }
            if (bestCard && bestScore >= 2) {
                return bestCard;
            }
        }
        return completedCards[fallbackIndex] || completedCards[0] || null;
    }

    async function revealDownloadButton(card) {
        card.root.scrollIntoView({ behavior: 'instant', block: 'center' });
        await sleep(150);

        const rect = card.root.getBoundingClientRect();
        const evtOpts = {
            bubbles: true,
            cancelable: true,
            clientX: rect.left + rect.width * 0.5,
            clientY: rect.top + rect.height * 0.5,
        };
        for (const target of [card.root, card.video]) {
            target.dispatchEvent(new PointerEvent('pointerenter', evtOpts));
            target.dispatchEvent(new PointerEvent('pointerover', evtOpts));
            target.dispatchEvent(new MouseEvent('mouseenter', evtOpts));
            target.dispatchEvent(new MouseEvent('mouseover', evtOpts));
            target.dispatchEvent(new MouseEvent('mousemove', evtOpts));
        }

        await sleep(250);

        const searchButtons = () => {
            // Check buttons inside card first, then floating action rails positioned near card's right edge
            const scoped = Array.from(card.root.querySelectorAll('button'));
            const floating = Array.from(document.querySelectorAll('button')).filter((btn) => {
                if (!isElementVisible(btn)) return false;
                const r = btn.getBoundingClientRect();
                const nearX = r.left >= rect.left && r.right <= rect.right + 90;
                const nearY = r.top >= rect.top - 40 && r.bottom <= rect.bottom + 40;
                return nearX && nearY;
            });

            const combined = Array.from(new Set([...scoped, ...floating])).filter((btn) => isElementVisible(btn));

            // 1. Explicit aria-label / title / material symbol name
            const explicit = combined.find((btn) => {
                const meta = `${btn.getAttribute('aria-label') || ''} ${btn.getAttribute('title') || ''} ${btn.innerText || ''}`.trim();
                return /(unduh|download|file_download|save_alt|vertical_align_bottom)/i.test(meta);
            });
            if (explicit) return explicit;

            // 2. Fallback: look for the vertical action rail along the right side (seen in Flow media overlay: +, download, duplicate...)
            const railButtons = combined
                .filter((btn) => {
                    const r = btn.getBoundingClientRect();
                    return r.left >= rect.right - 60 && r.width <= 52 && r.height <= 52 && Boolean(btn.querySelector('svg'));
                })
                .sort((a, b) => a.getBoundingClientRect().top - b.getBoundingClientRect().top);

            if (railButtons.length >= 2) {
                return railButtons[1]; // second icon from top in Flow's right rail is Download
            }
            return null;
        };

        return searchButtons();
    }

    function findResolutionMenuOption(targetQuality) {
        const pattern =
            targetQuality === '4k'
                ? /\b4k\b/i
                : targetQuality === '720p'
                  ? /(720p|ukuran asli|original)/i
                  : /(1080p|\b2k\b)/i;

        // Popover container containing resolution text like 720p + (1080p or 4K)
        const containers = queryAllDeep('[role="menu"], [role="listbox"], [role="dialog"], div, ul').filter((el) => {
            if (!isElementVisible(el)) return false;
            const t = el.innerText || '';
            return t.length < 400 && /720p/i.test(t) && (/(1080p|\b4k\b|270p)/i.test(t));
        });

        // Sort smallest container first (closest menu wrapper)
        containers.sort((a, b) => (a.innerText || '').length - (b.innerText || '').length);
        const menu = containers[0];
        if (!menu) return null;

        const items = Array.from(menu.querySelectorAll('button, [role="menuitem"], [role="option"], a, li, div')).filter((el) => {
            if (!isElementVisible(el)) return false;
            const txt = (el.innerText || '').trim();
            return txt.length > 0 && txt.length < 90 && pattern.test(txt);
        });

        items.sort((a, b) => (a.innerText || '').length - (b.innerText || '').length);
        return items[0] || null;
    }

    async function handleSubmitFlowShot(message) {
        if (hasHumanVerificationGate()) {
            return {
                ok: false,
                blockedByCaptcha: true,
                error: 'Terdeteksi verifikasi manusia / CAPTCHA pada halaman. Silakan selesaikan manual terlebih dahulu.',
            };
        }

        const blockErr = detectBlockingError();
        if (blockErr) {
            return { ok: false, blockingError: true, error: blockErr };
        }

        const promptEl = findPromptInput();
        if (!promptEl) {
            return {
                ok: false,
                error: 'Kotak prompt Google Flow ("Apa yang ingin Anda buat?") tidak ditemukan. Pastikan Anda sudah membuka editor proyek Google Flow.',
            };
        }

        const filledPrompt = setReactCompatibleValue(promptEl, message.prompt || '');
        let attachedImage = false;
        let imageNote = '';

        if (message.imageBase64) {
            const fileInput = findFileInput();
            if (fileInput) {
                try {
                    attachBase64Image(fileInput, message.imageBase64, message.imageMime, message.imageFilename);
                    attachedImage = true;
                } catch (err) {
                    imageNote = err?.message || 'Gagal melampirkan gambar keyframe ke Flow.';
                }
            } else {
                imageNote = 'Input upload gambar belum terbuka di Flow; unduh gambar lalu tarik manual jika memakai mode Frame-to-Video.';
            }
        }

        if (!message.autoSubmit) {
            return { ok: filledPrompt, submitted: false, attachedImage, imageNote };
        }

        let submitBtn = null;
        for (let attempt = 0; attempt < 8; attempt++) {
            await sleep(160);
            submitBtn = findSubmitButton(promptEl);
            if (submitBtn && !submitBtn.disabled && submitBtn.getAttribute('aria-disabled') !== 'true') {
                break;
            }
        }

        if (!submitBtn) {
            return {
                ok: false,
                error: 'Prompt terisi, tetapi tombol Generate (→) tidak ditemukan di halaman Flow. Silakan klik panah → secara manual.',
            };
        }

        if (submitBtn.disabled || submitBtn.getAttribute('aria-disabled') === 'true') {
            return {
                ok: false,
                error: 'Tombol Generate (→) masih nonaktif (mungkin antrean penuh atau prompt ditolak Flow).',
            };
        }

        const beforePrompt = readPromptValue(promptEl);
        const beforeActiveCount = getMediaCardsSnapshot().activeRenderCount;
        const btnLabel = (submitBtn.getAttribute('aria-label') || submitBtn.innerText || submitBtn.tagName).trim().slice(0, 40);

        dispatchRealisticClick(submitBtn);
        const parentForm = submitBtn.closest?.('form');
        if (parentForm?.requestSubmit) {
            try {
                parentForm.requestSubmit(submitBtn);
            } catch {
                // ignore if button is not form submitter
            }
        }

        const isSubmitted = () => {
            const cur = readPromptValue(promptEl);
            const curActive = getMediaCardsSnapshot().activeRenderCount;
            return cur === '' || cur.length < Math.floor(beforePrompt.length * 0.5) || curActive > beforeActiveCount;
        };

        for (let w = 0; w < 8; w++) {
            await sleep(250);
            if (isSubmitted()) break;
        }

        let afterErr = detectBlockingError();
        if (afterErr) {
            return { ok: false, blockingError: true, error: afterErr };
        }

        if (!isSubmitted()) {
            dispatchEnterKey(promptEl);
            await sleep(800);
            if (!isSubmitted()) {
                const retryBtn = findSubmitButton(promptEl);
                if (retryBtn && !retryBtn.disabled && retryBtn.getAttribute('aria-disabled') !== 'true') {
                    dispatchRealisticClick(retryBtn);
                    for (let w = 0; w < 5; w++) {
                        await sleep(250);
                        if (isSubmitted()) break;
                    }
                }
            }
            afterErr = detectBlockingError();
            if (afterErr) {
                return { ok: false, blockingError: true, error: afterErr };
            }
        }

        if (!isSubmitted()) {
            return {
                ok: false,
                error: `Prompt terisi ke Flow, namun klik otomatis tombol [${btnLabel}] & Enter belum memicu generate (sisa teks: ${readPromptValue(promptEl).length} huruf). Di browser dengan BOTFLOW, gunakan tombol "Isi Saja" lalu klik → manual, atau jalankan antrean otomatis di browser tanpa BOTFLOW.`,
            };
        }

        return { ok: true, submitted: true, attachedImage, imageNote };
    }

    async function handleUpscaleAndDownload(message) {
        if (hasHumanVerificationGate()) {
            return {
                ok: false,
                blockedByCaptcha: true,
                error: 'Terdeteksi verifikasi manusia / CAPTCHA. Selesaikan manual terlebih dahulu.',
            };
        }

        const snapshot = getMediaCardsSnapshot();
        const completed = snapshot.allCards.filter((c) => !c.isRendering);
        if (completed.length === 0) {
            return {
                ok: false,
                error: 'Belum ada video yang selesai dirender di halaman Google Flow ini.',
            };
        }

        const card = pickCardForPrompt(completed, message.promptHint || '', message.fallbackIndex || 0);
        if (!card) {
            return { ok: false, error: 'Kartu video target tidak ditemukan di halaman Flow.' };
        }

        const dlBtn = await revealDownloadButton(card);
        if (!dlBtn) {
            return {
                ok: false,
                error: 'Tombol Download (↓) tidak terdeteksi saat mengarahkan kursor ke kartu video. Coba arahkan mouse ke kartu video atau gunakan mode hover Flow.',
            };
        }

        dlBtn.click();

        let optionEl = null;
        for (let i = 0; i < 24; i++) {
            await sleep(120);
            optionEl = findResolutionMenuOption(message.targetQuality || '1080p');
            if (optionEl) break;
        }

        if (!optionEl) {
            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
            return {
                ok: false,
                error: `Menu resolusi "${(message.targetQuality || '1080p').toUpperCase()}" tidak muncul pada popover Google Flow.`,
            };
        }

        const optText = (optionEl.innerText || '').replace(/\s+/g, ' ').trim();
        const isDisabled = optionEl.disabled || optionEl.getAttribute('aria-disabled') === 'true';
        if (isDisabled) {
            document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
            return {
                ok: false,
                blockingError: true,
                error: `Opsi "${optText}" sedang nonaktif (kemungkinan kredit 4K habis atau masih diproses).`,
            };
        }

        optionEl.click();
        await sleep(500);

        const afterErr = detectBlockingError();
        if (afterErr) {
            return { ok: false, blockingError: true, error: afterErr };
        }

        return {
            ok: true,
            cardIndex: card.cardIndex,
            clickedText: optText,
            videoSrc: card.videoSrc,
        };
    }

    window.__sinemaFlowMessageHandler = (message, _sender, sendResponse) => {
        if (!message || typeof message.type !== 'string') {
            return false;
        }

        if (message.type === 'SCAN_FLOW_PAGE') {
            const snapshot = getMediaCardsSnapshot();
            const pEl = findPromptInput();
            sendResponse({
                ok: true,
                version: ASSISTANT_VERSION,
                hasPromptInput: Boolean(pEl),
                promptLength: pEl ? readPromptValue(pEl).length : 0,
                captchaDetected: hasHumanVerificationGate(),
                blockingError: detectBlockingError(),
                activeRenderCount: snapshot.activeRenderCount,
                completedCount: snapshot.allCards.filter((c) => !c.isRendering).length,
                completedCards: snapshot.allCards
                    .filter((c) => !c.isRendering)
                    .map((c) => ({
                        cardIndex: c.cardIndex,
                        captionText: c.captionText,
                        videoSrc: c.videoSrc,
                    })),
            });
            return false;
        }

        if (message.type === 'FILL_FLOW_SHOT' || message.type === 'SUBMIT_FLOW_SHOT') {
            handleSubmitFlowShot({
                ...message,
                autoSubmit: message.type === 'SUBMIT_FLOW_SHOT' || Boolean(message.autoSubmit),
            })
                .then((res) => sendResponse(res))
                .catch((err) => sendResponse({ ok: false, error: err?.message || 'Gagal mengisi form Flow.' }));
            return true;
        }

        if (message.type === 'UPSCALE_AND_DOWNLOAD_CARD') {
            handleUpscaleAndDownload(message)
                .then((res) => sendResponse(res))
                .catch((err) => sendResponse({ ok: false, error: err?.message || 'Gagal mengupscale & mengunduh video.' }));
            return true;
        }

        return false;
    };

    chrome.runtime.onMessage.addListener(window.__sinemaFlowMessageHandler);
})();
