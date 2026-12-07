import type { MotionDrawFn } from '@/render/motion/renderers/types';

function hexToRgb(hex: string): [number, number, number] {
    const clean = hex.replace('#', '').trim();
    if (/^[0-9a-fA-F]{6}$/.test(clean)) {
        return [
            parseInt(clean.slice(0, 2), 16),
            parseInt(clean.slice(2, 4), 16),
            parseInt(clean.slice(4, 6), 16),
        ];
    }
    if (/^[0-9a-fA-F]{3}$/.test(clean)) {
        return [
            parseInt(clean[0] + clean[0], 16),
            parseInt(clean[1] + clean[1], 16),
            parseInt(clean[2] + clean[2], 16),
        ];
    }
    return [245, 158, 11];
}

function rgba(rgb: [number, number, number], alpha: number): string {
    return `rgba(${rgb[0]}, ${rgb[1]}, ${rgb[2]}, ${Math.max(0, Math.min(1, alpha)).toFixed(3)})`;
}

function easeOutCubic(x: number): number {
    const t = Math.max(0, Math.min(1, x));
    return 1 - Math.pow(1 - t, 3);
}

function easeOutBack(x: number): number {
    const t = Math.max(0, Math.min(1, x));
    const c1 = 1.70158;
    const c3 = c1 + 1;
    return 1 + c3 * Math.pow(t - 1, 3) + c1 * Math.pow(t - 1, 2);
}

function seedFromString(input: string): number {
    let hash = 2166136261;
    for (let i = 0; i < input.length; i++) {
        hash ^= input.charCodeAt(i);
        hash = Math.imul(hash, 16777619);
    }
    return hash >>> 0;
}

function chunkIntoBeats(words: string[], maxCharsPerBeat = 22): string[][] {
    if (words.length === 0) {
        return [['SINEMA', 'STUDIO']];
    }

    const beats: string[][] = [];
    let current: string[] = [];
    let currentLen = 0;

    for (const word of words) {
        const nextLen = currentLen + (current.length > 0 ? 1 : 0) + word.length;
        if (current.length >= 3 || (current.length >= 2 && nextLen > maxCharsPerBeat)) {
            beats.push(current);
            current = [word];
            currentLen = word.length;
        } else {
            current.push(word);
            currentLen = nextLen;
        }
    }

    if (current.length > 0) {
        beats.push(current);
    }

    return beats;
}

function pickImpactWordIndex(beat: string[], beatProgress: number): number {
    if (beat.length <= 1) {
        return 0;
    }
    const stopWords = new Set(['di', 'ke', 'dari', 'yang', 'dan', 'atau', 'ini', 'itu', 'bisa', 'akan', 'saat', 'jika', 'tapi', 'untuk']);
    let bestIdx = beat.length - 1;
    let bestScore = -1;

    beat.forEach((word, idx) => {
        const normalized = word.toLowerCase().replace(/[^a-z0-9]/g, '');
        const lengthScore = normalized.length;
        const stopPenalty = stopWords.has(normalized) ? -10 : 0;
        const score = lengthScore + stopPenalty + idx * 0.25;
        if (score > bestScore) {
            bestScore = score;
            bestIdx = idx;
        }
    });

    // Early in the beat, highlight sequentially before locking onto the power word.
    if (beatProgress < 0.35 && beat.length > 1) {
        return Math.min(beat.length - 1, Math.floor((beatProgress / 0.35) * beat.length));
    }

    return bestIdx;
}

export const drawKineticTypographyScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    const durationSec = Math.max(0.8, scene.duration_ms / 1000);
    const progress = Math.max(0, Math.min(1, t / durationSec));
    const accent = plan.palette.accent || '#F59E0B';
    const accentRgb = hexToRgb(accent);
    const minDim = Math.min(w, h);
    const isPortrait = h > w;

    const words = (scene.narration || scene.title_big || 'SINEMA STUDIO')
        .split(/\s+/)
        .filter(Boolean);
    const beats = chunkIntoBeats(words, isPortrait ? 18 : 24);
    const rawBeatIdx = Math.min(beats.length - 1, Math.floor(progress * beats.length));
    const beatSlice = 1 / Math.max(1, beats.length);
    const beatProgress = Math.max(0, Math.min(1, (progress - rawBeatIdx * beatSlice) / beatSlice));

    const currentBeat = beats[rawBeatIdx] ?? ['SINEMA', 'STUDIO'];
    const prevBeat = rawBeatIdx > 0 ? beats[rawBeatIdx - 1] : null;
    const impactIdx = pickImpactWordIndex(currentBeat, beatProgress);

    // 1. Deep Obsidian-Navy Atmospheric Backdrop
    const bgGrad = ctx.createLinearGradient(0, 0, w * 0.35, h);
    bgGrad.addColorStop(0, '#04060D');
    bgGrad.addColorStop(0.5, '#09101E');
    bgGrad.addColorStop(1, '#030409');
    ctx.fillStyle = bgGrad;
    ctx.fillRect(0, 0, w, h);

    // Volumetric moving spotlights
    const spotX = w * (0.5 + Math.sin(t * 0.85) * 0.14);
    const spotY = h * (0.43 + Math.cos(t * 0.65) * 0.06);
    const spotR = minDim * (0.72 + Math.sin(t * 2.2) * 0.05);
    const warmGlow = ctx.createRadialGradient(spotX, spotY, 0, spotX, spotY, spotR);
    warmGlow.addColorStop(0, rgba(accentRgb, 0.24));
    warmGlow.addColorStop(0.42, rgba(accentRgb, 0.08));
    warmGlow.addColorStop(1, 'rgba(0,0,0,0)');
    ctx.fillStyle = warmGlow;
    ctx.fillRect(0, 0, w, h);

    const coolGlow = ctx.createRadialGradient(w * 0.85, h * 0.18, 0, w * 0.85, h * 0.18, minDim * 0.65);
    coolGlow.addColorStop(0, 'rgba(56, 189, 248, 0.10)');
    coolGlow.addColorStop(1, 'rgba(0,0,0,0)');
    ctx.fillStyle = coolGlow;
    ctx.fillRect(0, 0, w, h);

    // Subtle technical cinema grid
    ctx.save();
    ctx.strokeStyle = 'rgba(255, 255, 255, 0.028)';
    ctx.lineWidth = 1;
    const gridStep = Math.round(minDim * 0.12);
    for (let gx = (w % gridStep) / 2; gx < w; gx += gridStep) {
        ctx.beginPath();
        ctx.moveTo(gx, 0);
        ctx.lineTo(gx, h);
        ctx.stroke();
    }
    for (let gy = (h % gridStep) / 2; gy < h; gy += gridStep) {
        ctx.beginPath();
        ctx.moveTo(0, gy);
        ctx.lineTo(w, gy);
        ctx.stroke();
    }
    ctx.restore();

    // 2. Deterministic Camera Push-in + Micro-Beat Impulse
    const beatPunch = beatProgress < 0.16 ? (1 - beatProgress / 0.16) : 0;
    const camScale = 1 + progress * 0.045 + beatPunch * 0.015;
    const shakeX = beatPunch * Math.sin(t * 60) * 2.2;
    const shakeY = beatPunch * Math.cos(t * 53) * 1.8;

    ctx.save();
    ctx.translate(w / 2 + shakeX, h / 2 + shakeY);
    ctx.scale(camScale, camScale);
    ctx.translate(-w / 2, -h / 2);

    // 3. Parallax Ghosted Watermark Typography
    const heroWatermark = (currentBeat[impactIdx] || scene.title_big || 'SINEMA').toUpperCase().replace(/[^A-Z0-9\s-]/g, '');
    if (heroWatermark) {
        ctx.save();
        const wmSize = Math.round(minDim * (isPortrait ? 0.24 : 0.22));
        ctx.font = `900 ${wmSize}px "Plus Jakarta Sans", sans-serif`;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.strokeStyle = rgba(accentRgb, 0.075);
        ctx.lineWidth = Math.max(1.5, minDim * 0.003);
        const driftX = (0.5 - progress) * w * 0.18;
        ctx.strokeText(heroWatermark, w / 2 + driftX, h * 0.43);
        ctx.restore();
    }

    // 4. Deterministic Floating Embers / Bokeh Particles
    const baseSeed = seedFromString(scene.id || 's1');
    for (let i = 0; i < 22; i++) {
        const s1 = ((baseSeed + i * 7919) % 1000) / 1000;
        const s2 = ((baseSeed + i * 104729) % 1000) / 1000;
        const speed = 0.06 + s1 * 0.14;
        const px = ((s1 * w + Math.sin(t * (0.6 + s2) + i) * 18) % w + w) % w;
        const py = (((s2 - t * speed) % 1 + 1) % 1) * h;
        const radius = 1.2 + s1 * 3.4;
        const alpha = (0.14 + 0.35 * Math.abs(Math.sin(t * 1.8 + i))) * (i % 3 === 0 ? 1 : 0.65);

        ctx.beginPath();
        ctx.arc(px, py, radius, 0, Math.PI * 2);
        ctx.fillStyle = i % 4 === 0 ? `rgba(255, 255, 255, ${alpha.toFixed(3)})` : rgba(accentRgb, alpha);
        ctx.fill();
    }

    // 5. Center Hero Phrase Composition (Positioned cleanly in upper-mid safe zone)
    const entryEase = easeOutBack(Math.min(1, beatProgress / 0.28));
    const exitFade = beatProgress > 0.9 ? 1 - (beatProgress - 0.9) / 0.1 : 1;
    const textAlpha = Math.max(0.05, Math.min(1, Math.min(1, beatProgress / 0.12) * exitFade));
    const slideOffset = (1 - easeOutCubic(Math.min(1, beatProgress / 0.24))) * (minDim * 0.035);

    const centerY = h * (isPortrait ? 0.43 : 0.47);
    const eyebrowText = (prevBeat ? prevBeat.join(' ') : scene.title_small || scene.title_big || '').toUpperCase().trim();

    if (eyebrowText) {
        ctx.save();
        ctx.globalAlpha = textAlpha * 0.55;
        ctx.font = `700 ${Math.round(minDim * 0.028)}px "Plus Jakarta Sans", sans-serif`;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillStyle = '#94A3B8';
        ctx.fillText(eyebrowText.slice(0, 38), w / 2, centerY - minDim * 0.19 - slideOffset * 0.4);
        ctx.restore();
    }

    const baseFontSize = Math.round(minDim * (isPortrait ? 0.088 : 0.085));
    const heroFontSize = Math.round(baseFontSize * 1.26);
    const maxBeatWidth = w * 0.84;

    // Auto-scale font down cleanly if a beat has a very long word
    let scaleFit = 1;
    currentBeat.forEach((word, idx) => {
        const size = idx === impactIdx ? heroFontSize : baseFontSize;
        ctx.font = `${idx === impactIdx ? 900 : 800} ${size}px "Plus Jakarta Sans", sans-serif`;
        const measured = ctx.measureText(word.toUpperCase()).width;
        if (measured > maxBeatWidth) {
            scaleFit = Math.min(scaleFit, maxBeatWidth / measured);
        }
    });

    const lineGap = Math.round(baseFontSize * 1.28 * scaleFit);
    const blockStartY = centerY - ((currentBeat.length - 1) * lineGap) / 2 + slideOffset;

    ctx.save();
    ctx.globalAlpha = textAlpha;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';

    currentBeat.forEach((rawWord, idx) => {
        const word = rawWord.toUpperCase();
        const isHero = idx === impactIdx;
        const size = Math.round((isHero ? heroFontSize : baseFontSize) * scaleFit);
        const wordScale = isHero ? (0.86 + 0.14 * entryEase) : (0.94 + 0.06 * entryEase);
        const y = blockStartY + idx * lineGap;

        ctx.save();
        ctx.translate(w / 2, y);
        ctx.scale(wordScale, wordScale);
        ctx.font = `${isHero ? 900 : 800} ${size}px "Plus Jakarta Sans", sans-serif`;

        const tw = ctx.measureText(word).width;

        if (isHero) {
            // Slanted neon accent highlight pill behind the focal power word
            const padX = size * 0.28;
            const padY = size * 0.16;
            const barW = (tw + padX * 2) * easeOutCubic(Math.min(1, beatProgress / 0.3));
            ctx.fillStyle = rgba(accentRgb, 0.16);
            ctx.beginPath();
            ctx.roundRect(-barW / 2, -size * 0.52 - padY * 0.4, barW, size * 1.04 + padY * 0.8, 12);
            ctx.fill();

            ctx.shadowColor = rgba(accentRgb, 0.72);
            ctx.shadowBlur = 26;
            const textGrad = ctx.createLinearGradient(0, -size * 0.5, 0, size * 0.5);
            textGrad.addColorStop(0, '#FFFBEB');
            textGrad.addColorStop(0.45, accent);
            textGrad.addColorStop(1, '#EA580C');
            ctx.fillStyle = textGrad;
            ctx.fillText(word, 0, 0);

            // Animated underline sweep
            ctx.shadowBlur = 0;
            const underlineW = tw * easeOutCubic(Math.min(1, beatProgress / 0.35));
            const ulGrad = ctx.createLinearGradient(-underlineW / 2, 0, underlineW / 2, 0);
            ulGrad.addColorStop(0, rgba(accentRgb, 0.1));
            ulGrad.addColorStop(0.5, accent);
            ulGrad.addColorStop(1, '#FFFBEB');
            ctx.fillStyle = ulGrad;
            ctx.fillRect(-underlineW / 2, size * 0.56, underlineW, Math.max(4, Math.round(size * 0.075)));
        } else {
            ctx.shadowColor = 'rgba(0, 0, 0, 0.85)';
            ctx.shadowBlur = 16;
            ctx.fillStyle = '#F8FAFC';
            ctx.fillText(word, 0, 0);
        }
        ctx.restore();
    });
    ctx.restore();

    ctx.restore(); // End camera transform

    // 6. Radial Cinema Vignette
    const vignette = ctx.createRadialGradient(w / 2, h / 2, minDim * 0.3, w / 2, h / 2, Math.max(w, h) * 0.76);
    vignette.addColorStop(0, 'rgba(0, 0, 0, 0)');
    vignette.addColorStop(1, 'rgba(2, 4, 10, 0.72)');
    ctx.fillStyle = vignette;
    ctx.fillRect(0, 0, w, h);

    // 7. Anamorphic Letterbox Framing & Viewfinder Brackets
    const barH = Math.round(h * (isPortrait ? 0.042 : 0.07));
    ctx.fillStyle = 'rgba(2, 3, 7, 0.92)';
    ctx.fillRect(0, 0, w, barH);
    ctx.fillRect(0, h - barH, w, barH);

    ctx.fillStyle = rgba(accentRgb, 0.35);
    ctx.fillRect(0, barH - 1, w, 1);
    ctx.fillRect(0, h - barH, w, 1);

    // Top HUD progress sweep & scene marker
    const hudPad = Math.round(w * 0.06);
    const barY = barH + Math.round(minDim * 0.025);
    ctx.fillStyle = 'rgba(255, 255, 255, 0.1)';
    ctx.fillRect(hudPad, barY, w - hudPad * 2, 3);
    ctx.fillStyle = accent;
    ctx.fillRect(hudPad, barY, (w - hudPad * 2) * progress, 3);

    // Subtle corner brackets inside safe frame
    const bracketLen = Math.round(minDim * 0.032);
    const bx1 = hudPad;
    const bx2 = w - hudPad;
    const by1 = barY + Math.round(minDim * 0.024);
    const by2 = h - barH - Math.round(minDim * 0.024);

    ctx.strokeStyle = rgba(accentRgb, 0.45);
    ctx.lineWidth = 2;
    ctx.beginPath();
    // Top-left
    ctx.moveTo(bx1, by1 + bracketLen);
    ctx.lineTo(bx1, by1);
    ctx.lineTo(bx1 + bracketLen, by1);
    // Top-right
    ctx.moveTo(bx2 - bracketLen, by1);
    ctx.lineTo(bx2, by1);
    ctx.lineTo(bx2, by1 + bracketLen);
    // Bottom-left
    ctx.moveTo(bx1, by2 - bracketLen);
    ctx.lineTo(bx1, by2);
    ctx.lineTo(bx1 + bracketLen, by2);
    // Bottom-right
    ctx.moveTo(bx2 - bracketLen, by2);
    ctx.lineTo(bx2, by2);
    ctx.lineTo(bx2, by2 - bracketLen);
    ctx.stroke();

    // Scene opening cinema exposure fade-in (first 0.22s)
    if (t < 0.22) {
        ctx.fillStyle = `rgba(0, 0, 0, ${(1 - t / 0.22).toFixed(3)})`;
        ctx.fillRect(0, 0, w, h);
    }
};
