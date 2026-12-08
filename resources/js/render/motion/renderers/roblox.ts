import {
    actorUnitSize,
    clamp,
    computeCameraFrame,
    drawComicTitleBanner,
    drawEllipsePath,
    drawMotionFaceFeatures,
    drawStoryAtmosphere,
    groundStageY,
    resolveMotionActors,
    resolveSceneObjects,
    resolveStoryPalette,
    type ResolvedActorState,
} from '@/render/motion/renderers/shared';
import { renderRoblox3dToCanvas } from '@/render/motion/renderers/roblox3d';
import { drawBackdrop, drawSceneObject } from '@/render/motion/renderers/stickman';
import type { MotionDrawFn, MotionPalette, MotionScene } from '@/render/motion/renderers/types';

function drawBlockLimb(
    ctx: CanvasRenderingContext2D,
    x: number,
    y: number,
    w: number,
    h: number,
    fill: string,
    ink: string,
    radius = 4,
): void {
    ctx.fillStyle = fill;
    ctx.strokeStyle = ink;
    ctx.lineWidth = Math.max(2, w * 0.1);
    ctx.beginPath();
    ctx.roundRect(x, y, w, h, radius);
    ctx.fill();
    ctx.stroke();

    // Subtle 3D bevel highlight on top/left edge
    ctx.fillStyle = 'rgba(255,255,255,0.22)';
    ctx.fillRect(x + 2, y + 2, Math.max(2, w - 4), Math.max(2, h * 0.18));
}

function drawRobloxBlockyActor(
    ctx: CanvasRenderingContext2D,
    resolved: ResolvedActorState,
    scene: MotionScene,
    t: number,
    floorY: number,
    palette: MotionPalette,
    followCam: boolean,
    w: number,
    h: number,
): void {
    const { actor, dirSign } = resolved;
    const action = actor.action || 'berdiri';
    const expression = actor.expression || 'senang';
    const variant = actor.variant || 'dewasa';
    const isWoman = /wanita|perempuan|ibu|istri|gadis/.test(variant);
    const isChild = variant.includes('anak');

    const sceneDurSec = Math.max(2.5, (scene.duration_ms || 5000) / 1000);
    const progress = clamp(t / sceneDurSec, 0, 1);

    const unit = actorUnitSize(w, h, actor.scale, isChild, 0.172, 0.122);
    let cx = clamp(actor.pos[0] ?? 0.5, 0.2, 0.8) * w;
    if (!followCam && (action === 'berjalan' || action === 'berlari')) {
        const span = w * (action === 'berlari' ? 0.36 : 0.24);
        cx = clamp(cx - dirSign * span * 0.45 + dirSign * span * progress, w * 0.2, w * 0.8);
    }

    const baseY = groundStageY(actor.pos[1], floorY, h);
    const speed = action === 'berlari' ? 12 : action === 'berjalan' ? 7 : 3;
    const phase = t * speed;
    const bounce =
        action === 'berlari'
            ? Math.abs(Math.sin(phase)) * unit * 0.18
            : action === 'berjalan'
              ? Math.abs(Math.sin(phase)) * unit * 0.1
              : action === 'melambai'
                ? Math.abs(Math.sin(t * 5)) * unit * 0.08
                : Math.sin(t * 2.4) * unit * 0.025;

    const ink = palette.ink || '#0F172A';

    // Shadow
    ctx.save();
    ctx.fillStyle = 'rgba(15, 23, 42, 0.2)';
    drawEllipsePath(ctx, cx, baseY + 2, unit * 0.62, unit * 0.14);
    ctx.fill();
    ctx.restore();

    ctx.save();
    ctx.translate(cx, baseY - bounce);

    if (action === 'duduk') {
        drawBlockLimb(ctx, -unit * 0.48, -unit * 0.52, unit * 0.96, unit * 0.52, '#64748B', ink, 5);
    }

    ctx.scale(dirSign, 1);

    const hipY = action === 'duduk' ? -unit * 0.55 : -unit * 0.84;
    const torsoH = unit * 0.88;
    const torsoW = unit * 0.88;
    const shoulderY = hipY - torsoH;
    const legH = -hipY;
    const legW = unit * 0.38;

    // Blocky R6 Legs
    const legRot = action === 'berlari' ? Math.sin(phase) * 0.65 : action === 'berjalan' ? Math.sin(phase) * 0.42 : 0;
    if (action === 'duduk') {
        drawBlockLimb(ctx, -unit * 0.2, hipY - legW * 0.45, legH * 0.85, legW * 0.85, '#1D4ED8', ink, 4);
    } else {
        ctx.save();
        ctx.translate(-unit * 0.22, hipY);
        ctx.rotate(-legRot);
        drawBlockLimb(ctx, -legW * 0.5, 0, legW, legH, '#1E40AF', ink, 4);
        ctx.restore();

        ctx.save();
        ctx.translate(unit * 0.22, hipY);
        ctx.rotate(legRot);
        drawBlockLimb(ctx, -legW * 0.5, 0, legW, legH, '#2563EB', ink, 4);
        ctx.restore();
    }

    // Back Blocky Arm
    const armW = unit * 0.34;
    const armH = unit * 0.82;
    ctx.save();
    ctx.translate(-torsoW * 0.5 - armW * 0.45, shoulderY + unit * 0.06);
    ctx.rotate(legRot * 0.85);
    drawBlockLimb(ctx, -armW * 0.5, 0, armW, armH, '#FACC15', ink, 4);
    ctx.restore();

    // Backpack prop
    if (actor.props.includes('tas')) {
        drawBlockLimb(ctx, -torsoW * 0.5 - unit * 0.22, shoulderY + unit * 0.1, unit * 0.26, unit * 0.58, '#DC2626', ink, 4);
    }

    // Blocky Torso (R6 classic brick shirt)
    const shirtColor = isWoman ? '#EC4899' : isChild ? '#22C55E' : '#EF4444';
    drawBlockLimb(ctx, -torsoW * 0.5, shoulderY, torsoW, torsoH, shirtColor, ink, 6);

    // Classic blocky emblem on chest
    ctx.fillStyle = '#FFFFFF';
    ctx.beginPath();
    ctx.roundRect(-unit * 0.16, shoulderY + torsoH * 0.3, unit * 0.32, unit * 0.28, 4);
    ctx.fill();

    // Front Blocky Arm (animated by action!)
    let frontArmAngle = -legRot * 0.85;
    if (action === 'melambai') {
        frontArmAngle = -2.35 + Math.sin(t * 9) * 0.45;
    } else if (action === 'menunjuk') {
        frontArmAngle = -1.45 + Math.sin(t * 7) * 0.08;
    } else if (action === 'berpikir') {
        frontArmAngle = -2.0;
    }
    ctx.save();
    ctx.translate(torsoW * 0.5 + armW * 0.45, shoulderY + unit * 0.08);
    ctx.rotate(frontArmAngle);
    drawBlockLimb(ctx, -armW * 0.5, 0, armW, armH, '#FACC15', ink, 4);
    ctx.restore();

    // Classic Blocky/Cylindrical Yellow Head
    const headW = unit * 0.86;
    const headH = unit * 0.78;
    const headY = shoulderY - headH - unit * 0.06;
    drawBlockLimb(ctx, -headW * 0.5, headY, headW, headH, '#FDE047', ink, unit * 0.18);

    // Head accessory / blocky hair
    if (actor.props.includes('topi_biru')) {
        drawBlockLimb(ctx, -headW * 0.54, headY - headH * 0.22, headW * 1.08, headH * 0.32, '#2563EB', ink, 4);
        drawBlockLimb(ctx, -headW * 0.2, headY - headH * 0.06, headW * 0.92, headH * 0.14, '#1D4ED8', ink, 3);
    } else if (isWoman) {
        drawBlockLimb(ctx, -headW * 0.55, headY - headH * 0.16, headW * 1.1, headH * 0.34, '#7C2D12', ink, 6);
        drawBlockLimb(ctx, -headW * 0.65, headY + headH * 0.08, unit * 0.24, unit * 0.46, '#7C2D12', ink, 5);
    } else {
        drawBlockLimb(ctx, -headW * 0.52, headY - headH * 0.16, headW * 1.04, headH * 0.28, '#451A03', ink, 5);
    }

    // Face features
    ctx.save();
    ctx.translate(0, headY + headH * 0.52);
    drawMotionFaceFeatures(ctx, headW * 0.42, expression, ink, t, unit, headW * 0.08);
    if (actor.props.includes('kacamata')) {
        ctx.fillStyle = '#0F172A';
        ctx.fillRect(-headW * 0.32, -headH * 0.2, headW * 0.32, headH * 0.2);
        ctx.fillRect(headW * 0.08, -headH * 0.2, headW * 0.32, headH * 0.2);
    }
    ctx.restore();

    ctx.restore();
}

export const drawRobloxScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    const palette = resolveStoryPalette(plan);
    const { camZoom, camPanX, camPanY, scrollX, followCam, transX, transProgress, effectiveTransition, sceneIdx } = computeCameraFrame(
        scene,
        plan,
        t,
        w,
        h,
        1,
    );

    const preset = scene.background?.preset ?? 'taman';

    // Use real WebGL Three.js 3D Roblox renderer when supported by browser/GPU; falls back to 2D Canvas cleanly in Node/Vitest.
    if (renderRoblox3dToCanvas(ctx, t, scene, plan, w, h)) {
        drawStoryAtmosphere(ctx, preset, palette, t, w, h, sceneIdx);
        drawComicTitleBanner(ctx, scene, palette, t, w, h);
        if (effectiveTransition === 'fade' && transProgress < 1) {
            ctx.save();
            ctx.fillStyle = palette.bg;
            ctx.globalAlpha = (1 - transProgress) * 0.35;
            ctx.fillRect(0, 0, w, h);
            ctx.restore();
        }
        return;
    }

    const floorY = h * 0.77;

    ctx.save();
    ctx.translate(w / 2 + camPanX + transX, h / 2 + camPanY);
    ctx.scale(camZoom, camZoom);
    ctx.translate(-w / 2, -h / 2);

    drawBackdrop(
        ctx,
        preset,
        scene.background?.variant ?? ((sceneIdx % 3) + 1),
        palette,
        t,
        floorY,
        false,
        scrollX,
        w,
        h,
    );

    // Classic blocky baseplate studs along the ground
    ctx.save();
    ctx.fillStyle = 'rgba(15, 23, 42, 0.12)';
    const studStep = Math.max(24, w * 0.08);
    for (let sx = (scrollX % studStep) - studStep; sx < w + studStep; sx += studStep) {
        ctx.fillRect(sx, floorY + 4, studStep * 0.55, 5);
    }
    ctx.restore();

    const objects = resolveSceneObjects(scene, sceneIdx, false, true);
    for (const obj of objects) {
        drawSceneObject(ctx, obj, t, floorY, palette, false, w, h);
    }

    const actors = resolveMotionActors(scene, plan, sceneIdx);
    for (const resolved of actors) {
        drawRobloxBlockyActor(ctx, resolved, scene, t, floorY, palette, followCam, w, h);
    }

    ctx.restore();
    drawStoryAtmosphere(ctx, preset, palette, t, w, h, sceneIdx);
    drawComicTitleBanner(ctx, scene, palette, t, w, h);

    if (effectiveTransition === 'fade' && transProgress < 1) {
        ctx.save();
        ctx.fillStyle = palette.bg;
        ctx.globalAlpha = (1 - transProgress) * 0.35;
        ctx.fillRect(0, 0, w, h);
        ctx.restore();
    }
};
