import type { MotionDrawFn } from '@/render/motion/renderers/types';

export const drawWhiteboardScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    ctx.fillStyle = '#F8FAFC';
    ctx.fillRect(0, 0, w, h);

    // Subtle whiteboard grid
    ctx.save();
    ctx.strokeStyle = 'rgba(148,163,184,0.18)';
    ctx.lineWidth = 1;
    const step = Math.round(Math.min(w, h) * 0.06);
    for (let x = 0; x < w; x += step) {
        ctx.beginPath();
        ctx.moveTo(x, 0);
        ctx.lineTo(x, h);
        ctx.stroke();
    }
    for (let y = 0; y < h; y += step) {
        ctx.beginPath();
        ctx.moveTo(0, y);
        ctx.lineTo(w, y);
        ctx.stroke();
    }
    ctx.restore();

    const progress = Math.min(1, t / Math.max(0.8, (scene.duration_ms / 1000) * 0.65));
    const ink = plan.palette.ink || '#0F172A';
    const accent = plan.palette.accent || '#DC2626';

    // Hand-drawn animated stroke box & sketch icon
    ctx.save();
    ctx.strokeStyle = ink;
    ctx.lineWidth = 4;
    ctx.lineCap = 'round';
    const perimeter = (w * 0.72 + h * 0.35) * 2;
    ctx.setLineDash([perimeter]);
    ctx.lineDashOffset = perimeter * (1 - progress);
    ctx.strokeRect(w * 0.14, h * 0.25, w * 0.72, h * 0.35);
    ctx.restore();

    // Animated actors as sketch figures
    for (const actor of scene.actors ?? []) {
        const cx = actor.pos[0] * w;
        const cy = actor.pos[1] * h;
        const u = Math.min(w, h) * 0.085 * actor.scale;

        ctx.save();
        ctx.strokeStyle = ink;
        ctx.lineWidth = 3.5;
        ctx.setLineDash([u * 16]);
        ctx.lineDashOffset = u * 16 * (1 - progress);

        ctx.beginPath();
        ctx.arc(cx, cy - u * 2.1, u * 0.4, 0, Math.PI * 2);
        ctx.moveTo(cx, cy - u * 1.7);
        ctx.lineTo(cx, cy - u * 0.7);
        ctx.moveTo(cx - u * 0.45, cy - u * 1.3);
        ctx.lineTo(cx + u * 0.45, cy - u * 1.3);
        ctx.moveTo(cx, cy - u * 0.7);
        ctx.lineTo(cx - u * 0.35, cy);
        ctx.moveTo(cx, cy - u * 0.7);
        ctx.lineTo(cx + u * 0.35, cy);
        ctx.stroke();
        ctx.restore();
    }

    if (scene.title_big) {
        ctx.save();
        const fontSize = Math.round(Math.min(w, h) * 0.05);
        ctx.font = `700 ${fontSize}px "Comic Sans MS", "Plus Jakarta Sans", cursive, sans-serif`;
        ctx.textAlign = 'center';
        ctx.fillStyle = accent;
        ctx.fillText(scene.title_big, w / 2, h * 0.12);
        ctx.restore();
    }
};
