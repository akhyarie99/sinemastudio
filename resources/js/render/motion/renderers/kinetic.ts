import type { MotionDrawFn } from '@/render/motion/renderers/types';

export const drawKineticTypographyScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    ctx.fillStyle = '#09090B';
    ctx.fillRect(0, 0, w, h);

    const accent = plan.palette.accent || '#F59E0B';
    const progress = Math.min(1, t / Math.max(0.8, scene.duration_ms / 1000));
    const words = (scene.narration || scene.title_big || 'SINEMA STUDIO').split(/\s+/).filter(Boolean);
    const visibleCount = Math.max(1, Math.ceil(words.length * progress));
    const activeWords = words.slice(Math.max(0, visibleCount - 6), visibleCount);

    ctx.save();
    const fontSize = Math.round(Math.min(w, h) * 0.075);
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';

    const centerY = h * 0.48;
    const lh = fontSize * 1.3;
    const startY = centerY - ((activeWords.length - 1) * lh) / 2;

    activeWords.forEach((word, idx) => {
        const isCurrent = idx === activeWords.length - 1;
        ctx.font = `${isCurrent ? 900 : 700} ${isCurrent ? Math.round(fontSize * 1.15) : fontSize}px "Plus Jakarta Sans", sans-serif`;
        ctx.fillStyle = isCurrent ? accent : '#F8FAFC';
        const y = startY + idx * lh;
        ctx.fillText(word.toUpperCase(), w / 2, y);

        if (isCurrent) {
            const tw = ctx.measureText(word.toUpperCase()).width;
            ctx.fillRect(w / 2 - tw / 2, y + fontSize * 0.6, tw, 4);
        }
    });
    ctx.restore();
};
