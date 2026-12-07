import type { MotionDrawFn } from '@/render/motion/renderers/types';

export const drawPaperCutScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    // Quantize time to 12 fps for authentic stop-motion paper-cut feel
    const qTime = Math.floor(t * 12) / 12;

    ctx.fillStyle = plan.palette.bg || '#E0F2FE';
    ctx.fillRect(0, 0, w, h);

    const drawLayerHill = (color: string, baseY: number, amp: number, phase: number): void => {
        ctx.save();
        ctx.shadowColor = 'rgba(15, 23, 42, 0.28)';
        ctx.shadowBlur = 14;
        ctx.shadowOffsetY = -4;
        ctx.fillStyle = color;
        ctx.beginPath();
        ctx.moveTo(0, h);
        ctx.lineTo(0, baseY);
        ctx.bezierCurveTo(w * 0.3, baseY - amp, w * 0.7, baseY + amp, w, baseY - amp * 0.4 + Math.sin(qTime * 2 + phase) * 6);
        ctx.lineTo(w, h);
        ctx.closePath();
        ctx.fill();
        ctx.restore();
    };

    drawLayerHill('#BAE6FD', h * 0.56, h * 0.08, 0);
    drawLayerHill('#7DD3FC', h * 0.68, h * 0.06, 1.5);
    drawLayerHill(plan.palette.accent || '#F59E0B', h * 0.8, h * 0.04, 3);

    // Paper actors with drop shadows
    for (const actor of scene.actors ?? []) {
        const cx = actor.pos[0] * w;
        const cy = actor.pos[1] * h;
        const u = Math.min(w, h) * 0.09 * actor.scale;
        const bob = Math.sin(qTime * 4) * u * 0.06;

        ctx.save();
        ctx.shadowColor = 'rgba(0,0,0,0.32)';
        ctx.shadowBlur = 10;
        ctx.shadowOffsetX = 4;
        ctx.shadowOffsetY = 6;
        ctx.translate(cx, cy - bob);

        ctx.fillStyle = '#F8FAFC';
        ctx.beginPath();
        ctx.roundRect(-u * 0.4, -u * 1.5, u * 0.8, u * 1.1, 10);
        ctx.fill();

        ctx.fillStyle = '#FDE68A';
        ctx.beginPath();
        ctx.arc(0, -u * 1.95, u * 0.38, 0, Math.PI * 2);
        ctx.fill();

        // Paper rivet dot
        ctx.fillStyle = plan.palette.ink || '#1E293B';
        ctx.beginPath();
        ctx.arc(0, -u * 1.1, u * 0.08, 0, Math.PI * 2);
        ctx.fill();
        ctx.restore();
    }

    if (scene.title_big) {
        ctx.save();
        ctx.shadowColor = 'rgba(0,0,0,0.25)';
        ctx.shadowBlur = 8;
        ctx.fillStyle = '#FFFFFF';
        ctx.fillRect(w * 0.1, h * 0.07, w * 0.8, h * 0.09);
        ctx.fillStyle = plan.palette.ink || '#0F172A';
        ctx.font = `800 ${Math.round(Math.min(w, h) * 0.045)}px "Plus Jakarta Sans", sans-serif`;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(scene.title_big.toUpperCase(), w / 2, h * 0.115);
        ctx.restore();
    }
};
