import { renderStickmanFrame } from '@/render/motion/renderers/stickman';
import type { MotionDrawFn } from '@/render/motion/renderers/types';

export const drawPrehistoricStickmanScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    const caveDefaultPalette = {
        bg: '#E7D3B0',
        accent: '#C2410C',
        ink: '#291D12',
    };

    renderStickmanFrame(ctx, t, scene, plan, w, h, {
        isPrehistoric: true,
        defaultPalette: caveDefaultPalette,
    });

    // Subtle animated cave arch silhouette + drifting warm embers foreground overlay
    const sceneList = plan.scenes ?? [];
    const foundIdx = sceneList.findIndex((s) => s.id === scene.id);
    const sceneIdx = foundIdx >= 0 ? foundIdx : 0;

    ctx.save();
    ctx.fillStyle = 'rgba(69, 26, 3, 0.72)';
    if (sceneIdx % 2 === 0) {
        // Upper-left cave rim
        ctx.beginPath();
        ctx.moveTo(0, 0);
        ctx.lineTo(w * 0.24, 0);
        if (typeof ctx.quadraticCurveTo === 'function') {
            ctx.quadraticCurveTo(w * 0.06, h * 0.24, 0, h * 0.42);
        } else {
            ctx.lineTo(0, h * 0.42);
        }
        ctx.closePath?.();
        ctx.fill();
    } else {
        // Upper-right cave rim for alternating camera angles
        ctx.beginPath();
        ctx.moveTo(w, 0);
        ctx.lineTo(w * 0.76, 0);
        if (typeof ctx.quadraticCurveTo === 'function') {
            ctx.quadraticCurveTo(w * 0.94, h * 0.24, w, h * 0.42);
        } else {
            ctx.lineTo(w, h * 0.42);
        }
        ctx.closePath?.();
        ctx.fill();
    }

    // Floating warm campfire embers
    const particlesEnabled = plan.stickman?.effects?.particles !== false;
    if (particlesEnabled) {
        for (let i = 0; i < 6; i++) {
            const prog = (t * 0.45 + i * 0.17) % 1;
            const ex = w * (0.14 + i * 0.14) + Math.sin(t * 2.5 + i * 2) * w * 0.025;
            const ey = h * (0.76 - prog * 0.45);
            ctx.fillStyle = i % 2 === 0 ? '#FB923C' : '#FACC15';
            ctx.globalAlpha = (1 - prog) * 0.75;
            ctx.beginPath();
            ctx.arc(ex, ey, Math.max(1.5, Math.min(w, h) * 0.0045), 0, Math.PI * 2);
            ctx.fill();
        }
    }
    ctx.restore();
};
