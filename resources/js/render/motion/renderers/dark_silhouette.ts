import {
    actorUnitSize,
    clamp,
    computeCameraFrame,
    drawComicTitleBanner,
    drawEllipsePath,
    drawStoryAtmosphere,
    groundStageY,
    resolveMotionActors,
    resolveSceneObjects,
    type ResolvedActorState,
} from '@/render/motion/renderers/shared';
import { drawSceneObject } from '@/render/motion/renderers/stickman';
import type { MotionDrawFn, MotionPalette, MotionScene } from '@/render/motion/renderers/types';

function drawSilhouetteActor(
    ctx: CanvasRenderingContext2D,
    resolved: ResolvedActorState,
    scene: MotionScene,
    t: number,
    floorY: number,
    rimColor: string,
    followCam: boolean,
    w: number,
    h: number,
): void {
    const { actor, dirSign } = resolved;
    const action = actor.action || 'berdiri';
    const expression = actor.expression || 'serius';
    const sceneDurSec = Math.max(2.5, (scene.duration_ms || 5000) / 1000);
    const progress = clamp(t / sceneDurSec, 0, 1);

    const unit = actorUnitSize(w, h, actor.scale, false, 0.175, 0.124);
    let cx = clamp(actor.pos[0] ?? 0.5, 0.2, 0.8) * w;
    if (!followCam && (action === 'berjalan' || action === 'berlari')) {
        const span = w * (action === 'berlari' ? 0.36 : 0.24);
        cx = clamp(cx - dirSign * span * 0.45 + dirSign * span * progress, w * 0.2, w * 0.8);
    }

    const baseY = groundStageY(actor.pos[1], floorY, h);
    const speed = action === 'berlari' ? 11 : action === 'berjalan' ? 6 : 2.2;
    const phase = t * speed;
    const bounce =
        action === 'berjalan' || action === 'berlari' ? Math.abs(Math.sin(phase)) * unit * 0.1 : Math.sin(t * 2) * unit * 0.02;

    // Dramatic shadow pool
    ctx.save();
    ctx.fillStyle = 'rgba(0, 0, 0, 0.55)';
    drawEllipsePath(ctx, cx, baseY + 3, unit * 0.75, unit * 0.16);
    ctx.fill();
    ctx.restore();

    ctx.save();
    ctx.translate(cx, baseY - bounce);
    ctx.scale(dirSign, 1);

    const hipY = action === 'duduk' ? -unit * 0.52 : -unit * 0.78;
    const shoulderY = hipY - unit * 0.94;
    const stride = action === 'berlari' ? Math.sin(phase) * unit * 0.48 : action === 'berjalan' ? Math.sin(phase) * unit * 0.32 : 0;

    ctx.fillStyle = '#020617';
    ctx.strokeStyle = rimColor;
    ctx.lineWidth = 2.5;
    ctx.lineJoin = 'round';
    ctx.lineCap = 'round';

    // Silhouette Legs
    ctx.beginPath();
    if (action === 'duduk') {
        ctx.roundRect(-unit * 0.16, hipY, unit * 0.6, unit * 0.22, 6);
    } else {
        ctx.roundRect(-unit * 0.22 - stride * 0.5, hipY, unit * 0.18, -hipY, 5);
        ctx.roundRect(unit * 0.06 + stride * 0.5, hipY, unit * 0.18, -hipY, 5);
    }
    ctx.fill();
    ctx.stroke();

    // Mysterious trenchcoat / broad collar silhouette
    ctx.beginPath();
    ctx.moveTo(-unit * 0.36, shoulderY);
    ctx.lineTo(unit * 0.36, shoulderY);
    ctx.lineTo(unit * 0.44, hipY + unit * 0.18);
    ctx.lineTo(-unit * 0.44, hipY + unit * 0.18);
    ctx.closePath();
    ctx.fill();
    ctx.stroke();

    // Silhouette arm pose
    let handX = unit * 0.48;
    let handY = shoulderY + unit * 0.62;
    if (action === 'menunjuk') {
        handX = unit * 0.95;
        handY = shoulderY + unit * 0.05;
    } else if (action === 'berpikir') {
        handX = unit * 0.2;
        handY = shoulderY - unit * 0.12;
    } else if (action === 'melambai') {
        handX = unit * 0.58;
        handY = shoulderY - unit * 0.42 + Math.sin(t * 6) * unit * 0.12;
    }

    ctx.strokeStyle = '#020617';
    ctx.lineWidth = Math.max(5, unit * 0.16);
    ctx.beginPath();
    ctx.moveTo(unit * 0.24, shoulderY + unit * 0.14);
    ctx.lineTo(handX, handY);
    ctx.stroke();

    // Rim-lit silhouette head
    const headR = unit * 0.4;
    const headY = shoulderY - headR - unit * 0.06;
    ctx.fillStyle = '#020617';
    ctx.strokeStyle = rimColor;
    ctx.lineWidth = 2.5;
    ctx.beginPath();
    ctx.arc(0, headY, headR, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();

    // Dramatic glowing eye slits ONLY on intense expressions
    if (expression === 'serius' || expression === 'marah' || expression === 'kaget') {
        ctx.fillStyle = rimColor;
        ctx.beginPath();
        ctx.ellipse?.(headR * 0.08, headY - headR * 0.05, headR * 0.14, headR * 0.06, -0.15, 0, Math.PI * 2);
        if (!ctx.ellipse) {
            ctx.arc(headR * 0.08, headY - headR * 0.05, headR * 0.09, 0, Math.PI * 2);
        }
        ctx.fill();
        ctx.beginPath();
        ctx.arc(headR * 0.42, headY - headR * 0.05, headR * 0.09, 0, Math.PI * 2);
        ctx.fill();
    }

    ctx.restore();
}

export const drawDarkSilhouetteScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    const firstNarration = (plan.scenes?.[0]?.narration || scene.narration || '').toLowerCase();
    const rimPool = ['#F59E0B', '#EF4444', '#8B5CF6', '#06B6D4', '#EC4899'];
    const rimColor =
        plan.palette?.accent && plan.palette.accent !== '#F59E0B'
            ? plan.palette.accent
            : /hantu|misteri|seram|gelap|hilang/.test(firstNarration)
              ? '#EF4444'
              : rimPool[firstNarration.length % rimPool.length];
    const palette: MotionPalette = {
        bg: '#09090F',
        ink: '#E2E8F0',
        accent: rimColor,
    };

    const { camZoom, camPanX, camPanY, followCam, sceneIdx } = computeCameraFrame(scene, plan, t, w, h, 0.9);
    const floorY = h * 0.77;

    // Deep atmospheric dark gradient
    const sky = ctx.createLinearGradient(0, 0, 0, h);
    sky.addColorStop(0, '#05050A');
    sky.addColorStop(0.65, '#131122');
    sky.addColorStop(1, '#020617');
    ctx.fillStyle = sky;
    ctx.fillRect(0, 0, w, h);

    ctx.save();
    ctx.translate(w / 2 + camPanX, h / 2 + camPanY);
    ctx.scale(camZoom, camZoom);
    ctx.translate(-w / 2, -h / 2);

    // Dramatic radial spotlight behind character silhouette
    const spot = ctx.createRadialGradient(w * 0.5, floorY * 0.62, 12, w * 0.5, floorY * 0.62, Math.max(w, h) * 0.48);
    spot.addColorStop(0, 'rgba(245, 158, 11, 0.25)');
    spot.addColorStop(0.6, 'rgba(139, 92, 246, 0.1)');
    spot.addColorStop(1, 'rgba(2, 6, 23, 0)');
    ctx.fillStyle = spot;
    ctx.fillRect(0, 0, w, floorY);

    // Horizon line
    ctx.strokeStyle = 'rgba(245, 158, 11, 0.4)';
    ctx.lineWidth = 2;
    ctx.beginPath();
    ctx.moveTo(0, floorY);
    ctx.lineTo(w, floorY);
    ctx.stroke();

    // Floating moody dust motes
    ctx.fillStyle = 'rgba(251, 191, 36, 0.45)';
    for (let i = 0; i < 12; i++) {
        const mx = w * (((i * 23) % 100) * 0.01) + Math.sin(t * 0.8 + i) * 14;
        const my = h * (((i * 37 + Math.round(t * 14)) % 75) * 0.01);
        ctx.beginPath();
        ctx.arc(mx, my, (i % 3) + 1.2, 0, Math.PI * 2);
        ctx.fill();
    }

    const objects = resolveSceneObjects(scene, sceneIdx, false, true);
    for (const obj of objects) {
        drawSceneObject(ctx, obj, t, floorY, palette, false, w, h);
    }

    const actors = resolveMotionActors(scene, plan, sceneIdx);
    for (const resolved of actors) {
        drawSilhouetteActor(ctx, resolved, scene, t, floorY, rimColor, followCam, w, h);
    }

    ctx.restore();
    drawStoryAtmosphere(ctx, 'langit_malam', palette, t, w, h, sceneIdx);
    drawComicTitleBanner(ctx, scene, { bg: '#05050A', ink: '#020617', accent: rimColor }, t, w, h);
};
