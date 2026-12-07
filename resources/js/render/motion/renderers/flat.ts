import type { MotionActor, MotionDrawFn } from '@/render/motion/renderers/types';

function drawPastelActor(
    ctx: CanvasRenderingContext2D,
    actor: MotionActor,
    t: number,
    ink: string,
    accent: string,
    w: number,
    h: number,
): void {
    const cx = actor.pos[0] * w;
    const baseY = actor.pos[1] * h;
    const unit = Math.min(w, h) * 0.095 * actor.scale;
    const bounce = Math.sin(t * 3.5) * unit * 0.06;

    ctx.save();
    ctx.translate(cx, baseY - Math.abs(bounce));
    ctx.strokeStyle = ink;
    ctx.lineWidth = Math.max(2.5, unit * 0.07);

    // Pastel body pill
    ctx.fillStyle = actor.variant === 'anak' ? '#93C5FD' : accent || '#FCD34D';
    ctx.beginPath();
    ctx.roundRect(-unit * 0.42, -unit * 1.55, unit * 0.84, unit * 1.05, unit * 0.35);
    ctx.fill();
    ctx.stroke();

    // Legs
    ctx.fillStyle = '#475569';
    ctx.fillRect(-unit * 0.28, -unit * 0.5, unit * 0.2, unit * 0.5);
    ctx.fillRect(unit * 0.08, -unit * 0.5, unit * 0.2, unit * 0.5);

    // Head
    const headY = -unit * 2.02;
    const headR = unit * 0.42;
    ctx.fillStyle = '#FDE68A';
    ctx.beginPath();
    ctx.arc(0, headY, headR, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();

    // Hair arc
    ctx.fillStyle = '#1E293B';
    ctx.beginPath();
    ctx.arc(0, headY - headR * 0.22, headR * 0.96, Math.PI, 0);
    ctx.fill();

    // Eyes & expression
    ctx.fillStyle = ink;
    ctx.beginPath();
    ctx.arc(-headR * 0.28, headY, Math.max(2, headR * 0.1), 0, Math.PI * 2);
    ctx.arc(headR * 0.28, headY, Math.max(2, headR * 0.1), 0, Math.PI * 2);
    ctx.fill();

    ctx.beginPath();
    if (actor.expression === 'senang') {
        ctx.arc(0, headY + headR * 0.2, headR * 0.26, 0.1 * Math.PI, 0.9 * Math.PI);
    } else {
        ctx.moveTo(-headR * 0.2, headY + headR * 0.28);
        ctx.lineTo(headR * 0.2, headY + headR * 0.28);
    }
    ctx.stroke();

    ctx.restore();
}

export const drawFlatCartoonScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    const bg = plan.palette.bg || '#FEF3C7';
    const ink = plan.palette.ink || '#1E293B';
    const accent = plan.palette.accent || '#F59E0B';

    const grad = ctx.createLinearGradient(0, 0, 0, h);
    grad.addColorStop(0, bg);
    grad.addColorStop(1, '#FFFFFF');
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, w, h);

    // Soft pastel ground
    const floorY = h * 0.82;
    ctx.fillStyle = '#E2E8F0';
    ctx.fillRect(0, floorY, w, h - floorY);
    ctx.strokeStyle = ink;
    ctx.lineWidth = 3;
    ctx.beginPath();
    ctx.moveTo(0, floorY);
    ctx.lineTo(w, floorY);
    ctx.stroke();

    // Pastel decorative objects
    for (const obj of scene.objects ?? []) {
        const ox = obj.pos[0] * w;
        const oy = obj.pos[1] * h;
        const r = Math.min(w, h) * 0.055;
        ctx.save();
        ctx.fillStyle = '#A7F3D0';
        ctx.strokeStyle = ink;
        ctx.lineWidth = 2.5;
        ctx.beginPath();
        ctx.roundRect(ox - r, oy - r * 1.2, r * 2, r * 1.2, 12);
        ctx.fill();
        ctx.stroke();
        ctx.restore();
    }

    for (const actor of scene.actors ?? []) {
        drawPastelActor(ctx, actor, t, ink, accent, w, h);
    }

    if (scene.title_big) {
        ctx.save();
        const fontSize = Math.round(Math.min(w, h) * 0.05);
        ctx.font = `800 ${fontSize}px "Plus Jakarta Sans", system-ui, sans-serif`;
        ctx.textAlign = 'center';
        ctx.fillStyle = ink;
        ctx.fillText(scene.title_big.toUpperCase(), w / 2, h * 0.1);
        ctx.restore();
    }
};
