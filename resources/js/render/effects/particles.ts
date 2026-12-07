export function getCanvasFilterCss(filterSlug: string): string {
    switch (filterSlug) {
        case 'cinematic_contrast':
            return 'contrast(1.14) saturate(1.08) brightness(0.98)';
        case 'warm_gold':
            return 'sepia(0.18) saturate(1.15) brightness(1.03)';
        case 'cool_teal':
            return 'hue-rotate(-8deg) saturate(0.92) contrast(1.08)';
        case 'vintage_sepia':
            return 'sepia(0.55) contrast(1.05) brightness(0.95)';
        case 'mono_noir':
            return 'grayscale(1) contrast(1.25)';
        case 'natural':
        default:
            return 'none';
    }
}

export function drawOverlayParticles(
    ctx: CanvasRenderingContext2D,
    overlaySlug: string,
    timeSec: number,
    width: number,
    height: number,
): void {
    if (!overlaySlug || overlaySlug === 'none') {
        return;
    }

    ctx.save();
    if (overlaySlug === 'light_flare') {
        const cx = width * (0.3 + 0.4 * ((Math.sin(timeSec * 0.6) + 1) / 2));
        const cy = height * 0.22;
        const grad = ctx.createRadialGradient(cx, cy, 4, cx, cy, width * 0.35);
        grad.addColorStop(0, 'rgba(253, 224, 71, 0.35)');
        grad.addColorStop(1, 'rgba(253, 224, 71, 0)');
        ctx.fillStyle = grad;
        ctx.fillRect(0, 0, width, height);
        ctx.restore();
        return;
    }

    const count = overlaySlug === 'snow' ? 45 : overlaySlug === 'rain_embers' ? 40 : 24;
    for (let i = 0; i < count; i++) {
        const seed1 = ((i * 73 + 19) % 100) / 100;
        const seed2 = ((i * 41 + 7) % 100) / 100;

        if (overlaySlug === 'snow') {
            const x = ((seed1 + Math.sin(timeSec + i) * 0.03) * width + width) % width;
            const y = ((seed2 + timeSec * 0.14) % 1) * height;
            ctx.fillStyle = 'rgba(255,255,255,0.75)';
            ctx.beginPath();
            ctx.arc(x, y, 2.5 + (i % 3), 0, Math.PI * 2);
            ctx.fill();
        } else if (overlaySlug === 'rain_embers') {
            const x = ((seed1 + timeSec * 0.05) % 1) * width;
            const y = ((seed2 + timeSec * 0.65) % 1) * height;
            ctx.strokeStyle = i % 5 === 0 ? 'rgba(251,146,60,0.7)' : 'rgba(148,163,184,0.45)';
            ctx.lineWidth = i % 5 === 0 ? 2 : 1.2;
            ctx.beginPath();
            ctx.moveTo(x, y);
            ctx.lineTo(x - 3, y + 14);
            ctx.stroke();
        } else if (overlaySlug === 'fireflies') {
            const x = ((seed1 + Math.sin(timeSec * 0.9 + i) * 0.06) * width + width) % width;
            const y = ((seed2 + Math.cos(timeSec * 0.7 + i) * 0.06) * height + height) % height;
            const alpha = 0.35 + 0.55 * ((Math.sin(timeSec * 3 + i) + 1) / 2);
            ctx.fillStyle = `rgba(190, 242, 100, ${alpha})`;
            ctx.beginPath();
            ctx.arc(x, y, 3.2, 0, Math.PI * 2);
            ctx.fill();
        } else {
            // dust_bokeh
            const x = ((seed1 + timeSec * 0.02) % 1) * width;
            const y = ((seed2 - timeSec * 0.03 + 10) % 1) * height;
            ctx.fillStyle = 'rgba(253, 230, 138, 0.22)';
            ctx.beginPath();
            ctx.arc(x, y, 4 + (i % 6) * 2, 0, Math.PI * 2);
            ctx.fill();
        }
    }

    ctx.restore();
}

export function drawVignette(ctx: CanvasRenderingContext2D, width: number, height: number): void {
    ctx.save();
    const cx = width / 2;
    const cy = height / 2;
    const outerR = Math.hypot(cx, cy);
    const grad = ctx.createRadialGradient(cx, cy, outerR * 0.45, cx, cy, outerR);
    grad.addColorStop(0, 'rgba(0,0,0,0)');
    grad.addColorStop(1, 'rgba(0,0,0,0.58)');
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, width, height);
    ctx.restore();
}

export function drawWatermark(
    ctx: CanvasRenderingContext2D,
    width: number,
    height: number,
    type: 'none' | 'text' | 'logo',
    text: string,
    logoBitmap: CanvasImageSource | null,
    position: 'top_right' | 'top_left' | 'bottom_right' | 'bottom_left',
    opacity: number,
): void {
    if (type === 'none') {
        return;
    }

    ctx.save();
    ctx.globalAlpha = Math.max(0.1, Math.min(1, opacity));
    const pad = Math.round(Math.min(width, height) * 0.04);

    if (type === 'logo' && logoBitmap) {
        const size = Math.round(Math.min(width, height) * 0.11);
        const x = position.endsWith('right') ? width - size - pad : pad;
        const y = position.startsWith('bottom') ? height - size - pad : pad;
        ctx.drawImage(logoBitmap, x, y, size, size);
        ctx.restore();
        return;
    }

    if (type === 'text' && text.trim()) {
        const fontSize = Math.round(Math.min(width, height) * 0.032);
        ctx.font = `700 ${fontSize}px "Plus Jakarta Sans", system-ui, sans-serif`;
        ctx.fillStyle = '#FFFFFF';
        ctx.shadowColor = 'rgba(0,0,0,0.8)';
        ctx.shadowBlur = 6;
        ctx.textAlign = position.endsWith('right') ? 'right' : 'left';
        ctx.textBaseline = position.startsWith('bottom') ? 'bottom' : 'top';
        const x = position.endsWith('right') ? width - pad : pad;
        const y = position.startsWith('bottom') ? height - pad : pad;
        ctx.fillText(text, x, y);
    }

    ctx.restore();
}
