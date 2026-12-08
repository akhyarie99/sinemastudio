import {
    actorUnitSize,
    clamp,
    computeCameraFrame,
    drawComicTitleBanner,
    drawEllipsePath,
    drawQuad,
    drawStoryAtmosphere,
    groundStageY,
    resolveMotionActors,
    resolveSceneObjects,
    type ResolvedActorState,
} from '@/render/motion/renderers/shared';
import { drawBackdrop, drawSceneObject } from '@/render/motion/renderers/stickman';
import type { MotionDrawFn, MotionPalette, MotionScene } from '@/render/motion/renderers/types';

function drawMosqueBackdropAccents(
    ctx: CanvasRenderingContext2D,
    floorY: number,
    isNight: boolean,
    t: number,
    w: number,
    h: number,
): void {
    ctx.save();
    // Distant peaceful mosque dome & minaret silhouette
    ctx.fillStyle = isNight ? 'rgba(16, 185, 129, 0.14)' : 'rgba(5, 150, 105, 0.1)';
    const mx = w * 0.78;
    const domeR = Math.min(w, h) * 0.1;
    ctx.beginPath();
    ctx.arc(mx, floorY - h * 0.14, domeR, Math.PI, 0);
    ctx.lineTo(mx + domeR, floorY);
    ctx.lineTo(mx - domeR, floorY);
    ctx.fill();
    // Minaret
    ctx.fillRect(mx + domeR * 1.12, floorY - h * 0.28, domeR * 0.24, h * 0.28);

    // Subtle hanging Islamic lantern on top left with gentle swing
    const lx = w * 0.16;
    const swing = Math.sin(t * 1.8) * 6;
    ctx.strokeStyle = isNight ? 'rgba(251, 191, 36, 0.45)' : 'rgba(180, 83, 9, 0.28)';
    ctx.lineWidth = 2;
    ctx.beginPath();
    ctx.moveTo(lx, 0);
    ctx.lineTo(lx + swing, h * 0.13);
    ctx.stroke();

    ctx.fillStyle = isNight ? 'rgba(251, 191, 36, 0.75)' : 'rgba(245, 158, 11, 0.45)';
    ctx.beginPath();
    ctx.roundRect(lx + swing - 10, h * 0.13, 20, 26, 5);
    ctx.fill();

    // Decorative crescent moon in upper sky
    const moonX = w * 0.82;
    const moonY = h * 0.18;
    const moonR = Math.min(w, h) * 0.045;
    ctx.fillStyle = isNight ? 'rgba(254, 240, 138, 0.8)' : 'rgba(217, 119, 6, 0.22)';
    ctx.beginPath();
    ctx.arc(moonX, moonY, moonR, 0, Math.PI * 2);
    ctx.fill();
    ctx.restore();
}

function drawFacelessMuslimActor(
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
    const variant = actor.variant || 'dewasa';
    const isWoman = /wanita|perempuan|ibu|istri|gadis|akhwat|muslimah/.test(variant);
    const isChild = variant.includes('anak');

    const sceneDurSec = Math.max(2.5, (scene.duration_ms || 5000) / 1000);
    const progress = clamp(t / sceneDurSec, 0, 1);

    const unit = actorUnitSize(w, h, actor.scale, isChild, 0.175, 0.124);
    let cx = clamp(actor.pos[0] ?? 0.5, 0.2, 0.8) * w;
    if (!followCam && (action === 'berjalan' || action === 'berlari')) {
        const span = w * (action === 'berlari' ? 0.34 : 0.22);
        cx = clamp(cx - dirSign * span * 0.45 + dirSign * span * progress, w * 0.2, w * 0.8);
    }

    const baseY = groundStageY(actor.pos[1], floorY, h);
    const speed = action === 'berlari' ? 10 : action === 'berjalan' ? 6 : 2.6;
    const phase = t * speed;
    const bounce =
        action === 'berjalan' || action === 'berlari'
            ? Math.abs(Math.sin(phase)) * unit * 0.08
            : Math.sin(t * 2.2) * unit * 0.025;

    const ink = palette.ink || '#1E293B';

    // Soft ground shadow
    ctx.save();
    ctx.fillStyle = 'rgba(15, 23, 42, 0.14)';
    drawEllipsePath(ctx, cx, baseY + 2, unit * 0.56, unit * 0.12);
    ctx.fill();
    ctx.restore();

    ctx.save();
    ctx.translate(cx, baseY - bounce);

    if (action === 'duduk') {
        ctx.fillStyle = '#E2E8F0';
        ctx.beginPath();
        ctx.roundRect(-unit * 0.46, -unit * 0.48, unit * 0.92, unit * 0.48, 8);
        ctx.fill();
    }

    ctx.scale(dirSign, 1);

    const hipY = action === 'duduk' ? -unit * 0.5 : -unit * 0.62;
    const shoulderY = hipY - unit * 0.96;
    const stride = action === 'berlari' ? Math.sin(phase) * unit * 0.4 : action === 'berjalan' ? Math.sin(phase) * unit * 0.28 : 0;

    // Clean flat legs / footwear
    ctx.strokeStyle = '#334155';
    ctx.lineWidth = Math.max(4, unit * 0.18);
    ctx.lineCap = 'round';
    if (action === 'duduk') {
        ctx.beginPath();
        ctx.moveTo(0, hipY);
        ctx.lineTo(unit * 0.45, -unit * 0.06);
        ctx.stroke();
    } else {
        ctx.beginPath();
        ctx.moveTo(-unit * 0.15, hipY);
        ctx.lineTo(-unit * 0.16 - stride, -unit * 0.04);
        ctx.moveTo(unit * 0.15, hipY);
        ctx.lineTo(unit * 0.16 + stride, -unit * 0.04);
        ctx.stroke();
    }

    // Flowing Modest Gamis / Baju Koko Tunic
    if (isWoman) {
        ctx.fillStyle = '#0D9488'; // serene teal-emerald abaya
        ctx.beginPath();
        ctx.moveTo(-unit * 0.36, shoulderY + unit * 0.08);
        ctx.lineTo(unit * 0.36, shoulderY + unit * 0.08);
        ctx.lineTo(unit * 0.54, -unit * 0.08);
        ctx.lineTo(-unit * 0.54, -unit * 0.08);
        ctx.closePath();
        ctx.fill();
    } else {
        // Baju koko tunic extending gently past hips
        ctx.fillStyle = '#0F766E';
        ctx.beginPath();
        ctx.roundRect(-unit * 0.42, shoulderY, unit * 0.84, unit * 1.15, unit * 0.24);
        ctx.fill();

        // Minimal collar placket detail
        ctx.fillStyle = '#CCFBF1';
        ctx.fillRect(-unit * 0.05, shoulderY + unit * 0.04, unit * 0.1, unit * 0.32);
    }

    // Animated flat hand gestures (no facial expressions needed!)
    let rHandX = unit * 0.42;
    let rHandY = shoulderY + unit * 0.66;
    if (action === 'melambai') {
        rHandX = unit * 0.6 + Math.sin(t * 7) * unit * 0.16;
        rHandY = shoulderY - unit * 0.28;
    } else if (action === 'menunjuk') {
        rHandX = unit * 0.92 + Math.sin(t * 6) * unit * 0.06;
        rHandY = shoulderY + unit * 0.14;
    } else if (action === 'berpikir') {
        rHandX = unit * 0.18;
        rHandY = shoulderY - unit * 0.04;
    } else if (action === 'berjalan' || action === 'berlari') {
        rHandX = unit * 0.36 - stride * 0.8;
        rHandY = shoulderY + unit * 0.66;
    }

    ctx.strokeStyle = isWoman ? '#14B8A6' : '#0F766E';
    ctx.lineWidth = Math.max(4, unit * 0.17);
    ctx.beginPath();
    ctx.moveTo(unit * 0.24, shoulderY + unit * 0.16);
    ctx.lineTo(rHandX, rHandY);
    ctx.stroke();

    // Smooth flat skin hand circle
    ctx.fillStyle = '#F3D2B3';
    ctx.beginPath();
    ctx.arc(rHandX, rHandY, unit * 0.09, 0, Math.PI * 2);
    ctx.fill();

    // COMPLETELY FACELESS HEAD (STRICTLY NO EYES, NO NOSE, NO MOUTH)
    const headR = unit * (isChild ? 0.44 : 0.4);
    const headY = shoulderY - headR - unit * 0.05;
    const headTilt = action === 'berpikir' ? -0.1 : Math.sin(t * 3) * 0.025;

    ctx.save();
    ctx.translate(0, headY);
    ctx.rotate(headTilt);

    if (isWoman) {
        // Flowing Khimar / Hijab framing the blank oval face smoothly
        ctx.fillStyle = '#99F6E4';
        ctx.beginPath();
        ctx.arc(0, 0, headR * 1.18, Math.PI * 0.8, Math.PI * 0.2);
        drawQuad(ctx, headR * 1.15, headR * 1.4, 0, headR * 1.55);
        drawQuad(ctx, -headR * 1.25, headR * 1.4, -headR * 1.12, 0);
        ctx.fill();

        // Smooth blank faceless oval (zero eyes/nose/mouth)
        ctx.fillStyle = '#F3D2B3';
        drawEllipsePath(ctx, headR * 0.12, 0, headR * 0.78, headR * 0.88);
        ctx.fill();
    } else {
        // Smooth blank faceless head circle (zero eyes/nose/mouth)
        ctx.fillStyle = '#F3D2B3';
        ctx.beginPath();
        ctx.arc(0, 0, headR, 0, Math.PI * 2);
        ctx.fill();

        // Clean Black/Dark Peci / Kopiah Cap
        ctx.fillStyle = '#0F172A';
        ctx.beginPath();
        ctx.roundRect(-headR * 0.86, -headR * 1.05, headR * 1.72, headR * 0.56, 6);
        ctx.fill();
    }

    ctx.restore();
    ctx.restore();

    // Subtle glowing lightbulb or question symbol above head ONLY for thinking/pointing
    if (action === 'berpikir' || action === 'menunjuk') {
        const bx = cx + dirSign * unit * 0.65;
        const by = baseY - bounce - unit * 2.25 + Math.sin(t * 4) * unit * 0.06;
        ctx.save();
        ctx.fillStyle = action === 'menunjuk' ? '#F59E0B' : '#0D9488';
        ctx.beginPath();
        ctx.arc(bx, by, unit * 0.2, 0, Math.PI * 2);
        ctx.fill();
        ctx.fillStyle = '#FFFFFF';
        ctx.font = `900 ${Math.round(unit * 0.26)}px "Plus Jakarta Sans", sans-serif`;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(action === 'menunjuk' ? '✦' : '?', bx, by + 1);
        ctx.restore();
    }
    void ink;
}

export const drawMuslimFlatScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    const isNight = scene.background?.preset === 'langit_malam';
    const palette: MotionPalette = {
        bg: isNight ? '#0F292E' : plan.palette?.bg || '#FEF9EF',
        ink: isNight ? '#F8FAFC' : '#1E293B',
        accent: '#0D9488',
    };

    const { camZoom, camPanX, camPanY, scrollX, followCam, transX, transProgress, sceneIdx } = computeCameraFrame(
        scene,
        plan,
        t,
        w,
        h,
        0.75,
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

    drawMosqueBackdropAccents(ctx, floorY, isNight, t, w, h);

    const objects = resolveSceneObjects(scene, sceneIdx, false, true);
    for (const obj of objects) {
        drawSceneObject(ctx, obj, t, floorY, palette, false, w, h);
    }

    const actors = resolveMotionActors(scene, plan, sceneIdx);
    for (const resolved of actors) {
        drawFacelessMuslimActor(ctx, resolved, scene, t, floorY, palette, followCam, w, h);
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
