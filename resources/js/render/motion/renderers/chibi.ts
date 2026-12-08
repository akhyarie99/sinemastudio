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
    type ResolvedActorState,
} from '@/render/motion/renderers/shared';
import { drawBackdrop, drawSceneObject } from '@/render/motion/renderers/stickman';
import type { MotionDrawFn, MotionPalette, MotionScene } from '@/render/motion/renderers/types';

function drawChibiActor(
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

    const sceneDurSec = Math.max(2.5, (scene.duration_ms || 5000) / 1000);
    const progress = clamp(t / sceneDurSec, 0, 1);

    const unit = actorUnitSize(w, h, actor.scale, false, 0.165, 0.118);
    let cx = clamp(actor.pos[0] ?? 0.5, 0.2, 0.8) * w;
    if (!followCam && (action === 'berjalan' || action === 'berlari')) {
        const span = w * (action === 'berlari' ? 0.34 : 0.22);
        cx = clamp(cx - dirSign * span * 0.45 + dirSign * span * progress, w * 0.2, w * 0.8);
    }

    const baseY = groundStageY(actor.pos[1], floorY, h);
    const hop =
        action === 'berjalan' || action === 'berlari' || action === 'melambai'
            ? Math.abs(Math.sin(t * 7.5)) * unit * 0.16
            : Math.sin(t * 3.5) * unit * 0.04;

    const ink = palette.ink || '#1E293B';

    // Ground shadow
    ctx.save();
    ctx.fillStyle = 'rgba(15, 23, 42, 0.15)';
    drawEllipsePath(ctx, cx, baseY + 2, unit * 0.55, unit * 0.12);
    ctx.fill();
    ctx.restore();

    ctx.save();
    ctx.translate(cx, baseY - hop);
    ctx.scale(dirSign, 1);

    // Chibi stubby cute legs & compact torso
    const hipY = -unit * 0.42;
    const shoulderY = hipY - unit * 0.68;
    const stride = action === 'berjalan' || action === 'berlari' ? Math.sin(t * 8) * unit * 0.25 : 0;

    ctx.fillStyle = '#475569';
    ctx.strokeStyle = ink;
    ctx.lineWidth = Math.max(2.5, unit * 0.06);
    ctx.beginPath();
    ctx.roundRect(-unit * 0.24 - stride * 0.5, hipY, unit * 0.2, -hipY, 6);
    ctx.roundRect(unit * 0.06 + stride * 0.5, hipY, unit * 0.2, -hipY, 6);
    ctx.fill();
    ctx.stroke();

    // Cute chibi outfit
    ctx.fillStyle = isWoman ? '#F472B6' : '#38BDF8';
    ctx.beginPath();
    ctx.roundRect(-unit * 0.38, shoulderY, unit * 0.76, unit * 0.72, unit * 0.28);
    ctx.fill();
    ctx.stroke();

    // Cute stubby arm
    const waveOffset = action === 'melambai' ? -unit * 0.45 + Math.sin(t * 9) * unit * 0.15 : unit * 0.38;
    const armX = action === 'menunjuk' ? unit * 0.72 : unit * 0.46;
    const armY = action === 'menunjuk' ? shoulderY + unit * 0.1 : shoulderY + waveOffset;
    ctx.strokeStyle = '#FED7AA';
    ctx.lineWidth = Math.max(4, unit * 0.16);
    ctx.lineCap = 'round';
    ctx.beginPath();
    ctx.moveTo(unit * 0.24, shoulderY + unit * 0.16);
    ctx.lineTo(armX, armY);
    ctx.stroke();

    // Signature oversized Chibi head (big cute head ratio!)
    const headR = unit * 0.64;
    const headY = shoulderY - headR + unit * 0.04;
    ctx.save();
    ctx.translate(0, headY);

    ctx.fillStyle = '#FFEDD5';
    ctx.strokeStyle = ink;
    ctx.lineWidth = Math.max(2.5, unit * 0.06);
    ctx.beginPath();
    ctx.arc(0, 0, headR, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();

    // Cute pastel hair + ribbon or tuft
    ctx.fillStyle = isWoman ? '#A855F7' : '#334155';
    ctx.beginPath();
    ctx.arc(0, -headR * 0.18, headR * 1.02, Math.PI * 0.88, Math.PI * 0.12);
    ctx.fill();
    if (isWoman) {
        ctx.fillStyle = '#F43F5E';
        ctx.beginPath();
        ctx.arc(-headR * 0.68, -headR * 0.68, headR * 0.22, 0, Math.PI * 2);
        ctx.fill();
    }

    // Rosy cheeks
    ctx.fillStyle = 'rgba(251, 113, 133, 0.45)';
    ctx.beginPath();
    ctx.arc(-headR * 0.45, headR * 0.22, headR * 0.15, 0, Math.PI * 2);
    ctx.arc(headR * 0.48, headR * 0.22, headR * 0.15, 0, Math.PI * 2);
    ctx.fill();

    drawMotionFaceFeatures(ctx, headR, expression, ink, t, unit * 1.25, headR * 0.08);
    ctx.restore();
    ctx.restore();
}

export const drawChibiScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    const palette: MotionPalette = {
        bg: plan.palette?.bg || '#FDF2F8',
        ink: plan.palette?.ink || '#1E293B',
        accent: plan.palette?.accent || '#EC4899',
    };

    const { camZoom, camPanX, camPanY, scrollX, followCam, transX, transProgress, sceneIdx } = computeCameraFrame(
        scene,
        plan,
        t,
        w,
        h,
        0.9,
    );

    const floorY = h * 0.77;

    ctx.save();
    ctx.translate(w / 2 + camPanX + transX, h / 2 + camPanY);
    ctx.scale(camZoom, camZoom);
    ctx.translate(-w / 2, -h / 2);

    drawBackdrop(
        ctx,
        scene.background?.preset ?? 'taman',
        scene.background?.variant ?? ((sceneIdx % 3) + 1),
        palette,
        t,
        floorY,
        false,
        scrollX,
        w,
        h,
    );

    const objects = resolveSceneObjects(scene, sceneIdx, false, true);
    for (const obj of objects) {
        drawSceneObject(ctx, obj, t, floorY, palette, false, w, h);
    }

    const actors = resolveMotionActors(scene, plan, sceneIdx);
    for (const resolved of actors) {
        drawChibiActor(ctx, resolved, scene, t, floorY, palette, followCam, w, h);
    }

    ctx.restore();
    drawStoryAtmosphere(ctx, scene.background?.preset ?? 'taman', palette, t, w, h, sceneIdx);
    drawComicTitleBanner(ctx, scene, palette, t, w, h);

    if ((scene.transition_in ?? 'fade') === 'fade' && transProgress < 1) {
        ctx.save();
        ctx.fillStyle = palette.bg;
        ctx.globalAlpha = (1 - transProgress) * 0.35;
        ctx.fillRect(0, 0, w, h);
        ctx.restore();
    }
};
