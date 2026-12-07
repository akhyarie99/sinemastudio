import {
    DEFAULT_KINETIC_CONFIG,
    type KineticAnchorPosition,
    type KineticEnterFrom,
    type KineticExitTo,
    type KineticLayoutPreset,
    type KineticStyleConfig,
    type KineticWeightMode,
    type MotionDrawFn,
} from '@/render/motion/renderers/types';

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

function shiftRgb(rgb: [number, number, number], delta: number): [number, number, number] {
    return [
        Math.max(0, Math.min(255, Math.round(rgb[0] + delta))),
        Math.max(0, Math.min(255, Math.round(rgb[1] + delta))),
        Math.max(0, Math.min(255, Math.round(rgb[2] + delta))),
    ];
}

function isLightRgb(rgb: [number, number, number]): boolean {
    return 0.299 * rgb[0] + 0.587 * rgb[1] + 0.114 * rgb[2] > 145;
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

function easeInCubic(x: number): number {
    const t = Math.max(0, Math.min(1, x));
    return t * t * t;
}

function seedFromString(input: string): number {
    let hash = 2166136261;
    for (let i = 0; i < input.length; i++) {
        hash ^= input.charCodeAt(i);
        hash = Math.imul(hash, 16777619);
    }
    return hash >>> 0;
}

function mergeConfig(raw?: KineticStyleConfig, planAccent?: string): KineticStyleConfig {
    if (!raw) {
        return {
            ...DEFAULT_KINETIC_CONFIG,
            accentColor: planAccent || DEFAULT_KINETIC_CONFIG.accentColor,
            effects: { ...DEFAULT_KINETIC_CONFIG.effects },
        };
    }

    return {
        ...DEFAULT_KINETIC_CONFIG,
        ...raw,
        effects: {
            ...DEFAULT_KINETIC_CONFIG.effects,
            ...(raw.effects ?? {}),
        },
    };
}

function chunkIntoBeats(words: string[], maxWordsPerBeat: number, maxCharsPerBeat: number): string[][] {
    if (words.length === 0) {
        return [['SINEMA', 'STUDIO']];
    }

    const beats: string[][] = [];
    let current: string[] = [];
    let currentLen = 0;

    for (const word of words) {
        const nextLen = currentLen + (current.length > 0 ? 1 : 0) + word.length;
        if (current.length >= maxWordsPerBeat || (current.length >= 2 && nextLen > maxCharsPerBeat)) {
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
    const stopWords = new Set([
        'di',
        'ke',
        'dari',
        'yang',
        'dan',
        'atau',
        'ini',
        'itu',
        'bisa',
        'akan',
        'saat',
        'jika',
        'tapi',
        'untuk',
        'sih',
        'gak',
    ]);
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

    if (beatProgress < 0.25 && beat.length > 1) {
        return Math.min(beat.length - 1, Math.floor((beatProgress / 0.25) * beat.length));
    }

    return bestIdx;
}

function resolveWeights(mode: KineticWeightMode): { support: number; hero: number } {
    switch (mode) {
        case 'thin':
            return { support: 300, hero: 500 };
        case 'bold':
            return { support: 700, hero: 800 };
        case 'ultra':
            return { support: 800, hero: 900 };
        case 'mixed':
        default:
            return { support: 300, hero: 900 };
    }
}

function resolveAnchor(pos: KineticAnchorPosition, w: number, h: number, isPortrait: boolean): { x: number; y: number } {
    switch (pos) {
        case 'upper':
            return { x: w * 0.5, y: h * (isPortrait ? 0.34 : 0.36) };
        case 'lower':
            return { x: w * 0.5, y: h * (isPortrait ? 0.56 : 0.6) };
        case 'left':
            return { x: w * 0.36, y: h * (isPortrait ? 0.44 : 0.48) };
        case 'right':
            return { x: w * 0.64, y: h * (isPortrait ? 0.44 : 0.48) };
        case 'center':
        default:
            return { x: w * 0.5, y: h * (isPortrait ? 0.44 : 0.48) };
    }
}

const PRESET_CYCLE: Array<Exclude<KineticLayoutPreset, 'auto'>> = [
    'corner_3d',
    'slam_center',
    'diagonal_slash',
    'editorial_split',
    'orbit_stack',
];

const ENTER_CYCLE: Array<Exclude<KineticEnterFrom, 'auto'>> = [
    'corner_turn',
    'left',
    'bottom',
    'right',
    'zoom',
    'top',
];

const EXIT_CYCLE: Array<Exclude<KineticExitTo, 'auto' | 'none'>> = [
    'orbit_turn',
    'right',
    'top',
    'left',
    'zoom_out',
    'bottom',
];

function computeDirectionalMotion(
    enterFrom: KineticEnterFrom,
    exitTo: KineticExitTo,
    beatIdx: number,
    seed: number,
    beatProgress: number,
    minDim: number,
): { dx: number; dy: number; scale: number; rotRad: number; alpha: number } {
    const chosenEnter: Exclude<KineticEnterFrom, 'auto'> =
        enterFrom === 'auto' ? ENTER_CYCLE[(seed + beatIdx) % ENTER_CYCLE.length] : enterFrom;
    const chosenExit: Exclude<KineticExitTo, 'auto'> =
        exitTo === 'auto' ? EXIT_CYCLE[(seed + beatIdx) % EXIT_CYCLE.length] : exitTo;

    const enterT = Math.min(1, beatProgress / 0.28);
    const enterEase = easeOutBack(enterT);
    const enterRem = 1 - easeOutCubic(enterT);

    const exitStart = 0.82;
    const exitT = beatProgress > exitStart ? (beatProgress - exitStart) / (1 - exitStart) : 0;
    const exitEase = easeInCubic(exitT);

    let dx = 0;
    let dy = 0;
    let scale = 1;
    let rotRad = 0;
    let alpha = Math.min(1, beatProgress / 0.12);

    const dist = minDim * 0.24;

    switch (chosenEnter) {
        case 'left':
            dx -= enterRem * dist;
            break;
        case 'right':
            dx += enterRem * dist;
            break;
        case 'top':
            dy -= enterRem * dist * 0.8;
            break;
        case 'bottom':
            dy += enterRem * dist * 0.8;
            break;
        case 'zoom':
            scale *= 0.65 + 0.35 * enterEase;
            break;
        case 'corner_turn':
            dx += enterRem * dist * 0.35;
            rotRad -= enterRem * 0.14;
            scale *= 0.88 + 0.12 * enterEase;
            break;
    }

    if (chosenExit !== 'none' && exitT > 0) {
        alpha *= Math.max(0.05, 1 - exitEase * 0.9);
        switch (chosenExit) {
            case 'left':
                dx -= exitEase * dist;
                break;
            case 'right':
                dx += exitEase * dist;
                break;
            case 'top':
                dy -= exitEase * dist * 0.8;
                break;
            case 'bottom':
                dy += exitEase * dist * 0.8;
                break;
            case 'zoom_out':
                scale *= 1 + exitEase * 0.35;
                break;
            case 'orbit_turn':
                dx -= exitEase * dist * 0.45;
                rotRad += exitEase * 0.22;
                break;
        }
    }

    return { dx, dy, scale, rotRad, alpha };
}

function drawCorner3DScene(
    ctx: CanvasRenderingContext2D,
    beat: string[],
    beatProgress: number,
    anchor: { x: number; y: number },
    cfg: KineticStyleConfig,
    weights: { support: number; hero: number },
    minDim: number,
    isPortrait: boolean,
): void {
    // Split words into Left Wall (2-4 words) & Right Wall (2-4 words)
    const splitAt = Math.max(1, Math.ceil(beat.length * 0.52));
    const leftWords = beat.slice(0, splitAt);
    const rightWords = beat.slice(splitAt);
    if (rightWords.length === 0 && leftWords.length > 1) {
        rightWords.push(leftWords.pop()!);
    }

    const baseSize = Math.round(minDim * (isPortrait ? 0.068 : 0.072) * cfg.fontScale);
    const tiltRad = (Math.max(-24, Math.min(24, cfg.tiltDeg)) * Math.PI) / 180;
    const orbitPhase = Math.sin(beatProgress * Math.PI * 1.15 - 0.35);

    // 3D foreshortening of left vs right walls around the vertical corner axis
    const leftScaleX = Math.max(0.45, Math.min(1.05, 0.84 + orbitPhase * 0.18));
    const rightScaleX = Math.max(0.45, Math.min(1.05, 0.88 - orbitPhase * 0.16));
    const leftSkewY = Math.tan(tiltRad * (0.85 - orbitPhase * 0.25));
    const rightSkewY = -Math.tan(tiltRad * (0.85 + orbitPhase * 0.25));

    const cornerX = anchor.x - minDim * 0.02 + orbitPhase * minDim * 0.035;
    const gutter = Math.max(8, minDim * 0.018);

    // Subtle 3D corner lighting divider behind the intersection
    if (cfg.effects.glow) {
        const edgeGrad = ctx.createLinearGradient(cornerX, anchor.y - minDim * 0.25, cornerX, anchor.y + minDim * 0.25);
        edgeGrad.addColorStop(0, 'rgba(255,255,255,0)');
        edgeGrad.addColorStop(0.5, rgba(hexToRgb(cfg.accentColor), 0.25));
        edgeGrad.addColorStop(1, 'rgba(255,255,255,0)');
        ctx.fillStyle = edgeGrad;
        ctx.fillRect(cornerX - 1.5, anchor.y - minDim * 0.24, 3, minDim * 0.48);
    }

    // LEFT WALL (aligned right against the corner seam)
    ctx.save();
    ctx.translate(cornerX - gutter, anchor.y);
    ctx.transform(leftScaleX, leftSkewY, 0, 1, 0, 0);
    ctx.textAlign = 'right';
    ctx.textBaseline = 'middle';

    const leftLineGap = baseSize * 1.12;
    const leftStartY = -((leftWords.length - 1) * leftLineGap) / 2;

    leftWords.forEach((rawWord, idx) => {
        const threshold = idx / Math.max(1, leftWords.length + rightWords.length) * 0.55;
        const wordT = Math.max(0, Math.min(1, (beatProgress - threshold) / 0.2));
        if (wordT <= 0.01) {
            return;
        }
        const pop = easeOutBack(wordT);
        const isLastLeft = idx === leftWords.length - 1 && leftWords.length >= 2;
        const size = Math.round(baseSize * (isLastLeft ? 1.18 : 0.88));
        const weight = isLastLeft ? weights.hero : weights.support;
        const y = leftStartY + idx * leftLineGap;

        ctx.save();
        ctx.globalAlpha = Math.min(1, wordT * 1.4);
        ctx.translate((1 - pop) * -18, y);
        ctx.scale(0.88 + 0.12 * pop, 0.88 + 0.12 * pop);
        ctx.font = `${weight} ${size}px "Plus Jakarta Sans", sans-serif`;
        ctx.fillStyle = isLastLeft ? cfg.accentColor : cfg.textColor;
        if (cfg.effects.glow && isLastLeft) {
            ctx.shadowColor = rgba(hexToRgb(cfg.accentColor), 0.55);
            ctx.shadowBlur = 18;
        }
        ctx.fillText(rawWord, 0, 0);
        ctx.restore();
    });
    ctx.restore();

    // RIGHT WALL (aligned left against the corner seam)
    ctx.save();
    ctx.translate(cornerX + gutter, anchor.y);
    ctx.transform(rightScaleX, rightSkewY, 0, 1, 0, 0);
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';

    const rightLineGap = baseSize * 1.16;
    const rightStartY = -((rightWords.length - 1) * rightLineGap) / 2;

    rightWords.forEach((rawWord, idx) => {
        const globalIdx = leftWords.length + idx;
        const threshold = (globalIdx / Math.max(1, leftWords.length + rightWords.length)) * 0.55;
        const wordT = Math.max(0, Math.min(1, (beatProgress - threshold) / 0.22));
        if (wordT <= 0.01) {
            return;
        }
        const pop = easeOutBack(wordT);
        const isFirstRight = idx === 0;
        const isPunctOrLast = idx === rightWords.length - 1 && rightWords.length > 1;
        const size = Math.round(baseSize * (isFirstRight ? 1.45 : isPunctOrLast ? 1.25 : 0.96));
        const weight = isFirstRight || isPunctOrLast ? weights.hero : weights.support;
        const y = rightStartY + idx * rightLineGap;

        ctx.save();
        ctx.globalAlpha = Math.min(1, wordT * 1.4);
        ctx.translate((1 - pop) * 20, y);
        ctx.scale(0.85 + 0.15 * pop, 0.85 + 0.15 * pop);
        ctx.font = `${weight} ${size}px "Plus Jakarta Sans", sans-serif`;

        const color = isFirstRight ? cfg.accentColor : isPunctOrLast ? cfg.highlightColor : cfg.textColor;
        ctx.fillStyle = color;
        if (cfg.effects.glow && (isFirstRight || isPunctOrLast)) {
            ctx.shadowColor = rgba(hexToRgb(color), 0.6);
            ctx.shadowBlur = 22;
        }
        ctx.fillText(rawWord, 0, 0);
        ctx.restore();
    });
    ctx.restore();
}

function computeBeatTiming(
    beats: string[][],
    progress: number,
): { beatIdx: number; beatProgress: number } {
    const weights = beats.map((beat) => {
        const joined = beat.join(' ');
        const commas = (joined.match(/[,;:]/g) ?? []).length;
        const ends = (joined.match(/[.!?…]/g) ?? []).length;
        return Math.max(4, joined.length + commas * 6 + ends * 14);
    });
    const total = weights.reduce((a, b) => a + b, 0) || 1;
    const target = Math.max(0, Math.min(1, progress)) * total;

    let acc = 0;
    for (let i = 0; i < beats.length; i++) {
        const nextAcc = acc + weights[i];
        if (target <= nextAcc || i === beats.length - 1) {
            const span = Math.max(1, weights[i]);
            return {
                beatIdx: i,
                beatProgress: Math.max(0, Math.min(1, (target - acc) / span)),
            };
        }
        acc = nextAcc;
    }

    return { beatIdx: 0, beatProgress: 0 };
}

export const drawKineticTypographyScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    const cfg = mergeConfig(plan.kinetic, plan.palette.accent);
    const bgRgb = hexToRgb(cfg.bgColor);
    const accentRgb = hexToRgb(cfg.accentColor);
    const highlightRgb = hexToRgb(cfg.highlightColor);
    const lightBg = isLightRgb(bgRgb);

    const durationSec = Math.max(0.8, scene.duration_ms / 1000);
    const progress = Math.max(0, Math.min(1, t / durationSec));
    const minDim = Math.min(w, h);
    const isPortrait = h > w;

    const words = (scene.narration || scene.title_big || 'SINEMA STUDIO')
        .split(/\s+/)
        .filter(Boolean);

    const seed = seedFromString(scene.id || 's1');
    // First determine preliminary beat index for preset resolution
    const approxBeats = chunkIntoBeats(words, isPortrait ? 4 : 5, isPortrait ? 24 : 30);
    const approxIdx = Math.min(approxBeats.length - 1, Math.floor(progress * approxBeats.length));
    const activePreset: Exclude<KineticLayoutPreset, 'auto'> =
        cfg.preset === 'auto' ? PRESET_CYCLE[(seed + approxIdx) % PRESET_CYCLE.length] : cfg.preset;

    // 3D Corner works great with 4-6 words per stage; other presets look punchy with 2-3 words
    const beats =
        activePreset === 'corner_3d'
            ? chunkIntoBeats(words, isPortrait ? 5 : 6, isPortrait ? 28 : 34)
            : chunkIntoBeats(words, 3, isPortrait ? 18 : 24);

    const timing = computeBeatTiming(beats, progress);
    const rawBeatIdx = timing.beatIdx;
    const beatProgress = timing.beatProgress;

    const currentBeat = beats[rawBeatIdx] ?? ['SINEMA', 'STUDIO'];
    const prevBeat = rawBeatIdx > 0 ? beats[rawBeatIdx - 1] : null;
    const impactIdx = pickImpactWordIndex(currentBeat, beatProgress);
    const weights = resolveWeights(cfg.weightMode);

    // 1. Background Gradient
    const topRgb = shiftRgb(bgRgb, lightBg ? 10 : -8);
    const bottomRgb = shiftRgb(bgRgb, lightBg ? -14 : -18);
    const bgGrad = ctx.createLinearGradient(0, 0, w * 0.35, h);
    bgGrad.addColorStop(0, `rgb(${topRgb.join(',')})`);
    bgGrad.addColorStop(0.5, `rgb(${bgRgb.join(',')})`);
    bgGrad.addColorStop(1, `rgb(${bottomRgb.join(',')})`);
    ctx.fillStyle = bgGrad;
    ctx.fillRect(0, 0, w, h);

    // Volumetric spotlight
    if (cfg.effects.spotlight) {
        const spotX = w * (0.5 + Math.sin(t * 0.85) * 0.14);
        const spotY = h * (0.44 + Math.cos(t * 0.65) * 0.06);
        const spotR = minDim * (0.72 + Math.sin(t * 2.2) * 0.05);
        const warmGlow = ctx.createRadialGradient(spotX, spotY, 0, spotX, spotY, spotR);
        warmGlow.addColorStop(0, rgba(accentRgb, lightBg ? 0.16 : 0.22));
        warmGlow.addColorStop(0.45, rgba(highlightRgb, 0.07));
        warmGlow.addColorStop(1, 'rgba(0,0,0,0)');
        ctx.fillStyle = warmGlow;
        ctx.fillRect(0, 0, w, h);
    }

    // Subtle technical cinema grid
    if (cfg.effects.grid) {
        ctx.save();
        ctx.strokeStyle = lightBg ? 'rgba(15, 23, 42, 0.06)' : 'rgba(255, 255, 255, 0.032)';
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
    }

    // 2. Camera Push-in + Micro-Beat Impulse
    const beatPunch = cfg.effects.shake && beatProgress < 0.16 ? 1 - beatProgress / 0.16 : 0;
    const camScale = 1 + progress * 0.04 + beatPunch * 0.014;
    const shakeX = beatPunch * Math.sin(t * 60) * 2.2;
    const shakeY = beatPunch * Math.cos(t * 53) * 1.8;

    ctx.save();
    ctx.translate(w / 2 + shakeX, h / 2 + shakeY);
    ctx.scale(camScale, camScale);
    ctx.translate(-w / 2, -h / 2);

    // 3. Ghosted Parallax Watermark
    if (cfg.effects.watermark) {
        const heroWatermark = (currentBeat[impactIdx] || scene.title_big || 'SINEMA')
            .toUpperCase()
            .replace(/[^A-Z0-9\s-]/g, '');
        if (heroWatermark) {
            ctx.save();
            const wmSize = Math.round(minDim * (isPortrait ? 0.22 : 0.2));
            ctx.font = `900 ${wmSize}px "Plus Jakarta Sans", sans-serif`;
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.strokeStyle = rgba(accentRgb, lightBg ? 0.12 : 0.075);
            ctx.lineWidth = Math.max(1.5, minDim * 0.003);
            const driftX = (0.5 - progress) * w * 0.18;
            ctx.strokeText(heroWatermark, w / 2 + driftX, h * 0.44);
            ctx.restore();
        }
    }

    // 4. Floating Deterministic Particles
    if (cfg.effects.particles) {
        for (let i = 0; i < 20; i++) {
            const s1 = ((seed + i * 7919) % 1000) / 1000;
            const s2 = ((seed + i * 104729) % 1000) / 1000;
            const speed = 0.06 + s1 * 0.14;
            const px = (((s1 * w + Math.sin(t * (0.6 + s2) + i) * 18) % w) + w) % w;
            const py = ((((s2 - t * speed) % 1) + 1) % 1) * h;
            const radius = 1.2 + s1 * 3.2;
            const alpha = (0.14 + 0.34 * Math.abs(Math.sin(t * 1.8 + i))) * (i % 3 === 0 ? 1 : 0.65);

            ctx.beginPath();
            ctx.arc(px, py, radius, 0, Math.PI * 2);
            ctx.fillStyle =
                i % 4 === 0
                    ? lightBg
                        ? `rgba(15, 23, 42, ${(alpha * 0.6).toFixed(3)})`
                        : `rgba(255, 255, 255, ${alpha.toFixed(3)})`
                    : rgba(accentRgb, alpha);
            ctx.fill();
        }
    }

    // 5. Directional Motion + Preset Composition
    const anchor = resolveAnchor(cfg.position, w, h, isPortrait);
    const motion = computeDirectionalMotion(cfg.enterFrom, cfg.exitTo, rawBeatIdx, seed, beatProgress, minDim);

    ctx.save();
    ctx.globalAlpha = motion.alpha;
    ctx.translate(anchor.x + motion.dx, anchor.y + motion.dy);
    ctx.rotate(motion.rotRad);
    ctx.scale(motion.scale, motion.scale);
    ctx.translate(-anchor.x, -anchor.y);

    if (activePreset === 'corner_3d') {
        drawCorner3DScene(ctx, currentBeat, beatProgress, anchor, cfg, weights, minDim, isPortrait);
    } else {
        const tiltRad = (Math.max(-24, Math.min(24, cfg.tiltDeg)) * Math.PI) / 180;
        const eyebrowText = (prevBeat ? prevBeat.join(' ') : scene.title_small || scene.title_big || '').toUpperCase().trim();
        if (eyebrowText && activePreset !== 'diagonal_slash') {
            ctx.save();
            ctx.globalAlpha *= 0.6;
            ctx.font = `600 ${Math.round(minDim * 0.027 * cfg.fontScale)}px "Plus Jakarta Sans", sans-serif`;
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillStyle = lightBg ? '#475569' : '#94A3B8';
            ctx.fillText(eyebrowText.slice(0, 38), anchor.x, anchor.y - minDim * 0.19);
            ctx.restore();
        }

        const baseFontSize = Math.round(minDim * (isPortrait ? 0.084 : 0.082) * cfg.fontScale);
        const heroFontSize = Math.round(baseFontSize * 1.28);
        const maxBeatWidth = w * 0.84;

        let scaleFit = 1;
        currentBeat.forEach((word, idx) => {
            const isHero = idx === impactIdx;
            const size = isHero ? heroFontSize : baseFontSize;
            ctx.font = `${isHero ? weights.hero : weights.support} ${size}px "Plus Jakarta Sans", sans-serif`;
            const measured = ctx.measureText(word.toUpperCase()).width;
            if (measured > maxBeatWidth) {
                scaleFit = Math.min(scaleFit, maxBeatWidth / measured);
            }
        });

        const lineGap = Math.round(baseFontSize * 1.26 * scaleFit);
        const blockStartY = anchor.y - ((currentBeat.length - 1) * lineGap) / 2;
        const entryEase = easeOutBack(Math.min(1, beatProgress / 0.28));

        if (activePreset === 'diagonal_slash') {
            ctx.save();
            ctx.translate(anchor.x, anchor.y);
            ctx.rotate(-tiltRad * 0.65);
            ctx.translate(-anchor.x, -anchor.y);
        }

        currentBeat.forEach((rawWord, idx) => {
            const word = activePreset === 'editorial_split' ? rawWord : rawWord.toUpperCase();
            const isHero = idx === impactIdx;
            const size = Math.round((isHero ? heroFontSize : baseFontSize) * scaleFit);
            const weight = isHero ? weights.hero : weights.support;
            const wordScale = isHero ? 0.86 + 0.14 * entryEase : 0.94 + 0.06 * entryEase;

            let x = anchor.x;
            let align: CanvasTextAlign = 'center';
            const y = blockStartY + idx * lineGap;

            if (activePreset === 'editorial_split') {
                align = idx % 2 === 0 ? 'left' : 'right';
                const staggerSlide = (1 - entryEase) * (idx % 2 === 0 ? -36 : 36);
                x = anchor.x + (idx % 2 === 0 ? -w * 0.28 : w * 0.28) + staggerSlide;
            } else if (activePreset === 'orbit_stack') {
                const skewOffset = (idx - (currentBeat.length - 1) / 2) * minDim * 0.055;
                x = anchor.x + skewOffset;
            }

            ctx.save();
            ctx.translate(x, y);
            if (activePreset === 'orbit_stack') {
                ctx.transform(1, -tiltRad * 0.35, tiltRad * 0.15, 1, 0, 0);
            }
            ctx.scale(wordScale, wordScale);
            ctx.textAlign = align;
            ctx.textBaseline = 'middle';
            ctx.font = `${weight} ${size}px "Plus Jakarta Sans", sans-serif`;

            const tw = ctx.measureText(word).width;
            const pillOffsetX = align === 'left' ? 0 : align === 'right' ? -tw : -tw / 2;

            if (isHero) {
                const padX = size * 0.25;
                const padY = size * 0.16;
                const revealW = (tw + padX * 2) * easeOutCubic(Math.min(1, beatProgress / 0.3));
                if (cfg.effects.glow) {
                    ctx.fillStyle = rgba(accentRgb, lightBg ? 0.22 : 0.16);
                    ctx.beginPath();
                    ctx.roundRect(
                        pillOffsetX - padX,
                        -size * 0.52 - padY * 0.35,
                        Math.max(8, revealW),
                        size * 1.04 + padY * 0.7,
                        10,
                    );
                    ctx.fill();
                    ctx.shadowColor = rgba(accentRgb, 0.7);
                    ctx.shadowBlur = 24;
                }

                const textGrad = ctx.createLinearGradient(0, -size * 0.5, 0, size * 0.5);
                textGrad.addColorStop(0, cfg.accentColor);
                textGrad.addColorStop(1, cfg.highlightColor);
                ctx.fillStyle = textGrad;
                ctx.fillText(word, 0, 0);

                ctx.shadowBlur = 0;
                const ulW = tw * easeOutCubic(Math.min(1, beatProgress / 0.35));
                ctx.fillStyle = cfg.highlightColor;
                ctx.fillRect(pillOffsetX, size * 0.56, ulW, Math.max(4, Math.round(size * 0.075)));
            } else {
                if (!lightBg) {
                    ctx.shadowColor = 'rgba(0, 0, 0, 0.85)';
                    ctx.shadowBlur = 14;
                }
                ctx.fillStyle = cfg.textColor;
                ctx.fillText(word, 0, 0);
            }
            ctx.restore();
        });

        if (activePreset === 'diagonal_slash') {
            ctx.restore();
        }
    }

    ctx.restore(); // End directional motion
    ctx.restore(); // End camera transform

    // 6. Radial Cinema Vignette
    const vignette = ctx.createRadialGradient(w / 2, h / 2, minDim * 0.32, w / 2, h / 2, Math.max(w, h) * 0.76);
    vignette.addColorStop(0, 'rgba(0, 0, 0, 0)');
    vignette.addColorStop(1, lightBg ? 'rgba(15, 23, 42, 0.26)' : 'rgba(2, 4, 10, 0.7)');
    ctx.fillStyle = vignette;
    ctx.fillRect(0, 0, w, h);

    // 7. Letterbox & HUD Brackets
    if (cfg.effects.letterbox) {
        const barH = Math.round(h * (isPortrait ? 0.042 : 0.07));
        ctx.fillStyle = lightBg ? 'rgba(15, 23, 42, 0.88)' : 'rgba(2, 3, 7, 0.92)';
        ctx.fillRect(0, 0, w, barH);
        ctx.fillRect(0, h - barH, w, barH);

        ctx.fillStyle = rgba(accentRgb, 0.45);
        ctx.fillRect(0, barH - 1, w, 1);
        ctx.fillRect(0, h - barH, w, 1);

        const hudPad = Math.round(w * 0.06);
        const barY = barH + Math.round(minDim * 0.025);
        ctx.fillStyle = lightBg ? 'rgba(15, 23, 42, 0.12)' : 'rgba(255, 255, 255, 0.12)';
        ctx.fillRect(hudPad, barY, w - hudPad * 2, 3);
        ctx.fillStyle = cfg.accentColor;
        ctx.fillRect(hudPad, barY, (w - hudPad * 2) * progress, 3);

        const bracketLen = Math.round(minDim * 0.032);
        const bx1 = hudPad;
        const bx2 = w - hudPad;
        const by1 = barY + Math.round(minDim * 0.024);
        const by2 = h - barH - Math.round(minDim * 0.024);

        ctx.strokeStyle = rgba(accentRgb, 0.5);
        ctx.lineWidth = 2;
        ctx.beginPath();
        ctx.moveTo(bx1, by1 + bracketLen);
        ctx.lineTo(bx1, by1);
        ctx.lineTo(bx1 + bracketLen, by1);
        ctx.moveTo(bx2 - bracketLen, by1);
        ctx.lineTo(bx2, by1);
        ctx.lineTo(bx2, by1 + bracketLen);
        ctx.moveTo(bx1, by2 - bracketLen);
        ctx.lineTo(bx1, by2);
        ctx.lineTo(bx1 + bracketLen, by2);
        ctx.moveTo(bx2 - bracketLen, by2);
        ctx.lineTo(bx2, by2);
        ctx.lineTo(bx2, by2 - bracketLen);
        ctx.stroke();
    }

    if (t > 0.001 && t < 0.14) {
        ctx.fillStyle = `rgba(0, 0, 0, ${((1 - t / 0.14) * 0.45).toFixed(3)})`;
        ctx.fillRect(0, 0, w, h);
    }
};
