import { drawStickmanScene } from '@/render/motion/renderers/stickman';
import type { MotionDrawFn } from '@/render/motion/renderers/types';

export const drawPrehistoricStickmanScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    // Warm cave sandstone palette override
    const cavePlan = {
        ...plan,
        palette: {
            bg: '#E7D3B0',
            accent: '#B45309',
            ink: '#291D12',
        },
    };

    drawStickmanScene(ctx, t, scene, cavePlan, w, h);

    // Cave arch vignette & flickering campfire
    ctx.save();
    ctx.fillStyle = '#451A03';
    ctx.beginPath();
    ctx.moveTo(0, 0);
    ctx.lineTo(w * 0.22, 0);
    ctx.quadraticCurveTo(w * 0.06, h * 0.28, 0, h * 0.45);
    ctx.closePath();
    ctx.fill();

    // Campfire glow at bottom left
    const fx = w * 0.16;
    const fy = h * 0.81;
    const flicker = 1 + Math.sin(t * 14) * 0.12;
    ctx.fillStyle = '#EA580C';
    ctx.beginPath();
    ctx.moveTo(fx - 16, fy);
    ctx.quadraticCurveTo(fx, fy - 42 * flicker, fx + 16, fy);
    ctx.fill();

    ctx.fillStyle = '#FACC15';
    ctx.beginPath();
    ctx.moveTo(fx - 9, fy);
    ctx.quadraticCurveTo(fx, fy - 24 * flicker, fx + 9, fy);
    ctx.fill();
    ctx.restore();
};
