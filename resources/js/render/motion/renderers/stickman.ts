import type { MotionActor, MotionDrawFn, MotionPlanData, MotionScene } from '@/render/motion/renderers/types';

function drawBackdrop(
    ctx: CanvasRenderingContext2D,
    preset: string,
    palette: MotionPlanData['palette'],
    w: number,
    h: number,
): void {
    ctx.fillStyle = palette.bg || '#FFF1D6';
    ctx.fillRect(0, 0, w, h);

    // Subtle floor line
    const floorY = h * 0.82;
    ctx.strokeStyle = palette.ink || '#1B1B1B';
    ctx.lineWidth = Math.max(2, w * 0.004);
    ctx.beginPath();
    ctx.moveTo(0, floorY);
    ctx.lineTo(w, floorY);
    ctx.stroke();

    // Minimal geometric backdrop hints per preset
    ctx.save();
    ctx.globalAlpha = 0.16;
    ctx.fillStyle = palette.accent || '#F59E0B';
    if (preset === 'ruang_tamu' || preset === 'kantor') {
        ctx.fillRect(w * 0.1, h * 0.25, w * 0.22, h * 0.18);
        ctx.strokeRect(w * 0.1, h * 0.25, w * 0.22, h * 0.18);
    } else if (preset === 'langit_malam') {
        ctx.fillStyle = '#0F172A';
        ctx.globalAlpha = 0.88;
        ctx.fillRect(0, 0, w, floorY);
    } else if (preset === 'jalan_kota' || preset === 'taman') {
        ctx.beginPath();
        ctx.arc(w * 0.8, h * 0.22, w * 0.08, 0, Math.PI * 2);
        ctx.fill();
    }
    ctx.restore();
}

function drawStickmanActor(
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
    const bob = actor.action === 'berjalan' || actor.action === 'berlari' ? Math.abs(Math.sin(t * 7)) * unit * 0.15 : Math.sin(t * 2.2) * unit * 0.04;

    ctx.save();
    ctx.translate(cx, baseY - bob);
    ctx.strokeStyle = ink;
    ctx.lineWidth = Math.max(3, unit * 0.09);
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';

    const legSwing =
        actor.action === 'berjalan'
            ? Math.sin(t * 6) * unit * 0.45
            : actor.action === 'berlari'
              ? Math.sin(t * 11) * unit * 0.65
              : unit * 0.35;

    // Legs
    ctx.beginPath();
    ctx.moveTo(0, -unit * 0.75);
    ctx.lineTo(-legSwing, 0);
    ctx.moveTo(0, -unit * 0.75);
    ctx.lineTo(legSwing, 0);
    ctx.stroke();

    // Torso
    const hipY = -unit * 0.75;
    const shoulderY = -unit * 1.65;
    ctx.beginPath();
    ctx.moveTo(0, hipY);
    ctx.lineTo(0, shoulderY);
    ctx.stroke();

    // Arms
    const waveAngle = actor.action === 'melambai' ? Math.sin(t * 8) * 0.5 - 1.2 : 0.4;
    const leftArmX = -unit * 0.5;
    const leftArmY = actor.action === 'berpikir' ? shoulderY - unit * 0.25 : shoulderY + unit * 0.45;
    const rightArmX = actor.action === 'menunjuk' ? unit * 0.85 : Math.cos(waveAngle) * unit * 0.65;
    const rightArmY =
        actor.action === 'melambai'
            ? shoulderY + Math.sin(waveAngle) * unit * 0.65
            : actor.action === 'menunjuk'
              ? shoulderY - unit * 0.05
              : shoulderY + unit * 0.45;

    ctx.beginPath();
    ctx.moveTo(0, shoulderY + unit * 0.1);
    ctx.lineTo(leftArmX, leftArmY);
    ctx.moveTo(0, shoulderY + unit * 0.1);
    ctx.lineTo(rightArmX, rightArmY);
    ctx.stroke();

    // White head with bold outline
    const headR = unit * 0.42;
    const headY = shoulderY - headR - unit * 0.08;
    ctx.beginPath();
    ctx.arc(0, headY, headR, 0, Math.PI * 2);
    ctx.fillStyle = '#FFFFFF';
    ctx.fill();
    ctx.stroke();

    // Props
    if (actor.props.includes('topi_biru')) {
        ctx.fillStyle = '#2563EB';
        ctx.beginPath();
        ctx.arc(0, headY - headR * 0.3, headR * 0.95, Math.PI, 0);
        ctx.fill();
        ctx.fillRect(-headR * 1.1, headY - headR * 0.35, headR * 2.2, headR * 0.16);
    }

    // Eyes
    ctx.fillStyle = ink;
    const eyeY = headY - headR * 0.12;
    const eyeR = Math.max(2, headR * 0.11);
    ctx.beginPath();
    ctx.arc(-headR * 0.3, eyeY, eyeR, 0, Math.PI * 2);
    ctx.arc(headR * 0.3, eyeY, eyeR, 0, Math.PI * 2);
    ctx.fill();

    if (actor.props.includes('kacamata')) {
        ctx.strokeStyle = ink;
        ctx.lineWidth = Math.max(2, unit * 0.05);
        ctx.strokeRect(-headR * 0.52, eyeY - headR * 0.2, headR * 0.44, headR * 0.36);
        ctx.strokeRect(headR * 0.08, eyeY - headR * 0.2, headR * 0.44, headR * 0.36);
        ctx.beginPath();
        ctx.moveTo(-headR * 0.08, eyeY);
        ctx.lineTo(headR * 0.08, eyeY);
        ctx.stroke();
    }

    // Mouth expression
    ctx.beginPath();
    ctx.lineWidth = Math.max(2, unit * 0.06);
    const mouthY = headY + headR * 0.32;
    if (actor.expression === 'senang') {
        ctx.arc(0, mouthY - headR * 0.1, headR * 0.3, 0.15 * Math.PI, 0.85 * Math.PI);
    } else if (actor.expression === 'sedih') {
        ctx.arc(0, mouthY + headR * 0.2, headR * 0.26, 1.15 * Math.PI, 1.85 * Math.PI);
    } else if (actor.expression === 'kaget') {
        ctx.arc(0, mouthY, headR * 0.16, 0, Math.PI * 2);
    } else {
        ctx.moveTo(-headR * 0.24, mouthY);
        ctx.lineTo(headR * 0.24, mouthY);
    }
    ctx.stroke();

    // Accent badge if variant is anak
    if (actor.variant === 'anak') {
        ctx.fillStyle = accent;
        ctx.beginPath();
        ctx.arc(0, shoulderY + unit * 0.35, unit * 0.12, 0, Math.PI * 2);
        ctx.fill();
    }

    ctx.restore();
}

function drawTitleBanner(
    ctx: CanvasRenderingContext2D,
    scene: MotionScene,
    palette: MotionPlanData['palette'],
    w: number,
    h: number,
): void {
    if (!scene.title_big) {
        return;
    }

    ctx.save();
    const fontSize = Math.round(Math.min(w, h) * 0.055);
    ctx.font = `900 ${fontSize}px "Plus Jakarta Sans", system-ui, sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'top';

    const maxW = w * 0.86;
    const words = scene.title_big.toUpperCase().split(' ');
    const lines: string[] = [];
    let current = '';

    for (const word of words) {
        const next = current ? `${current} ${word}` : word;
        if (ctx.measureText(next).width > maxW && current) {
            lines.push(current);
            current = word;
        } else {
            current = next;
        }
    }
    if (current) {
        lines.push(current);
    }

    const startY = h * 0.09;
    const lh = fontSize * 1.15;
    lines.forEach((line, idx) => {
        const y = startY + idx * lh;
        ctx.fillStyle = palette.accent || '#F59E0B';
        ctx.strokeStyle = palette.ink || '#1B1B1B';
        ctx.lineWidth = Math.max(4, fontSize * 0.14);
        ctx.strokeText(line, w / 2, y);
        ctx.fillText(line, w / 2, y);
    });
    ctx.restore();
}

export const drawStickmanScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    const camZoom =
        scene.camera?.move?.includes('zoom_in') ? 1 + 0.08 * Math.min(1, t / Math.max(1, scene.duration_ms / 1000)) : 1;

    ctx.save();
    ctx.translate(w / 2, h / 2);
    ctx.scale(camZoom, camZoom);
    ctx.translate(-w / 2, -h / 2);

    drawBackdrop(ctx, scene.background?.preset ?? 'studio_minimal', plan.palette, w, h);

    for (const obj of scene.objects ?? []) {
        const ox = obj.pos[0] * w;
        const oy = obj.pos[1] * h;
        const s = Math.min(w, h) * 0.06;
        ctx.save();
        ctx.fillStyle = plan.palette.accent || '#F59E0B';
        ctx.strokeStyle = plan.palette.ink || '#1B1B1B';
        ctx.lineWidth = 3;
        ctx.beginPath();
        ctx.roundRect(ox - s, oy - s, s * 2, s, 8);
        ctx.fill();
        ctx.stroke();
        ctx.restore();
    }

    for (const actor of scene.actors ?? []) {
        drawStickmanActor(ctx, actor, t, plan.palette.ink || '#1B1B1B', plan.palette.accent || '#F59E0B', w, h);
    }

    ctx.restore();
    drawTitleBanner(ctx, scene, plan.palette, w, h);
};
