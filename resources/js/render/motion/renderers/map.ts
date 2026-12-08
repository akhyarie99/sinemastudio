import { clamp, computeCameraFrame, drawQuad, resolveStoryPalette } from '@/render/motion/renderers/shared';
import type { MotionDrawFn } from '@/render/motion/renderers/types';

export const drawHistoryMapScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    const progress = clamp(t / Math.max(1, (scene.duration_ms || 5000) / 1000), 0, 1);
    const { camZoom, camPanX, camPanY, transX, sceneIdx } = computeCameraFrame(scene, plan, t, w, h, 0.85);
    const storyPal = resolveStoryPalette(plan);
    const routeColor = storyPal.accent || '#DC2626';

    // Aged parchment base with subtle radial burn vignette
    ctx.fillStyle = '#F5E6C8';
    ctx.fillRect(0, 0, w, h);
    const vignette = ctx.createRadialGradient(w * 0.5, h * 0.5, Math.min(w, h) * 0.2, w * 0.5, h * 0.5, Math.max(w, h) * 0.72);
    vignette.addColorStop(0, 'rgba(245, 230, 200, 0)');
    vignette.addColorStop(1, 'rgba(120, 53, 15, 0.26)');
    ctx.fillStyle = vignette;
    ctx.fillRect(0, 0, w, h);

    ctx.save();
    ctx.translate(w / 2 + camPanX + transX, h / 2 + camPanY);
    ctx.scale(camZoom, camZoom);
    ctx.translate(-w / 2, -h / 2);

    // Latitude / longitude compass grid
    ctx.save();
    ctx.strokeStyle = 'rgba(120, 53, 15, 0.18)';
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

    // Vary territory shape & route per scene so consecutive scenes feel like map flyovers
    const shapes: Array<Array<[number, number]>> = [
        [
            [0.14, 0.44],
            [0.42, 0.3],
            [0.7, 0.44],
            [0.54, 0.67],
            [0.2, 0.62],
        ],
        [
            [0.24, 0.34],
            [0.78, 0.28],
            [0.86, 0.54],
            [0.58, 0.68],
            [0.22, 0.56],
        ],
        [
            [0.12, 0.36],
            [0.52, 0.26],
            [0.82, 0.42],
            [0.74, 0.66],
            [0.32, 0.68],
        ],
    ];
    const poly = shapes[sceneIdx % shapes.length];
    const pulse = 0.26 + 0.14 * Math.sin(t * 4);

    // Glowing territory region
    ctx.save();
    ctx.fillStyle = `rgba(217, 119, 6, ${pulse.toFixed(2)})`;
    ctx.strokeStyle = '#92400E';
    ctx.lineWidth = 2.5;
    ctx.beginPath();
    poly.forEach(([px, py], i) => {
        if (i === 0) {
            ctx.moveTo(w * px, h * py);
        } else {
            ctx.lineTo(w * px, h * py);
        }
    });
    ctx.closePath();
    ctx.fill();
    ctx.stroke();

    // Mountain / fortress doodles inside territory
    ctx.strokeStyle = 'rgba(120, 53, 15, 0.45)';
    ctx.lineWidth = 2;
    for (let m = 0; m < 3; m++) {
        const mx = w * (0.34 + m * 0.11);
        const my = h * (0.42 + (m % 2) * 0.08);
        ctx.beginPath();
        ctx.moveTo(mx - 14, my);
        ctx.lineTo(mx, my - 18);
        ctx.lineTo(mx + 14, my);
        ctx.stroke();
    }

    // Compass rose in bottom-left
    const rx = w * 0.16;
    const ry = h * 0.72;
    const rr = Math.min(w, h) * 0.048;
    ctx.save();
    ctx.translate(rx, ry);
    ctx.rotate(t * 0.15);
    ctx.strokeStyle = 'rgba(120, 53, 15, 0.55)';
    ctx.beginPath();
    ctx.arc(0, 0, rr, 0, Math.PI * 2);
    ctx.moveTo(0, -rr * 1.25);
    ctx.lineTo(0, rr * 1.25);
    ctx.moveTo(-rr * 1.25, 0);
    ctx.lineTo(rr * 1.25, 0);
    ctx.stroke();
    ctx.restore();

    // Animated expedition route per scene
    const startPt: [number, number] = sceneIdx % 2 === 0 ? [w * 0.2, h * 0.56] : [w * 0.78, h * 0.36];
    const endPt: [number, number] = sceneIdx % 2 === 0 ? [w * 0.78, h * 0.52] : [w * 0.22, h * 0.6];
    const headX = startPt[0] + (endPt[0] - startPt[0]) * progress;
    const headY = startPt[1] + (endPt[1] - startPt[1]) * progress;

    ctx.strokeStyle = routeColor;
    ctx.lineWidth = 4;
    ctx.setLineDash?.([12, 8]);
    ctx.lineDashOffset = -t * 45;
    ctx.beginPath();
    ctx.moveTo(startPt[0], startPt[1]);
    drawQuad(ctx, w * 0.48, h * 0.34, headX, headY);
    ctx.stroke();
    ctx.setLineDash?.([]);

    // Moving pulsing route marker
    ctx.fillStyle = routeColor;
    ctx.beginPath();
    ctx.arc(headX, headY, 9 + Math.sin(t * 6) * 2, 0, Math.PI * 2);
    ctx.fill();
    ctx.strokeStyle = '#FEF3C7';
    ctx.lineWidth = 2.5;
    ctx.stroke();
    ctx.restore();

    ctx.restore();

    // Historical chapter / year ribbon banner
    if (scene.title_big) {
        ctx.save();
        ctx.fillStyle = '#78350F';
        ctx.fillRect(w * 0.08, h * 0.075, w * 0.84, h * 0.082);
        ctx.strokeStyle = '#FEF3C7';
        ctx.lineWidth = 2;
        ctx.strokeRect(w * 0.09, h * 0.08, w * 0.82, h * 0.072);
        ctx.fillStyle = '#FEF3C7';
        ctx.font = `700 ${Math.round(Math.min(w, h) * 0.042)}px Georgia, serif`;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(scene.title_big.toUpperCase(), w / 2, h * 0.116);
        ctx.restore();
    }
};
