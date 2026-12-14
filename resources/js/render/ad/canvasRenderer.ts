import type { AdBeat, AdMediaCache, AdState } from '@/render/ad/types';

function clamp(v: number, min: number, max: number): number {
    return Math.max(min, Math.min(max, v));
}

function lerp(a: number, b: number, t: number): number {
    return a + (b - a) * t;
}

/**
 * Cubic-bezier(0.16, 1, 0.3, 1) ease-out approximation for silky spec-ad motion.
 */
function easeOutExpo(t: number): number {
    const x = clamp(t, 0, 1);
    return x === 1 ? 1 : 1 - Math.pow(2, -10 * x);
}

function easeOutBack(t: number): number {
    const x = clamp(t, 0, 1);
    const c1 = 1.70158;
    const c3 = c1 + 1;
    return 1 + c3 * Math.pow(x - 1, 3) + c1 * Math.pow(x - 1, 2);
}

function hexToRgb(hex: string): { r: number; g: number; b: number } {
    const clean = hex.replace('#', '');
    if (clean.length !== 6) return { r: 0, g: 170, b: 19 };
    return {
        r: parseInt(clean.slice(0, 2), 16) || 0,
        g: parseInt(clean.slice(2, 4), 16) || 170,
        b: parseInt(clean.slice(4, 6), 16) || 19,
    };
}

function rgba(hex: string, alpha: number): string {
    const { r, g, b } = hexToRgb(hex);
    return `rgba(${r},${g},${b},${clamp(alpha, 0, 1).toFixed(3)})`;
}

function roundedRectPath(ctx: CanvasRenderingContext2D, x: number, y: number, w: number, h: number, r: number): void {
    const rad = Math.min(r, w / 2, h / 2);
    ctx.beginPath();
    ctx.moveTo(x + rad, y);
    ctx.lineTo(x + w - rad, y);
    ctx.quadraticCurveTo(x + w, y, x + w, y + rad);
    ctx.lineTo(x + w, y + h - rad);
    ctx.quadraticCurveTo(x + w, y + h, x + w - rad, y + h);
    ctx.lineTo(x + rad, y + h);
    ctx.quadraticCurveTo(x, y + h, x, y + h - rad);
    ctx.lineTo(x, y + rad);
    ctx.quadraticCurveTo(x, y, x + rad, y);
    ctx.closePath();
}

function wrapTextLines(ctx: CanvasRenderingContext2D, text: string, maxWidth: number): string[] {
    const words = text.trim().split(/\s+/).filter(Boolean);
    if (words.length === 0) return [];
    const lines: string[] = [];
    let current = words[0];
    for (let i = 1; i < words.length; i++) {
        const test = `${current} ${words[i]}`;
        if (ctx.measureText(test).width <= maxWidth) {
            current = test;
        } else {
            lines.push(current);
            current = words[i];
        }
    }
    lines.push(current);
    return lines;
}

function getBeatMediaSource(beat: AdBeat, cache: AdMediaCache): CanvasImageSource | null {
    if (!beat.media_asset_uuid) return null;
    if (beat.media_is_video) {
        const v = cache.videos.get(beat.media_asset_uuid);
        if (v && v.readyState >= 2) return v;
    }
    const img = cache.images.get(beat.media_asset_uuid);
    if (img && img.complete && img.naturalWidth > 0) return img;
    return null;
}

function getSourceDims(src: CanvasImageSource): { w: number; h: number } {
    if (src instanceof HTMLVideoElement) {
        return { w: src.videoWidth || 1280, h: src.videoHeight || 720 };
    }
    if (src instanceof HTMLImageElement) {
        return { w: src.naturalWidth || 1280, h: src.naturalHeight || 720 };
    }
    return { w: 1280, h: 720 };
}

function drawCoverImage(
    ctx: CanvasRenderingContext2D,
    src: CanvasImageSource,
    dx: number,
    dy: number,
    dw: number,
    dh: number,
    zoom = 1,
    focusX = 0.5,
    focusY = 0.5,
): void {
    const { w: sw, h: sh } = getSourceDims(src);
    const scale = Math.max(dw / sw, dh / sh) * zoom;
    const drawW = sw * scale;
    const drawH = sh * scale;
    const px = dx + dw * 0.5 - drawW * focusX;
    const py = dy + dh * 0.5 - drawH * focusY;
    const clampedX = clamp(px, dx + dw - drawW, dx);
    const clampedY = clamp(py, dy + dh - drawH, dy);
    ctx.drawImage(src, clampedX, clampedY, drawW, drawH);
}

function drawStageAtmosphere(
    ctx: CanvasRenderingContext2D,
    t: number,
    w: number,
    h: number,
    state: AdState,
): void {
    // Base stage color
    ctx.fillStyle = state.stage_bg || '#050A06';
    ctx.fillRect(0, 0, w, h);

    // Shifting accent ambient spotlight
    const cx = w * (0.5 + 0.18 * Math.sin(t * 0.45));
    const cy = h * (0.48 + 0.12 * Math.cos(t * 0.35));
    const grad = ctx.createRadialGradient(cx, cy, w * 0.02, cx, cy, Math.max(w, h) * 0.68);
    grad.addColorStop(0, rgba(state.accent_color, 0.22));
    grad.addColorStop(0.45, rgba(state.accent_color, 0.07));
    grad.addColorStop(1, 'rgba(0,0,0,0)');
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, w, h);

    // Subtle floating dust particles (deterministic math, zero allocations)
    for (let i = 0; i < 28; i++) {
        const seedX = ((i * 197 + 53) % 100) / 100;
        const seedY = ((i * 313 + 17) % 100) / 100;
        const px = ((seedX + t * (0.012 + (i % 4) * 0.004)) % 1) * w;
        const py = ((seedY - t * (0.009 + (i % 3) * 0.005) + 10) % 1) * h;
        const r = 1 + (i % 3) * 0.8;
        const a = 0.12 + 0.18 * Math.sin(t * 1.8 + i);
        ctx.fillStyle = i % 3 === 0 ? rgba(state.accent_color, a) : `rgba(255,255,255,${(a * 0.65).toFixed(3)})`;
        ctx.beginPath();
        ctx.arc(px, py, r, 0, Math.PI * 2);
        ctx.fill();
    }

    // Soft outer vignette
    const vig = ctx.createRadialGradient(w / 2, h / 2, Math.min(w, h) * 0.34, w / 2, h / 2, Math.max(w, h) * 0.78);
    vig.addColorStop(0, 'rgba(0,0,0,0)');
    vig.addColorStop(1, 'rgba(0,0,0,0.52)');
    ctx.fillStyle = vig;
    ctx.fillRect(0, 0, w, h);
}

function drawTouchRipple(
    ctx: CanvasRenderingContext2D,
    x: number,
    y: number,
    p: number,
    accent: string,
    unit: number,
): void {
    const rip = clamp((p - 0.25) / 0.55, 0, 1);
    if (rip <= 0) return;

    ctx.save();
    for (let ring = 0; ring < 2; ring++) {
        const rp = clamp(rip - ring * 0.18, 0, 1);
        if (rp <= 0) continue;
        const rad = unit * (0.018 + rp * 0.075);
        ctx.strokeStyle = rgba(accent, (1 - rp) * 0.88);
        ctx.lineWidth = Math.max(2, unit * 0.0045);
        ctx.beginPath();
        ctx.arc(x, y, rad, 0, Math.PI * 2);
        ctx.stroke();
    }
    const dotAlpha = rip < 0.7 ? 0.95 : (1 - rip) * 3;
    ctx.fillStyle = rgba(accent, clamp(dotAlpha, 0, 0.95));
    ctx.beginPath();
    ctx.arc(x, y, unit * 0.014, 0, Math.PI * 2);
    ctx.fill();
    ctx.restore();
}

function drawFallbackProductCard(
    ctx: CanvasRenderingContext2D,
    x: number,
    y: number,
    w: number,
    h: number,
    beat: AdBeat,
    state: AdState,
): void {
    ctx.save();
    roundedRectPath(ctx, x, y, w, h, Math.min(w, h) * 0.06);
    const bg = ctx.createLinearGradient(x, y, x + w, y + h);
    bg.addColorStop(0, 'rgba(18,24,38,0.94)');
    bg.addColorStop(1, rgba(state.accent_color, 0.24));
    ctx.fillStyle = bg;
    ctx.fill();
    ctx.strokeStyle = rgba(state.accent_color, 0.55);
    ctx.lineWidth = 2;
    ctx.stroke();

    // Stylized silhouette icon / product mockup placeholder
    const cx = x + w / 2;
    const cy = y + h * 0.44;
    const rad = Math.min(w, h) * 0.21;
    ctx.fillStyle = rgba(state.accent_color, 0.2);
    ctx.beginPath();
    ctx.arc(cx, cy, rad, 0, Math.PI * 2);
    ctx.fill();

    ctx.fillStyle = state.accent_color;
    ctx.font = `700 ${Math.round(Math.min(w, h) * 0.08)}px Inter, system-ui, sans-serif`;
    ctx.textAlign = 'center';
    ctx.fillText(beat.id || 'PRODUK', cx, cy + rad * 0.22);

    ctx.fillStyle = 'rgba(226,232,240,0.85)';
    ctx.font = `600 ${Math.round(Math.min(w, h) * 0.048)}px Inter, system-ui, sans-serif`;
    ctx.fillText(state.brand_name || 'BRAND', cx, y + h * 0.78);
    ctx.restore();
}

function drawCalloutPanel(
    ctx: CanvasRenderingContext2D,
    x: number,
    y: number,
    maxW: number,
    beat: AdBeat,
    state: AdState,
    enterP: number,
    unit: number,
    centerAlign = false,
): void {
    ctx.save();
    const slideY = (1 - easeOutExpo(enterP)) * unit * 0.04;
    ctx.globalAlpha = clamp(enterP * 1.8, 0, 1);
    ctx.translate(0, slideY);
    ctx.textAlign = centerAlign ? 'center' : 'left';
    const anchorX = centerAlign ? x + maxW / 2 : x;

    let cursorY = y;
    if (beat.action_label) {
        ctx.fillStyle = rgba(state.accent_color, 0.95);
        ctx.font = `700 ${Math.round(unit * 0.022)}px Inter, system-ui, sans-serif`;
        ctx.fillText(beat.action_label.toUpperCase(), anchorX, cursorY);
        cursorY += unit * 0.044;
    }

    if (beat.callout_title) {
        ctx.fillStyle = state.text_color || '#F8FAFC';
        ctx.font = `800 ${Math.round(unit * 0.056)}px Inter, system-ui, sans-serif`;
        const lines = wrapTextLines(ctx, beat.callout_title, maxW);
        lines.forEach((line) => {
            ctx.fillText(line, anchorX, cursorY);
            cursorY += unit * 0.064;
        });
    }

    if (beat.callout_subtitle) {
        cursorY += unit * 0.008;
        ctx.fillStyle = 'rgba(226,232,240,0.82)';
        ctx.font = `500 ${Math.round(unit * 0.027)}px Inter, system-ui, sans-serif`;
        const subLines = wrapTextLines(ctx, beat.callout_subtitle, maxW);
        subLines.forEach((line) => {
            ctx.fillText(line, anchorX, cursorY);
            cursorY += unit * 0.036;
        });
    }

    // Price / Promo Badge
    if (beat.price_badge || beat.old_price) {
        cursorY += unit * 0.024;
        const badgeText = beat.price_badge || '';
        const oldText = beat.old_price || '';
        ctx.font = `800 ${Math.round(unit * 0.031)}px Inter, system-ui, sans-serif`;
        const bw = ctx.measureText(badgeText).width + unit * 0.05;
        const bh = unit * 0.058;
        const bx = centerAlign ? anchorX - bw / 2 : anchorX;

        if (badgeText) {
            roundedRectPath(ctx, bx, cursorY - bh * 0.72, bw, bh, bh * 0.35);
            ctx.fillStyle = state.accent_color;
            ctx.fill();

            ctx.fillStyle = '#050A06';
            ctx.textAlign = 'center';
            ctx.fillText(badgeText, bx + bw / 2, cursorY - bh * 0.14);
        }

        if (oldText) {
            ctx.textAlign = 'left';
            ctx.fillStyle = 'rgba(248,113,113,0.9)';
            ctx.font = `600 ${Math.round(unit * 0.024)}px Inter, system-ui, sans-serif`;
            const ox = badgeText ? bx + bw + unit * 0.024 : anchorX;
            const oy = cursorY - bh * 0.14;
            ctx.fillText(oldText, ox, oy);
            const ow = ctx.measureText(oldText).width;
            ctx.strokeStyle = 'rgba(248,113,113,0.9)';
            ctx.lineWidth = 2;
            ctx.beginPath();
            ctx.moveTo(ox, oy - unit * 0.008);
            ctx.lineTo(ox + ow, oy - unit * 0.008);
            ctx.stroke();
        }
    }

    ctx.restore();
}

export function findBeatAtTime(state: AdState, t: number): { beat: AdBeat; index: number; progress: number } {
    const beats = state.beats || [];
    if (beats.length === 0) {
        return {
            beat: {
                id: 'S1',
                start_sec: 0,
                end_sec: state.duration_sec || 20,
                layout: 'logo_intro',
                callout_title: state.brand_name,
                callout_subtitle: state.tagline,
                price_badge: '',
                old_price: '',
                action_label: '',
                tap_x: 50,
                tap_y: 50,
                zoom_scale: 1,
                sfx: 'none',
                accent_line_mode: 'circle_logo',
                image_prompt: '',
                media_asset_uuid: null,
                media_is_video: false,
                secondary_media_uuids: [],
            },
            index: 0,
            progress: 0.5,
        };
    }

    for (let i = 0; i < beats.length; i++) {
        const b = beats[i];
        if (t >= b.start_sec && t <= b.end_sec) {
            const dur = Math.max(0.2, b.end_sec - b.start_sec);
            return { beat: b, index: i, progress: clamp((t - b.start_sec) / dur, 0, 1) };
        }
    }

    if (t < beats[0].start_sec) return { beat: beats[0], index: 0, progress: 0 };
    const last = beats[beats.length - 1];
    return { beat: last, index: beats.length - 1, progress: 1 };
}

export function renderAdFrame(
    ctx: CanvasRenderingContext2D,
    t: number,
    w: number,
    h: number,
    state: AdState,
    cache: AdMediaCache,
    options: { showGuides?: boolean } = {},
): void {
    const unit = Math.min(w, h);
    const isPortrait = h > w;
    drawStageAtmosphere(ctx, t, w, h, state);

    const { beat, index, progress: p } = findBeatAtTime(state, t);
    const enter = easeOutExpo(clamp(p / 0.35, 0, 1));
    const exit = p > 0.88 ? clamp((1 - p) / 0.12, 0, 1) : 1;
    const accent = state.accent_color || '#00AA13';

    ctx.save();
    ctx.globalAlpha = exit;

    const mediaSrc = getBeatMediaSource(beat, cache);

    if (beat.layout === 'logo_intro') {
        const cx = w / 2;
        const cy = h * 0.45;
        const ringR = unit * 0.14;

        // Animated point -> sweeping luminous circle -> logo reveal
        const sweepP = easeOutExpo(clamp(p / 0.55, 0, 1));
        ctx.save();
        ctx.strokeStyle = accent;
        ctx.shadowColor = accent;
        ctx.shadowBlur = 24;
        ctx.lineWidth = Math.max(4, unit * 0.011 * (0.6 + 0.4 * sweepP));
        ctx.beginPath();
        ctx.arc(cx, cy, ringR, -Math.PI / 2, -Math.PI / 2 + Math.PI * 2 * sweepP);
        ctx.stroke();

        // Glowing leading dot
        const ang = -Math.PI / 2 + Math.PI * 2 * sweepP;
        ctx.fillStyle = '#FFFFFF';
        ctx.beginPath();
        ctx.arc(cx + Math.cos(ang) * ringR, cy + Math.sin(ang) * ringR, unit * 0.012, 0, Math.PI * 2);
        ctx.fill();
        ctx.restore();

        // Logo inside or above ring
        const logoScale = easeOutBack(clamp((p - 0.22) / 0.45, 0, 1));
        if (cache.logo && cache.logo.complete && cache.logo.naturalWidth > 0 && logoScale > 0.01) {
            ctx.save();
            ctx.globalAlpha *= clamp((p - 0.2) * 3, 0, 1);
            const lw = ringR * 1.25 * logoScale;
            const lh = (cache.logo.naturalHeight / cache.logo.naturalWidth) * lw;
            ctx.drawImage(cache.logo, cx - lw / 2, cy - lh / 2, lw, lh);
            ctx.restore();
        }

        // Brand title & underline glow
        const txtP = easeOutExpo(clamp((p - 0.3) / 0.45, 0, 1));
        ctx.save();
        ctx.globalAlpha *= txtP;
        ctx.textAlign = 'center';
        ctx.fillStyle = state.text_color || '#FFFFFF';
        ctx.font = `900 ${Math.round(unit * 0.072)}px Inter, system-ui, sans-serif`;
        ctx.fillText(beat.callout_title || state.brand_name, cx, cy + ringR + unit * 0.11);

        if (beat.callout_subtitle) {
            ctx.fillStyle = 'rgba(226,232,240,0.78)';
            ctx.font = `600 ${Math.round(unit * 0.028)}px Inter, system-ui, sans-serif`;
            ctx.fillText(beat.callout_subtitle, cx, cy + ringR + unit * 0.16);
        }

        const lineW = unit * 0.34 * txtP;
        ctx.strokeStyle = accent;
        ctx.shadowColor = accent;
        ctx.shadowBlur = 16;
        ctx.lineWidth = Math.max(3, unit * 0.006);
        ctx.beginPath();
        ctx.moveTo(cx - lineW / 2, cy + ringR + unit * 0.195);
        ctx.lineTo(cx + lineW / 2, cy + ringR + unit * 0.195);
        ctx.stroke();
        ctx.restore();
    } else if (beat.layout === 'app_phone_mockup') {
        // Sleek 2D phone frame + user screenshot + camera zoom + tap ripple + side callout
        const phoneH = isPortrait ? h * 0.52 : h * 0.78;
        const phoneW = phoneH * 0.48;
        const phoneX = isPortrait ? (w - phoneW) / 2 : w * 0.62 - phoneW / 2;
        const phoneY = (isPortrait ? h * 0.12 : (h - phoneH) / 2) + (1 - enter) * unit * 0.14;

        const zoomP = easeOutExpo(clamp((p - 0.18) / 0.65, 0, 1));
        const curZoom = lerp(1, Math.max(1, beat.zoom_scale || 1.25), zoomP);
        const fx = (beat.tap_x ?? 50) / 100;
        const fy = (beat.tap_y ?? 50) / 100;

        // Ambient ring behind phone
        ctx.save();
        ctx.strokeStyle = rgba(accent, 0.35);
        ctx.lineWidth = 2;
        ctx.beginPath();
        ctx.arc(phoneX + phoneW / 2, phoneY + phoneH / 2, phoneW * 0.72 * enter, 0, Math.PI * 2);
        ctx.stroke();
        ctx.restore();

        // Phone bezel + clipped screen
        ctx.save();
        ctx.shadowColor = 'rgba(0,0,0,0.65)';
        ctx.shadowBlur = 40;
        roundedRectPath(ctx, phoneX - 8, phoneY - 8, phoneW + 16, phoneH + 16, phoneW * 0.14);
        ctx.fillStyle = '#0F172A';
        ctx.fill();
        ctx.strokeStyle = rgba(accent, 0.65);
        ctx.lineWidth = 2.5;
        ctx.stroke();
        ctx.restore();

        ctx.save();
        roundedRectPath(ctx, phoneX, phoneY, phoneW, phoneH, phoneW * 0.11);
        ctx.clip();
        if (mediaSrc) {
            drawCoverImage(ctx, mediaSrc, phoneX, phoneY, phoneW, phoneH, curZoom, fx, fy);
        } else {
            drawFallbackProductCard(ctx, phoneX, phoneY, phoneW, phoneH, beat, state);
        }
        // Subtle notch bar
        roundedRectPath(ctx, phoneX + phoneW * 0.32, phoneY + 8, phoneW * 0.36, 12, 6);
        ctx.fillStyle = '#020617';
        ctx.fill();

        const tapScreenX = phoneX + phoneW * fx;
        const tapScreenY = phoneY + phoneH * fy;
        drawTouchRipple(ctx, tapScreenX, tapScreenY, p, accent, unit);
        ctx.restore();

        // Large callout beside (16:9) or below (9:16) the phone
        if (isPortrait) {
            drawCalloutPanel(ctx, w * 0.1, phoneY + phoneH + h * 0.06, w * 0.8, beat, state, enter, unit, true);
        } else {
            drawCalloutPanel(ctx, w * 0.08, h * 0.34, w * 0.35, beat, state, enter, unit, false);
        }
    } else if (beat.layout === 'unboxing_reveal') {
        const cardW = isPortrait ? w * 0.82 : w * 0.44;
        const cardH = isPortrait ? h * 0.42 : h * 0.64;
        const cardX = isPortrait ? (w - cardW) / 2 : w * 0.50;
        const cardY = isPortrait ? h * 0.14 : (h - cardH) / 2;

        const openP = easeOutBack(clamp(p / 0.55, 0, 1));
        const flashA = clamp(1 - Math.abs(p - 0.35) * 4, 0, 0.7);

        // Glowing burst behind box
        ctx.save();
        const burst = ctx.createRadialGradient(cardX + cardW / 2, cardY + cardH / 2, 10, cardX + cardW / 2, cardY + cardH / 2, cardW * 0.85);
        burst.addColorStop(0, rgba(accent, 0.38 + flashA * 0.4));
        burst.addColorStop(1, 'rgba(0,0,0,0)');
        ctx.fillStyle = burst;
        ctx.fillRect(0, 0, w, h);

        roundedRectPath(ctx, cardX, cardY, cardW, cardH, unit * 0.03);
        ctx.save();
        ctx.clip();
        if (mediaSrc) {
            drawCoverImage(ctx, mediaSrc, cardX, cardY, cardW, cardH, lerp(0.95, 1.12, p), 0.5, 0.5);
        } else {
            drawFallbackProductCard(ctx, cardX, cardY, cardW, cardH, beat, state);
        }

        // Stylized opening box curtains sliding apart cleanly
        const splitOffset = openP * (cardW * 0.52);
        ctx.fillStyle = '#0F172A';
        ctx.fillRect(cardX - splitOffset, cardY, cardW * 0.51, cardH);
        ctx.fillRect(cardX + cardW * 0.49 + splitOffset, cardY, cardW * 0.52, cardH);
        ctx.restore();

        ctx.strokeStyle = rgba(accent, 0.8);
        ctx.lineWidth = 3;
        roundedRectPath(ctx, cardX, cardY, cardW, cardH, unit * 0.03);
        ctx.stroke();
        ctx.restore();

        if (isPortrait) {
            drawCalloutPanel(ctx, w * 0.1, cardY + cardH + h * 0.06, w * 0.8, beat, state, enter, unit, true);
        } else {
            drawCalloutPanel(ctx, w * 0.08, h * 0.32, w * 0.36, beat, state, enter, unit, false);
        }
    } else if (beat.layout === 'multi_product_showcase') {
        // Multi-product grid (supports 1 main + up to 3 secondary product images)
        const uuids = [
            beat.media_asset_uuid,
            ...(beat.secondary_media_uuids || []),
        ].filter((u): u is string => Boolean(u));

        const items = uuids.slice(0, 4);
        const count = Math.max(2, items.length);

        const areaX = isPortrait ? w * 0.08 : w * 0.45;
        const areaY = isPortrait ? h * 0.10 : h * 0.16;
        const areaW = isPortrait ? w * 0.84 : w * 0.48;
        const areaH = isPortrait ? h * 0.46 : h * 0.68;

        const cols = count >= 3 ? 2 : count;
        const rows = Math.ceil(count / cols);
        const gap = unit * 0.025;
        const cellW = (areaW - gap * (cols - 1)) / cols;
        const cellH = (areaH - gap * (rows - 1)) / rows;

        for (let i = 0; i < count; i++) {
            const col = i % cols;
            const row = Math.floor(i / cols);
            const cx = areaX + col * (cellW + gap);
            const cy = areaY + row * (cellH + gap);
            const itemP = easeOutBack(clamp((p - i * 0.12) / 0.35, 0, 1));
            if (itemP <= 0.01) continue;

            ctx.save();
            ctx.translate(cx + cellW / 2, cy + cellH / 2);
            ctx.scale(itemP, itemP);
            ctx.translate(-(cx + cellW / 2), -(cy + cellH / 2));

            roundedRectPath(ctx, cx, cy, cellW, cellH, unit * 0.022);
            ctx.save();
            ctx.clip();
            const uid = items[i];
            const src = uid ? (cache.images.get(uid) || cache.videos.get(uid) || null) : null;
            if (src) {
                drawCoverImage(ctx, src, cx, cy, cellW, cellH, 1.06, 0.5, 0.5);
            } else {
                drawFallbackProductCard(ctx, cx, cy, cellW, cellH, { ...beat, id: `#${i + 1}` }, state);
            }
            ctx.restore();

            ctx.strokeStyle = rgba(accent, 0.72);
            ctx.lineWidth = 2;
            roundedRectPath(ctx, cx, cy, cellW, cellH, unit * 0.022);
            ctx.stroke();
            ctx.restore();
        }

        if (isPortrait) {
            drawCalloutPanel(ctx, w * 0.1, areaY + areaH + h * 0.06, w * 0.8, beat, state, enter, unit, true);
        } else {
            drawCalloutPanel(ctx, w * 0.07, h * 0.30, w * 0.34, beat, state, enter, unit, false);
        }
    } else if (beat.layout === 'testimonial_badge') {
        if (mediaSrc) {
            ctx.save();
            ctx.globalAlpha *= 0.38;
            drawCoverImage(ctx, mediaSrc, 0, 0, w, h, 1.05, 0.5, 0.5);
            ctx.restore();
        }

        const cardW = isPortrait ? w * 0.84 : w * 0.58;
        const cardH = unit * 0.36;
        const cardX = (w - cardW) / 2;
        const cardY = (h - cardH) / 2 + (1 - enter) * unit * 0.08;

        ctx.save();
        ctx.shadowColor = rgba(accent, 0.25);
        ctx.shadowBlur = 35;
        roundedRectPath(ctx, cardX, cardY, cardW, cardH, unit * 0.032);
        ctx.fillStyle = 'rgba(15,23,42,0.92)';
        ctx.fill();
        ctx.strokeStyle = rgba(accent, 0.75);
        ctx.lineWidth = 2.5;
        ctx.stroke();

        // Animated 5 stars
        const starY = cardY + cardH * 0.27;
        for (let s = 0; s < 5; s++) {
            const sp = easeOutBack(clamp((p - 0.12 - s * 0.08) / 0.22, 0, 1));
            const sx = w / 2 + (s - 2) * (unit * 0.062);
            ctx.save();
            ctx.translate(sx, starY);
            ctx.scale(sp, sp);
            ctx.fillStyle = '#FACC15';
            ctx.font = `900 ${Math.round(unit * 0.052)}px Inter, system-ui, sans-serif`;
            ctx.textAlign = 'center';
            ctx.fillText('★', 0, unit * 0.018);
            ctx.restore();
        }

        ctx.textAlign = 'center';
        ctx.fillStyle = state.text_color || '#F8FAFC';
        ctx.font = `800 ${Math.round(unit * 0.044)}px Inter, system-ui, sans-serif`;
        ctx.fillText(beat.callout_title || 'Rating 5.0 ★', w / 2, cardY + cardH * 0.58);

        if (beat.callout_subtitle) {
            ctx.fillStyle = 'rgba(226,232,240,0.85)';
            ctx.font = `500 ${Math.round(unit * 0.026)}px Inter, system-ui, sans-serif`;
            ctx.fillText(beat.callout_subtitle, w / 2, cardY + cardH * 0.78);
        }
        ctx.restore();
    } else if (beat.layout === 'tagline_endcard') {
        const cx = w / 2;
        const cy = h * 0.44;
        const pop = easeOutBack(clamp(p / 0.45, 0, 1));

        if (cache.logo && cache.logo.complete && cache.logo.naturalWidth > 0) {
            ctx.save();
            const lw = unit * 0.18 * pop;
            const lh = (cache.logo.naturalHeight / cache.logo.naturalWidth) * lw;
            ctx.drawImage(cache.logo, cx - lw / 2, cy - lh - unit * 0.06, lw, lh);
            ctx.restore();
        }

        ctx.save();
        ctx.textAlign = 'center';
        ctx.fillStyle = state.text_color || '#FFFFFF';
        ctx.font = `900 ${Math.round(unit * 0.068)}px Inter, system-ui, sans-serif`;
        const lines = wrapTextLines(ctx, beat.callout_title || state.tagline || state.brand_name, w * 0.8);
        let ty = cy + unit * 0.04;
        lines.forEach((l) => {
            ctx.fillText(l, cx, ty);
            ty += unit * 0.078;
        });

        // Continuous luminous accent underline
        const ulW = w * 0.36 * easeOutExpo(clamp((p - 0.15) / 0.5, 0, 1));
        ctx.strokeStyle = accent;
        ctx.shadowColor = accent;
        ctx.shadowBlur = 18;
        ctx.lineWidth = Math.max(4, unit * 0.008);
        ctx.beginPath();
        ctx.moveTo(cx - ulW / 2, ty - unit * 0.03);
        ctx.lineTo(cx + ulW / 2, ty - unit * 0.03);
        ctx.stroke();

        // CTA Pill
        const cta = state.cta_text || beat.callout_subtitle;
        if (cta) {
            ctx.shadowBlur = 0;
            ctx.font = `800 ${Math.round(unit * 0.026)}px Inter, system-ui, sans-serif`;
            const cw = Math.min(w * 0.82, ctx.measureText(cta).width + unit * 0.08);
            const ch = unit * 0.066;
            const btnY = ty + unit * 0.03;
            roundedRectPath(ctx, cx - cw / 2, btnY, cw, ch, ch / 2);
            ctx.fillStyle = accent;
            ctx.fill();

            ctx.fillStyle = '#050A06';
            ctx.fillText(cta, cx, btnY + ch * 0.65);
        }
        ctx.restore();
    } else {
        // product_hero OR detail_callout (works for fashion, food, unboxing hero, etc.)
        const isDetail = beat.layout === 'detail_callout';
        const cardW = isPortrait ? w * 0.84 : w * 0.46;
        const cardH = isPortrait ? h * 0.44 : h * 0.68;
        const cardX = isPortrait ? (w - cardW) / 2 : w * 0.48;
        const cardY = (isPortrait ? h * 0.11 : (h - cardH) / 2) + (1 - enter) * unit * 0.06;

        const fx = (beat.tap_x ?? 50) / 100;
        const fy = (beat.tap_y ?? 50) / 100;
        const targetZoom = isDetail ? Math.max(1.45, beat.zoom_scale || 1.65) : Math.max(1.06, beat.zoom_scale || 1.12);
        const curZoom = lerp(1.0, targetZoom, easeOutExpo(clamp(p / 0.72, 0, 1)));

        // Continuous spotlight ring or route line around card
        ctx.save();
        ctx.strokeStyle = rgba(accent, 0.55);
        ctx.shadowColor = accent;
        ctx.shadowBlur = 20;
        ctx.lineWidth = 2.5;
        roundedRectPath(ctx, cardX - 6, cardY - 6, cardW + 12, cardH + 12, unit * 0.036);
        ctx.stroke();
        ctx.restore();

        ctx.save();
        roundedRectPath(ctx, cardX, cardY, cardW, cardH, unit * 0.03);
        ctx.clip();
        if (mediaSrc) {
            drawCoverImage(ctx, mediaSrc, cardX, cardY, cardW, cardH, curZoom, fx, fy);
        } else {
            drawFallbackProductCard(ctx, cardX, cardY, cardW, cardH, beat, state);
        }

        // Animated detail pointer target / spotlight dot
        if (isDetail || beat.accent_line_mode === 'pointer') {
            const tx = cardX + cardW * fx;
            const ty = cardY + cardH * fy;
            drawTouchRipple(ctx, tx, ty, p, accent, unit);

            const lineP = easeOutExpo(clamp((p - 0.15) / 0.45, 0, 1));
            ctx.strokeStyle = accent;
            ctx.lineWidth = 2.5;
            ctx.beginPath();
            ctx.moveTo(cardX, ty);
            ctx.lineTo(lerp(cardX, tx, lineP), ty);
            ctx.stroke();
        }
        ctx.restore();

        if (isPortrait) {
            drawCalloutPanel(ctx, w * 0.1, cardY + cardH + h * 0.055, w * 0.8, beat, state, enter, unit, true);
        } else {
            drawCalloutPanel(ctx, w * 0.07, h * 0.30, w * 0.36, beat, state, enter, unit, false);
        }
    }

    // Subtle top-right watermark/brand badge on middle beats
    if (beat.layout !== 'logo_intro' && beat.layout !== 'tagline_endcard') {
        ctx.save();
        ctx.globalAlpha = 0.78;
        ctx.textAlign = 'right';
        ctx.fillStyle = state.text_color || '#F8FAFC';
        ctx.font = `700 ${Math.round(unit * 0.022)}px Inter, system-ui, sans-serif`;
        ctx.fillText(state.brand_name || '', w - unit * 0.04, unit * 0.055);
        ctx.restore();
    }

    // Optional interactive focus crosshair guide during editor preview
    if (options.showGuides && ['app_phone_mockup', 'detail_callout', 'product_hero'].includes(beat.layout)) {
        const areaW = beat.layout === 'app_phone_mockup'
            ? (isPortrait ? h * 0.52 * 0.48 : h * 0.78 * 0.48)
            : (isPortrait ? w * 0.84 : w * 0.46);
        const areaH = beat.layout === 'app_phone_mockup'
            ? (isPortrait ? h * 0.52 : h * 0.78)
            : (isPortrait ? h * 0.44 : h * 0.68);
        const areaX = beat.layout === 'app_phone_mockup'
            ? (isPortrait ? (w - areaW) / 2 : w * 0.62 - areaW / 2)
            : (isPortrait ? (w - areaW) / 2 : w * 0.48);
        const areaY = beat.layout === 'app_phone_mockup'
            ? (isPortrait ? h * 0.12 : (h - areaH) / 2)
            : (isPortrait ? h * 0.11 : (h - areaH) / 2);
        const gx = areaX + areaW * ((beat.tap_x ?? 50) / 100);
        const gy = areaY + areaH * ((beat.tap_y ?? 50) / 100);
        ctx.save();
        ctx.strokeStyle = 'rgba(255,255,255,0.45)';
        ctx.setLineDash([4, 4]);
        ctx.beginPath();
        ctx.arc(gx, gy, unit * 0.025, 0, Math.PI * 2);
        ctx.stroke();
        ctx.restore();
    }

    // Subtle scene progress strip at very bottom
    ctx.save();
    ctx.fillStyle = 'rgba(255,255,255,0.08)';
    ctx.fillRect(0, h - 4, w, 4);
    ctx.fillStyle = accent;
    ctx.fillRect(0, h - 4, w * clamp(t / Math.max(1, state.duration_sec || 20), 0, 1), 4);
    ctx.restore();

    ctx.restore();
    void index;
}

/**
 * Render a 3x3 Contact Sheet PNG summarizing the midpoint frame of every beat (S1..S9)
 * so the user can inspect every frame before uploading/publishing.
 */
export function generateContactSheetDataUrl(state: AdState, cache: AdMediaCache, aspectRatio: string): string {
    const beats = (state.beats || []).slice(0, 9);
    const cols = 3;
    const rows = Math.max(1, Math.ceil(beats.length / cols));
    const cellW = aspectRatio === '9:16' ? 270 : 480;
    const cellH = aspectRatio === '9:16' ? 480 : 270;
    const pad = 14;

    const sheet = document.createElement('canvas');
    sheet.width = cols * cellW + (cols + 1) * pad;
    sheet.height = rows * cellH + (rows + 1) * pad + 36;
    const sCtx = sheet.getContext('2d')!;
    sCtx.fillStyle = '#020617';
    sCtx.fillRect(0, 0, sheet.width, sheet.height);

    sCtx.fillStyle = '#F8FAFC';
    sCtx.font = '700 18px Inter, system-ui, sans-serif';
    sCtx.fillText(`Contact Sheet — ${state.brand_name} (${beats.length} Adegan · ${state.duration_sec} dtk)`, pad, 26);

    const tmp = document.createElement('canvas');
    tmp.width = aspectRatio === '9:16' ? 720 : 1280;
    tmp.height = aspectRatio === '9:16' ? 1280 : 720;
    const tCtx = tmp.getContext('2d')!;

    beats.forEach((b, i) => {
        const col = i % cols;
        const row = Math.floor(i / cols);
        const x = pad + col * (cellW + pad);
        const y = 38 + pad + row * (cellH + pad);
        const mid = (b.start_sec + b.end_sec) / 2;

        renderAdFrame(tCtx, mid, tmp.width, tmp.height, state, cache, { showGuides: false });
        sCtx.drawImage(tmp, x, y, cellW, cellH);

        sCtx.fillStyle = 'rgba(2,6,23,0.78)';
        sCtx.fillRect(x + 8, y + 8, 130, 24);
        sCtx.fillStyle = '#FACC15';
        sCtx.font = '700 12px Inter, system-ui, sans-serif';
        sCtx.fillText(`${b.id} (${b.start_sec}s–${b.end_sec}s)`, x + 14, y + 24);
    });

    return sheet.toDataURL('image/png');
}
