import {
    clamp,
    computeCameraFrame,
    drawComicTitleBanner,
    drawEllipsePath,
    drawMotionFaceFeatures,
    resolveMotionActors,
    resolveSceneObjects,
    type ResolvedActorState,
} from '@/render/motion/renderers/shared';
import { drawBackdrop, drawSceneObject } from '@/render/motion/renderers/stickman';
import type { MotionDrawFn, MotionPalette, MotionScene } from '@/render/motion/renderers/types';

function drawFlatCartoonActor(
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
    const expression = actor.expression || 'datar';
    const variant = actor.variant || 'dewasa';
    const isChild = variant.includes('anak');
    const isWoman = /wanita|perempuan|ibu|istri|gadis/.test(variant);
    const isElder = /tua|kakek|nenek/.test(variant);
    const isPrehistoric = variant.includes('purba') || actor.props.includes('kulit_hewan');

    const sceneDurSec = Math.max(2.5, (scene.duration_ms || 5000) / 1000);
    const progress = clamp(t / sceneDurSec, 0, 1);

    const scaleMult = (isChild ? 0.84 : 1) * clamp(actor.scale || 1, 0.55, 1.8);
    const baseFactor = h > w ? 0.14 : 0.115;
    const unit = Math.min(w, h) * baseFactor * scaleMult;
    const ink = palette.ink || '#1E293B';
    const accent = palette.accent || '#F59E0B';
    const strokeW = Math.max(2.5, unit * 0.065);

    let cx = clamp(actor.pos[0] ?? 0.5, 0.16, 0.84) * w;
    if (!followCam && (action === 'berjalan' || action === 'berlari')) {
        const span = w * (action === 'berlari' ? 0.4 : 0.26);
        const startX = clamp(cx - dirSign * span * 0.45, w * 0.18, w * 0.82);
        const endX = clamp(cx + dirSign * span * 0.55, w * 0.18, w * 0.82);
        cx = startX + (endX - startX) * progress;
    }

    const baseY = Math.min(clamp(actor.pos[1] ?? 0.77, 0.35, 0.82) * h, floorY);
    const speed = action === 'berlari' ? 12 : action === 'berjalan' ? 7 : 3.2;
    const phase = t * speed;
    const bounce =
        action === 'berlari'
            ? Math.abs(Math.sin(phase)) * unit * 0.2
            : action === 'berjalan'
              ? Math.abs(Math.sin(phase)) * unit * 0.1
              : action === 'melambai'
                ? Math.abs(Math.sin(t * 5)) * unit * 0.08
                : Math.sin(t * 2.5) * unit * 0.03;

    // Ground contact shadow
    ctx.save();
    ctx.fillStyle = 'rgba(15, 23, 42, 0.16)';
    drawEllipsePath(ctx, cx, baseY + 2, unit * 0.58, unit * 0.13);
    ctx.fill();
    ctx.restore();

    ctx.save();
    ctx.translate(cx, baseY - bounce);

    if (action === 'duduk') {
        ctx.fillStyle = '#CBD5E1';
        ctx.strokeStyle = ink;
        ctx.lineWidth = strokeW;
        ctx.beginPath();
        ctx.roundRect(-unit * 0.45, -unit * 0.55, unit * 0.9, unit * 0.55, 8);
        ctx.fill();
        ctx.stroke();
    }

    ctx.scale(dirSign, 1);
    ctx.strokeStyle = ink;
    ctx.lineWidth = strokeW;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';

    const hipY = action === 'duduk' ? -unit * 0.56 : -unit * 0.68;
    const leanX = action === 'berlari' ? unit * 0.18 : action === 'berjalan' ? unit * 0.07 : 0;
    const shoulderY = hipY - unit * 0.92;

    // Pastel legs + rounded shoes
    const stride =
        action === 'berlari'
            ? Math.sin(phase) * unit * 0.5
            : action === 'berjalan'
              ? Math.sin(phase) * unit * 0.34
              : 0;

    const drawLeg = (hipOffset: number, footX: number, footY: number): void => {
        ctx.strokeStyle = '#334155';
        ctx.lineWidth = Math.max(4, unit * 0.2);
        ctx.beginPath();
        ctx.moveTo(hipOffset, hipY);
        ctx.lineTo(footX, footY - unit * 0.08);
        ctx.stroke();
        ctx.fillStyle = '#1E293B';
        ctx.beginPath();
        ctx.roundRect(footX - unit * 0.12, footY - unit * 0.14, unit * 0.28, unit * 0.14, 5);
        ctx.fill();
    };

    if (action === 'duduk') {
        drawLeg(-unit * 0.12, unit * 0.46, -unit * 0.05);
        drawLeg(unit * 0.14, unit * 0.58, 0);
    } else {
        drawLeg(-unit * 0.16, -unit * 0.14 - stride, 0);
        drawLeg(unit * 0.16, unit * 0.14 + stride, 0);
    }

    // Back arm
    const armSwing = action === 'berlari' || action === 'berjalan' ? Math.sin(phase) * unit * 0.35 : 0;
    ctx.strokeStyle = '#FDBA74';
    ctx.lineWidth = Math.max(4, unit * 0.17);
    ctx.beginPath();
    ctx.moveTo(leanX - unit * 0.25, shoulderY + unit * 0.15);
    ctx.lineTo(leanX - unit * 0.42 + armSwing, shoulderY + unit * 0.65);
    ctx.stroke();

    // Pastel torso shirt / tunic
    ctx.fillStyle = isPrehistoric ? '#D97706' : isWoman ? '#F472B6' : isChild ? '#60A5FA' : accent;
    ctx.strokeStyle = ink;
    ctx.lineWidth = strokeW;
    ctx.beginPath();
    ctx.roundRect(leanX - unit * 0.42, shoulderY, unit * 0.84, unit * 0.96, unit * 0.32);
    ctx.fill();
    ctx.stroke();

    if (isWoman) {
        ctx.fillStyle = '#FB7185';
        ctx.beginPath();
        ctx.moveTo(leanX - unit * 0.34, hipY - unit * 0.12);
        ctx.lineTo(leanX + unit * 0.34, hipY - unit * 0.12);
        ctx.lineTo(leanX + unit * 0.48, hipY + unit * 0.24);
        ctx.lineTo(leanX - unit * 0.48, hipY + unit * 0.24);
        ctx.closePath();
        ctx.fill();
        ctx.stroke();
    }

    // Front animated arm + hand props
    let handX = leanX + unit * 0.46 - armSwing;
    let handY = shoulderY + unit * 0.66;
    if (action === 'melambai') {
        handX = leanX + unit * 0.62 + Math.sin(t * 9) * unit * 0.18;
        handY = shoulderY - unit * 0.42;
    } else if (action === 'menunjuk') {
        handX = leanX + unit * 0.96 + Math.sin(t * 7) * unit * 0.06;
        handY = shoulderY + unit * 0.08;
    } else if (action === 'berpikir') {
        handX = leanX + unit * 0.18;
        handY = shoulderY - unit * 0.08;
    } else if (action === 'duduk') {
        handX = leanX + unit * 0.44;
        handY = hipY - unit * 0.05;
    }

    ctx.strokeStyle = '#FDBA74';
    ctx.lineWidth = Math.max(4, unit * 0.17);
    ctx.beginPath();
    ctx.moveTo(leanX + unit * 0.24, shoulderY + unit * 0.16);
    ctx.lineTo(handX, handY);
    ctx.stroke();
    ctx.fillStyle = '#FDBA74';
    ctx.beginPath();
    ctx.arc(handX, handY, unit * 0.1, 0, Math.PI * 2);
    ctx.fill();

    // Head
    const headR = unit * (isChild ? 0.47 : 0.43);
    const headX = leanX;
    const headY = shoulderY - headR - unit * 0.06;
    const tilt = action === 'berpikir' ? -0.1 : expression === 'bingung' ? 0.14 : Math.sin(t * 4) * 0.03;

    ctx.save();
    ctx.translate(headX, headY);
    ctx.rotate(tilt);

    ctx.fillStyle = '#FDE68A';
    ctx.strokeStyle = ink;
    ctx.lineWidth = strokeW;
    ctx.beginPath();
    ctx.arc(0, 0, headR, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();

    // Stylized hair / cap
    if (actor.props.includes('topi_biru')) {
        ctx.fillStyle = '#2563EB';
        ctx.beginPath();
        ctx.arc(0, -headR * 0.28, headR * 0.98, Math.PI, 0);
        ctx.fill();
        ctx.fillRect(-headR * 0.85, -headR * 0.34, headR * 2.0, headR * 0.18);
    } else {
        ctx.fillStyle = isElder ? '#CBD5E1' : '#1E293B';
        ctx.beginPath();
        ctx.arc(0, -headR * 0.18, headR * 1.0, Math.PI * 0.92, Math.PI * 0.08);
        ctx.fill();
        if (isWoman) {
            ctx.beginPath();
            ctx.arc(-headR * 1.02, headR * 0.08, headR * 0.3, 0, Math.PI * 2);
            ctx.fill();
        }
    }

    // Blushing cheeks
    ctx.fillStyle = 'rgba(244, 114, 182, 0.38)';
    ctx.beginPath();
    ctx.arc(-headR * 0.42, headR * 0.18, headR * 0.14, 0, Math.PI * 2);
    ctx.arc(headR * 0.44, headR * 0.18, headR * 0.14, 0, Math.PI * 2);
    ctx.fill();

    drawMotionFaceFeatures(ctx, headR, expression, ink, t, unit, headR * 0.08);

    if (actor.props.includes('kacamata')) {
        const eyeY = -headR * 0.1;
        ctx.strokeStyle = ink;
        ctx.lineWidth = Math.max(2, unit * 0.045);
        ctx.strokeRect(-headR * 0.4, eyeY - headR * 0.18, headR * 0.4, headR * 0.34);
        ctx.strokeRect(headR * 0.12, eyeY - headR * 0.18, headR * 0.4, headR * 0.34);
    }

    ctx.restore();
    ctx.restore();

    // Reaction icon
    let sym = '';
    if (expression === 'kaget') {
        sym = '!';
    } else if (expression === 'bingung' || action === 'berpikir') {
        sym = '?';
    } else if (action === 'menunjuk') {
        sym = '💡';
    }
    if (sym) {
        const bx = cx + dirSign * unit * 0.7;
        const by = baseY - bounce - unit * 2.4 + Math.sin(t * 5) * unit * 0.08;
        ctx.save();
        ctx.fillStyle = accent;
        ctx.strokeStyle = ink;
        ctx.lineWidth = 2;
        ctx.beginPath();
        ctx.arc(bx, by, unit * 0.22, 0, Math.PI * 2);
        ctx.fill();
        ctx.stroke();
        ctx.fillStyle = '#FFFFFF';
        ctx.font = `900 ${Math.round(unit * 0.28)}px "Plus Jakarta Sans", sans-serif`;
        ctx.textAlign = 'center';
        ctx.textBaseline = 'middle';
        ctx.fillText(sym, bx, by + 1);
        ctx.restore();
    }
}

export const drawFlatCartoonScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    const palette: MotionPalette = {
        bg: plan.palette?.bg || '#FEF3C7',
        ink: plan.palette?.ink || '#1E293B',
        accent: plan.palette?.accent || '#F59E0B',
    };

    const { camZoom, camPanX, camPanY, scrollX, followCam, transX, transProgress, sceneIdx } = computeCameraFrame(
        scene,
        plan,
        t,
        w,
        h,
        1,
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
        drawFlatCartoonActor(ctx, resolved, scene, t, floorY, palette, followCam, w, h);
    }

    ctx.restore();
    drawComicTitleBanner(ctx, scene, palette, t, w, h);

    if (scene.transition_in === 'fade' && transProgress < 1) {
        ctx.save();
        ctx.fillStyle = palette.bg;
        ctx.globalAlpha = (1 - transProgress) * 0.4;
        ctx.fillRect(0, 0, w, h);
        ctx.restore();
    }
};
