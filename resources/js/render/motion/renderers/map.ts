import type { MotionDrawFn } from '@/render/motion/renderers/types';

export const drawHistoryMapScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    const progress = Math.min(1, t / Math.max(1, scene.duration_ms / 1000));

    // Parchment background
    ctx.fillStyle = '#F5E6C8';
    ctx.fillRect(0, 0, w, h);

    // Latitude / longitude compass lines
    ctx.save();
    ctx.strokeStyle = 'rgba(120, 53, 15, 0.2)';
    ctx.lineWidth = 1;
    for (let i = 1; i < 6; i++) {
        ctx.beginPath();
        ctx.moveTo((w / 6) * i, 0);
        ctx.lineTo((w / 6) * i, h);
        ctx.stroke();

        ctx.beginPath();
        ctx.moveTo(0, (h / 6) * i);
        ctx.lineTo(w, (h / 6) * i);
        ctx.stroke();
    }
    ctx.restore();

    // Glowing territory region polygons
    ctx.save();
    ctx.fillStyle = 'rgba(217, 119, 6, 0.35)';
    ctx.strokeStyle = '#92400E';
    ctx.lineWidth = 2.5;
    ctx.beginPath();
    ctx.moveTo(w * 0.15, h * 0.45);
    ctx.lineTo(w * 0.42, h * 0.32);
    ctx.lineTo(w * 0.68, h * 0.48);
    ctx.lineTo(w * 0.52, h * 0.68);
    ctx.lineTo(w * 0.2, h * 0.62);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();

    // Animated maritime / army route
    ctx.strokeStyle = '#DC2626';
    ctx.lineWidth = 4;
    ctx.setLineDash([12, 8]);
    ctx.lineDashOffset = -t * 45;
    ctx.beginPath();
    ctx.moveTo(w * 0.22, h * 0.55);
    ctx.quadraticCurveTo(w * 0.48, h * 0.36, w * (0.22 + 0.56 * progress), h * 0.54);
    ctx.stroke();
    ctx.restore();

    // Location pin at route head
    const pinX = w * (0.22 + 0.56 * progress);
    const pinY = h * 0.54;
    ctx.save();
    ctx.fillStyle = '#DC2626';
    ctx.beginPath();
    ctx.arc(pinX, pinY, 10, 0, Math.PI * 2);
    ctx.fill();
    ctx.restore();

    // Year ribbon banner
    if (scene.title_big) {
        ctx.save();
        ctx.fillStyle = '#78350F';
        ctx.fillRect(w * 0.08, h * 0.08, w * 0.84, h * 0.085);
        ctx.fillStyle = '#FEF3C7';
        ctx.font = `700 ${Math.round(Math.min(w, h) * 0.044)}px Georgia, serif`;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(scene.title_big.toUpperCase(), w / 2, h * 0.122);
        ctx.restore();
    }
};
