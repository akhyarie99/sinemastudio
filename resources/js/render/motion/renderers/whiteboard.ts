import {
    actorUnitSize,
    clamp,
    computeCameraFrame,
    drawMotionFaceFeatures,
    groundStageY,
    resolveMotionActors,
    resolveSceneObjects,
    resolveStoryPalette,
    type ResolvedActorState,
} from '@/render/motion/renderers/shared';
import { drawSceneObject } from '@/render/motion/renderers/stickman';
import type { MotionDrawFn, MotionPalette, MotionScene } from '@/render/motion/renderers/types';

function drawWhiteboardCharacter(
    ctx: CanvasRenderingContext2D,
    resolved: ResolvedActorState,
    scene: MotionScene,
    t: number,
    floorY: number,
    ink: string,
    accent: string,
    drawProgress: number,
    w: number,
    h: number,
): void {
    const { actor, dirSign } = resolved;
    const action = actor.action || 'berdiri';
    const expression = actor.expression || 'serius';
    const isWoman = /wanita|perempuan|ibu|istri|gadis/.test(actor.variant ?? '');
    const isChild = actor.variant?.includes('anak');

    const sceneDurSec = Math.max(2.5, (scene.duration_ms || 5000) / 1000);
    const sceneProgress = clamp(t / sceneDurSec, 0, 1);

    const unit = actorUnitSize(w, h, actor.scale, Boolean(isChild), 0.168, 0.12);
    let cx = clamp(actor.pos[0] ?? 0.45, 0.2, 0.8) * w;
    if (action === 'berjalan' || action === 'berlari') {
        const span = w * 0.24;
        cx = clamp(cx - dirSign * span * 0.4 + dirSign * span * sceneProgress, w * 0.2, w * 0.8);
    }

    const baseY = groundStageY(actor.pos[1], floorY, h);
    const walkPhase = t * (action === 'berlari' ? 11 : 6.5);
    const bounce =
        action === 'berjalan' || action === 'berlari'
            ? Math.abs(Math.sin(walkPhase)) * unit * 0.12
            : Math.sin(t * 2.5) * unit * 0.02;

    ctx.save();
    ctx.translate(cx, baseY - bounce);
    ctx.scale(dirSign, 1);
    ctx.strokeStyle = ink;
    ctx.lineWidth = Math.max(3, unit * 0.085);
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';

    if (drawProgress < 1) {
        const total = unit * 16;
        ctx.setLineDash?.([total]);
        ctx.lineDashOffset = total * (1 - drawProgress);
    }

    const hipY = action === 'duduk' ? -unit * 0.58 : -unit * 0.78;
    const shoulderY = hipY - unit * 0.9;
    const stride =
        action === 'berlari'
            ? Math.sin(walkPhase) * unit * 0.5
            : action === 'berjalan'
              ? Math.sin(walkPhase) * unit * 0.34
              : unit * 0.26;

    // Legs
    ctx.beginPath();
    if (action === 'duduk') {
        ctx.moveTo(0, hipY);
        ctx.lineTo(unit * 0.48, hipY + unit * 0.06);
        ctx.lineTo(unit * 0.52, 0);
    } else {
        ctx.moveTo(0, hipY);
        ctx.lineTo(-stride, 0);
        ctx.moveTo(0, hipY);
        ctx.lineTo(stride, 0);
    }
    // Torso
    ctx.moveTo(0, hipY);
    ctx.lineTo(0, shoulderY);

    // Expressive marker-drawn arms
    let rHandX = unit * 0.48;
    let rHandY = shoulderY + unit * 0.5;
    if (action === 'menunjuk') {
        rHandX = unit * 0.95 + Math.sin(t * 7) * unit * 0.06;
        rHandY = shoulderY - unit * 0.1;
    } else if (action === 'melambai') {
        rHandX = unit * 0.58 + Math.sin(t * 8.5) * unit * 0.18;
        rHandY = shoulderY - unit * 0.56;
    } else if (action === 'berpikir') {
        rHandX = unit * 0.2;
        rHandY = shoulderY - unit * 0.16;
    }

    ctx.moveTo(0, shoulderY + unit * 0.1);
    ctx.lineTo(-unit * 0.42, shoulderY + unit * 0.52);
    ctx.moveTo(0, shoulderY + unit * 0.1);
    ctx.lineTo(rHandX, rHandY);
    ctx.stroke();

    // Colored marker highlight shirt / vest
    ctx.setLineDash?.([]);
    ctx.fillStyle = accent;
    ctx.globalAlpha = 0.24 * drawProgress;
    ctx.beginPath();
    ctx.roundRect(-unit * 0.24, shoulderY + unit * 0.08, unit * 0.48, (hipY - shoulderY) * 0.88, 6);
    ctx.fill();
    ctx.globalAlpha = 1;

    // Sketch head + face
    const headR = unit * 0.42;
    const headY = shoulderY - headR - unit * 0.06;
    ctx.save();
    ctx.translate(0, headY);
    ctx.fillStyle = '#FFFFFF';
    ctx.beginPath();
    ctx.arc(0, 0, headR, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();

    if (isWoman) {
        ctx.beginPath();
        ctx.arc(-headR * 0.95, headR * 0.1, headR * 0.25, 0, Math.PI * 2);
        ctx.stroke();
    }

    if (drawProgress > 0.65) {
        drawMotionFaceFeatures(ctx, headR, expression, ink, t, unit, headR * 0.08);
    }
    ctx.restore();
    ctx.restore();

    // Marker pen indicator while drawing in
    if (drawProgress < 0.98) {
        const penX = cx + Math.cos(t * 14) * unit * 0.45;
        const penY = baseY - unit * (1.2 + Math.sin(t * 11) * 0.7);
        ctx.save();
        ctx.translate(penX, penY);
        ctx.rotate(-0.6);
        ctx.fillStyle = '#0F172A';
        ctx.fillRect(-4, -36, 10, 30);
        ctx.fillStyle = accent;
        ctx.beginPath();
        ctx.moveTo(-4, -6);
        ctx.lineTo(6, -6);
        ctx.lineTo(1, 4);
        ctx.fill();
        ctx.restore();
    }
}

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

    const drawProgress = clamp(t / 0.75, 0, 1);
    const storyPal = resolveStoryPalette(plan);
    const palette: MotionPalette = {
        bg: '#F8FAFC',
        ink: storyPal.ink || '#0F172A',
        accent: storyPal.accent || '#DC2626',
    };
    const floorY = h * 0.77;
    const { camZoom, camPanX, camPanY, transX, sceneIdx } = computeCameraFrame(scene, plan, t, w, h, 0.7);

    ctx.save();
    ctx.translate(w / 2 + camPanX + transX, h / 2 + camPanY);
    ctx.scale(camZoom, camZoom);
    ctx.translate(-w / 2, -h / 2);

    // Hand-drawn concept frame + marker underline & arrow doodles
    ctx.save();
    ctx.strokeStyle = palette.ink;
    ctx.lineWidth = 3.5;
    ctx.lineCap = 'round';
    ctx.beginPath();
    ctx.moveTo(w * 0.08, floorY);
    ctx.lineTo(w * (0.08 + 0.84 * drawProgress), floorY);
    ctx.stroke();

    // Accent diagram box on upper-right or corner
    if (drawProgress > 0.3) {
        ctx.strokeStyle = palette.accent;
        ctx.lineWidth = 3;
        ctx.beginPath();
        ctx.roundRect(w * 0.62, h * 0.22, w * 0.28, h * 0.16, 10);
        ctx.stroke();
        // Sketch bullet lines inside box
        ctx.strokeStyle = '#3B82F6';
        ctx.beginPath();
        ctx.moveTo(w * 0.66, h * 0.27);
        ctx.lineTo(w * 0.86, h * 0.27);
        ctx.moveTo(w * 0.66, h * 0.32);
        ctx.lineTo(w * 0.81, h * 0.32);
        ctx.stroke();
    }
    ctx.restore();

    const objects = resolveSceneObjects(scene, sceneIdx, false, true);
    for (const obj of objects) {
        drawSceneObject(ctx, obj, t, floorY, palette, false, w, h);
    }

    const actors = resolveMotionActors(scene, plan, sceneIdx);
    for (const resolved of actors) {
        drawWhiteboardCharacter(ctx, resolved, scene, t, floorY, palette.ink, palette.accent, drawProgress, w, h);
    }

    ctx.restore();

    if (scene.title_big) {
        ctx.save();
        const fontSize = Math.round(Math.min(w, h) * 0.048);
        ctx.font = `800 ${fontSize}px "Comic Sans MS", "Plus Jakarta Sans", cursive, sans-serif`;
        ctx.textAlign = 'center';
        ctx.fillStyle = palette.accent;
        ctx.fillText(scene.title_big.toUpperCase(), w / 2, h * 0.11);
        // Marker underline
        ctx.strokeStyle = '#F59E0B';
        ctx.lineWidth = 4;
        ctx.beginPath();
        ctx.moveTo(w * 0.22, h * 0.128);
        ctx.lineTo(w * (0.22 + 0.56 * drawProgress), h * 0.128);
        ctx.stroke();
        ctx.restore();
    }
};
