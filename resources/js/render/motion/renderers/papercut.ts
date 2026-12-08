import {
    actorUnitSize,
    clamp,
    computeCameraFrame,
    drawEllipsePath,
    drawMotionFaceFeatures,
    drawStoryAtmosphere,
    groundStageY,
    resolveMotionActors,
    resolveSceneObjects,
    resolveStoryPalette,
    type ResolvedActorState,
} from '@/render/motion/renderers/shared';
import { drawSceneObject } from '@/render/motion/renderers/stickman';
import type { MotionDrawFn, MotionPalette, MotionScene } from '@/render/motion/renderers/types';

function drawPaperCutActor(
    ctx: CanvasRenderingContext2D,
    resolved: ResolvedActorState,
    scene: MotionScene,
    qTime: number,
    floorY: number,
    palette: MotionPalette,
    w: number,
    h: number,
): void {
    const { actor, dirSign } = resolved;
    const action = actor.action || 'berdiri';
    const expression = actor.expression || 'datar';
    const isWoman = /wanita|perempuan|ibu|istri|gadis/.test(actor.variant ?? '');
    const isChild = actor.variant?.includes('anak');

    const sceneDurSec = Math.max(2.5, (scene.duration_ms || 5000) / 1000);
    const progress = clamp(qTime / sceneDurSec, 0, 1);

    const unit = actorUnitSize(w, h, actor.scale, Boolean(isChild), 0.172, 0.122);
    let cx = clamp(actor.pos[0] ?? 0.5, 0.2, 0.8) * w;
    if (action === 'berjalan' || action === 'berlari') {
        const span = w * (action === 'berlari' ? 0.34 : 0.22);
        cx = clamp(cx - dirSign * span * 0.45 + dirSign * span * progress, w * 0.2, w * 0.8);
    }

    const cy = groundStageY(actor.pos[1], floorY, h);
    const phase = qTime * (action === 'berlari' ? 10 : 6);
    const bob =
        action === 'berjalan' || action === 'berlari'
            ? Math.abs(Math.sin(phase)) * unit * 0.14
            : Math.sin(qTime * 4) * unit * 0.04;

    // Ground shadow
    ctx.save();
    ctx.fillStyle = 'rgba(15, 23, 42, 0.22)';
    drawEllipsePath(ctx, cx, cy + 3, unit * 0.55, unit * 0.12);
    ctx.fill();
    ctx.restore();

    ctx.save();
    ctx.shadowColor = 'rgba(0,0,0,0.34)';
    ctx.shadowBlur = 10;
    ctx.shadowOffsetX = 4;
    ctx.shadowOffsetY = 6;
    ctx.translate(cx, cy - bob);
    ctx.scale(dirSign, 1);

    const hipY = action === 'duduk' ? -unit * 0.54 : -unit * 0.66;
    const shoulderY = hipY - unit * 0.92;
    const stride =
        action === 'berlari'
            ? Math.sin(phase) * unit * 0.42
            : action === 'berjalan'
              ? Math.sin(phase) * unit * 0.28
              : 0;

    // Paper-cut legs
    ctx.fillStyle = '#334155';
    if (action === 'duduk') {
        ctx.fillRect(0, hipY - unit * 0.08, unit * 0.52, unit * 0.18);
        ctx.fillRect(unit * 0.36, hipY, unit * 0.18, unit * 0.55);
    } else {
        ctx.beginPath();
        ctx.roundRect(-unit * 0.24 - stride * 0.5, hipY, unit * 0.2, -hipY, 6);
        ctx.roundRect(unit * 0.06 + stride * 0.5, hipY, unit * 0.2, -hipY, 6);
        ctx.fill();
    }

    // Cut-out paper torso
    ctx.fillStyle = isWoman ? '#FB7185' : '#F8FAFC';
    ctx.beginPath();
    ctx.roundRect(-unit * 0.42, shoulderY, unit * 0.84, unit * 0.98, 12);
    ctx.fill();

    // Brass brad rivet
    ctx.fillStyle = palette.accent;
    ctx.beginPath();
    ctx.arc(0, (shoulderY + hipY) * 0.5, unit * 0.09, 0, Math.PI * 2);
    ctx.fill();

    // Movable paper arm attached at shoulder rivet
    let armAngle = 0.25;
    if (action === 'melambai') {
        armAngle = -1.9 + Math.sin(qTime * 9) * 0.45;
    } else if (action === 'menunjuk') {
        armAngle = -0.15;
    } else if (action === 'berpikir') {
        armAngle = -1.25;
    } else if (action === 'berjalan' || action === 'berlari') {
        armAngle = 0.3 + Math.sin(phase) * 0.65;
    }
    ctx.save();
    ctx.translate(unit * 0.24, shoulderY + unit * 0.2);
    ctx.rotate(armAngle);
    ctx.fillStyle = '#FDE68A';
    ctx.beginPath();
    ctx.roundRect(-unit * 0.08, -unit * 0.08, unit * 0.68, unit * 0.18, 8);
    ctx.fill();
    ctx.restore();

    // Paper head + hair + expression
    const headR = unit * 0.42;
    const headY = shoulderY - headR - unit * 0.06;
    ctx.save();
    ctx.translate(0, headY);
    ctx.fillStyle = '#FDE68A';
    ctx.beginPath();
    ctx.arc(0, 0, headR, 0, Math.PI * 2);
    ctx.fill();

    ctx.fillStyle = '#1E293B';
    ctx.beginPath();
    ctx.arc(0, -headR * 0.2, headR * 0.98, Math.PI * 0.92, Math.PI * 0.08);
    ctx.fill();
    if (isWoman) {
        ctx.beginPath();
        ctx.arc(-headR * 1.0, headR * 0.1, headR * 0.28, 0, Math.PI * 2);
        ctx.fill();
    }

    drawMotionFaceFeatures(ctx, headR, expression, palette.ink, qTime, unit, headR * 0.08);
    ctx.restore();

    ctx.restore();
}

export const drawPaperCutScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    // Quantize time to 12 fps for authentic stop-motion paper-cut feel
    const qTime = Math.floor(t * 12) / 12;
    const palette = resolveStoryPalette(plan);

    const { camZoom, camPanX, camPanY, transX, sceneIdx } = computeCameraFrame(scene, plan, qTime, w, h, 0.7);
    const isNight = scene.background?.preset === 'langit_malam';
    const floorY = h * 0.77;

    ctx.save();
    ctx.translate(w / 2 + camPanX + transX, h / 2 + camPanY);
    ctx.scale(camZoom, camZoom);
    ctx.translate(-w / 2, -h / 2);

    ctx.fillStyle = isNight ? '#0F172A' : palette.bg;
    ctx.fillRect(0, 0, w, h);

    // Cut-paper sun or moon disk
    ctx.save();
    ctx.shadowColor = 'rgba(15, 23, 42, 0.28)';
    ctx.shadowBlur = 12;
    ctx.fillStyle = isNight ? '#FEF08A' : '#FDE047';
    ctx.beginPath();
    ctx.arc(w * (sceneIdx % 2 === 0 ? 0.78 : 0.24), h * 0.22, Math.min(w, h) * 0.085, 0, Math.PI * 2);
    ctx.fill();
    ctx.restore();

    const drawLayerHill = (color: string, baseY: number, amp: number, phase: number): void => {
        ctx.save();
        ctx.shadowColor = 'rgba(15, 23, 42, 0.28)';
        ctx.shadowBlur = 14;
        ctx.shadowOffsetY = -4;
        ctx.fillStyle = color;
        ctx.beginPath();
        ctx.moveTo(0, h);
        ctx.lineTo(0, baseY);
        ctx.bezierCurveTo(
            w * 0.3,
            baseY - amp,
            w * 0.7,
            baseY + amp,
            w,
            baseY - amp * 0.4 + Math.sin(qTime * 2 + phase) * 5,
        );
        ctx.lineTo(w, h);
        ctx.closePath();
        ctx.fill();
        ctx.restore();
    };

    drawLayerHill(isNight ? '#1E293B' : '#BAE6FD', h * 0.56, h * 0.07, 0);
    drawLayerHill(isNight ? '#334155' : '#7DD3FC', h * 0.67, h * 0.055, 1.5);
    drawLayerHill(palette.accent, floorY, h * 0.035, 3);

    const objects = resolveSceneObjects(scene, sceneIdx, false, true);
    for (const obj of objects) {
        drawSceneObject(ctx, obj, qTime, floorY, palette, false, w, h);
    }

    const actors = resolveMotionActors(scene, plan, sceneIdx);
    for (const resolved of actors) {
        drawPaperCutActor(ctx, resolved, scene, qTime, floorY, palette, w, h);
    }

    ctx.restore();
    drawStoryAtmosphere(ctx, scene.background?.preset ?? 'taman', palette, qTime, w, h, sceneIdx);

    if (scene.title_big) {
        ctx.save();
        ctx.shadowColor = 'rgba(0,0,0,0.28)';
        ctx.shadowBlur = 10;
        ctx.fillStyle = '#FFFFFF';
        ctx.beginPath();
        ctx.roundRect(w * 0.1, h * 0.07, w * 0.8, h * 0.088, 10);
        ctx.fill();
        ctx.fillStyle = palette.ink;
        ctx.font = `800 ${Math.round(Math.min(w, h) * 0.044)}px "Plus Jakarta Sans", sans-serif`;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(scene.title_big.toUpperCase(), w / 2, h * 0.114);
        ctx.restore();
    }
};
