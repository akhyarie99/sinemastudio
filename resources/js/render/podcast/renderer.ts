import {
    PODCAST_THEMES,
    type PodcastAvatarId,
    type PodcastState,
    type PodcastThemeSpec,
    type PodcastTurn,
} from '@/render/podcast/types';
import {
    DEFAULT_SUBTITLE_STYLE,
    drawSubtitle,
    splitIntoSubtitleChunks,
    type SubtitleCanvasStyle,
} from '@/render/subtitles';

export interface PodcastTurnMedia {
    kind: 'video' | 'image';
    source: CanvasImageSource;
    width: number;
    height: number;
}

export interface PodcastRenderFrameInput {
    state: PodcastState;
    title: string;
    timeMs: number;
    width: number;
    height: number;
    turnMedia?: Map<number, PodcastTurnMedia>;
}

function getThemeSpec(id: string): PodcastThemeSpec {
    return PODCAST_THEMES.find((t) => t.id === id) ?? PODCAST_THEMES[0];
}

export function resolveActiveTurnIndex(turns: PodcastTurn[], timeMs: number): number {
    if (!turns.length) {
        return -1;
    }
    const idx = turns.findIndex((t) => timeMs >= t.start_ms && timeMs <= t.end_ms);
    return idx;
}

export function resolveActiveTurn(turns: PodcastTurn[], timeMs: number): PodcastTurn | null {
    const idx = resolveActiveTurnIndex(turns, timeMs);
    return idx >= 0 ? turns[idx] : null;
}

function resolveHoldTurnIndex(turns: PodcastTurn[], timeMs: number): number {
    if (!turns.length) return -1;
    const active = resolveActiveTurnIndex(turns, timeMs);
    if (active >= 0) return active;
    for (let i = turns.length - 1; i >= 0; i--) {
        if (timeMs >= turns[i].start_ms) return i;
    }
    return 0;
}

function drawCoverMediaWithKenBurns(
    ctx: CanvasRenderingContext2D,
    media: PodcastTurnMedia,
    width: number,
    height: number,
    progress: number,
    cameraAngle: string,
    isStaticKeyframe: boolean,
): void {
    const srcW = Math.max(1, media.width);
    const srcH = Math.max(1, media.height);
    const baseScale = Math.max(width / srcW, height / srcH);

    let zoom = 1.0;
    let panX = 0;
    let panY = 0;

    if (isStaticKeyframe) {
        if (cameraAngle === 'mcu_host' || cameraAngle === 'ots_host') {
            zoom = 1.04 + progress * 0.08;
            panX = -width * 0.02 + progress * width * 0.03;
        } else if (cameraAngle === 'mcu_guest' || cameraAngle === 'ots_guest') {
            zoom = 1.04 + progress * 0.08;
            panX = width * 0.02 - progress * width * 0.03;
        } else {
            zoom = 1.0 + progress * 0.07;
            panY = -height * 0.015 * progress;
        }
    }

    const drawW = srcW * baseScale * zoom;
    const drawH = srcH * baseScale * zoom;
    const dx = (width - drawW) / 2 + panX;
    const dy = (height - drawH) / 2 + panY;

    ctx.drawImage(media.source, dx, dy, drawW, drawH);

    // Subtle bottom readability gradient for subtitles
    const vig = ctx.createLinearGradient(0, height * 0.62, 0, height);
    vig.addColorStop(0, 'rgba(2, 6, 23, 0)');
    vig.addColorStop(1, 'rgba(2, 6, 23, 0.72)');
    ctx.fillStyle = vig;
    ctx.fillRect(0, height * 0.62, width, height * 0.38);
}

function drawAcousticWall(ctx: CanvasRenderingContext2D, width: number, height: number, theme: PodcastThemeSpec): void {
    const grad = ctx.createLinearGradient(0, 0, 0, height);
    grad.addColorStop(0, theme.bgTop);
    grad.addColorStop(1, theme.bgBottom);
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, width, height);

    ctx.save();
    if (theme.id === 'islamic_majlis') {
        // Subtle pointed Islamic arch silhouette behind the studio
        ctx.strokeStyle = 'rgba(251, 191, 36, 0.16)';
        ctx.lineWidth = 3;
        const archW = width * 0.62;
        const archX = width / 2;
        const baseY = height * 0.72;
        ctx.beginPath();
        ctx.moveTo(archX - archW / 2, baseY);
        ctx.lineTo(archX - archW / 2, height * 0.28);
        ctx.quadraticCurveTo(archX - archW * 0.35, height * 0.08, archX, height * 0.06);
        ctx.quadraticCurveTo(archX + archW * 0.35, height * 0.08, archX + archW / 2, height * 0.28);
        ctx.lineTo(archX + archW / 2, baseY);
        ctx.stroke();
    } else if (theme.id === 'dark_neon') {
        // Glowing neon ring behind center
        ctx.strokeStyle = 'rgba(34, 211, 238, 0.22)';
        ctx.lineWidth = Math.max(4, width * 0.005);
        ctx.beginPath();
        ctx.arc(width / 2, height * 0.42, Math.min(width, height) * 0.28, 0, Math.PI * 2);
        ctx.stroke();

        ctx.strokeStyle = 'rgba(168, 85, 247, 0.22)';
        ctx.lineWidth = Math.max(3, width * 0.003);
        ctx.beginPath();
        ctx.arc(width / 2, height * 0.42, Math.min(width, height) * 0.33, 0, Math.PI * 2);
        ctx.stroke();
    } else {
        // Acoustic foam slat panels
        ctx.fillStyle = 'rgba(255, 255, 255, 0.03)';
        const slatCount = 14;
        const gap = width / slatCount;
        for (let i = 0; i < slatCount; i++) {
            ctx.fillRect(i * gap + gap * 0.2, height * 0.08, gap * 0.45, height * 0.65);
        }
    }
    ctx.restore();
}

function drawSpotlight(
    ctx: CanvasRenderingContext2D,
    x: number,
    yTop: number,
    yFloor: number,
    spread: number,
    color: string,
    intensity: number,
): void {
    if (intensity <= 0.01) return;
    ctx.save();
    const grad = ctx.createLinearGradient(x, yTop, x, yFloor);
    grad.addColorStop(0, `${color}${Math.round(intensity * 55).toString(16).padStart(2, '0')}`);
    grad.addColorStop(1, 'rgba(0, 0, 0, 0)');
    ctx.fillStyle = grad;
    ctx.beginPath();
    ctx.moveTo(x - spread * 0.16, yTop);
    ctx.lineTo(x + spread * 0.16, yTop);
    ctx.lineTo(x + spread, yFloor);
    ctx.lineTo(x - spread, yFloor);
    ctx.closePath();
    ctx.fill();
    ctx.restore();
}

function drawCharacter(
    ctx: CanvasRenderingContext2D,
    avatar: PodcastAvatarId,
    cx: number,
    cy: number,
    scale: number,
    facingRight: boolean,
    isSpeaking: boolean,
    emotion: string,
    timeSec: number,
    accentColor: string,
): void {
    ctx.save();
    const bob = isSpeaking ? Math.sin(timeSec * 8) * 3.5 : Math.sin(timeSec * 2.1 + (facingRight ? 0 : 1.7)) * 2;
    const activeScale = scale * (isSpeaking ? 1.04 : 0.96);
    ctx.translate(cx, cy + bob);
    ctx.scale(activeScale, activeScale);
    if (!isSpeaking) {
        ctx.globalAlpha = 0.84;
    }

    const nod = isSpeaking ? Math.sin(timeSec * 5.2) * 0.05 : Math.sin(timeSec * 1.4) * 0.015;
    const isRobot = avatar === 'robot_ai';
    const isChibi = avatar === 'chibi_host';
    const isHijab = avatar === 'wanita_hijab';
    const isPeci = avatar === 'pria_peci';
    const isFemale = avatar === 'wanita_hijab' || avatar === 'wanita_kasual';

    const skinColor = isRobot ? '#CBD5E1' : '#F6C6A5';
    const outfitColor =
        avatar === 'pria_kasual'
            ? '#3B82F6'
            : avatar === 'pria_peci'
              ? '#E2E8F0'
              : avatar === 'wanita_hijab'
                ? '#EC4899'
                : avatar === 'wanita_kasual'
                  ? '#8B5CF6'
                  : avatar === 'chibi_host'
                    ? '#F59E0B'
                    : '#475569';

    // Shoulders & Torso
    ctx.fillStyle = outfitColor;
    ctx.beginPath();
    ctx.roundRect(-64, 18, 128, 108, [34, 34, 10, 10]);
    ctx.fill();

    // Accent lapel / collar / lanyard stripe
    ctx.fillStyle = 'rgba(255, 255, 255, 0.16)';
    ctx.beginPath();
    ctx.roundRect(-18, 22, 36, 90, 8);
    ctx.fill();

    // Animated gesturing arm when speaking
    ctx.save();
    const handLift = isSpeaking ? Math.sin(timeSec * 6.5) * 14 : 0;
    const dir = facingRight ? 1 : -1;
    ctx.fillStyle = skinColor;
    ctx.beginPath();
    ctx.arc(dir * 52, 74 - handLift, 13, 0, Math.PI * 2);
    ctx.fill();
    ctx.restore();

    // Neck
    ctx.fillStyle = isRobot ? '#64748B' : '#E2AD8C';
    ctx.fillRect(-14, -4, 28, 30);

    // Head Group (rotates slightly with speech nod)
    ctx.save();
    ctx.rotate(nod * (facingRight ? 1 : -1));

    const headR = isChibi ? 54 : 46;
    const headY = isChibi ? -54 : -48;

    // Hijab outer wrap or Back hair for female casual
    if (isHijab) {
        ctx.fillStyle = '#F472B6';
        ctx.beginPath();
        ctx.arc(0, headY, headR + 12, 0, Math.PI * 2);
        ctx.fill();
        // Flowing shawl drape over shoulders
        ctx.beginPath();
        ctx.moveTo(-54, headY + 18);
        ctx.quadraticCurveTo(-56, 56, 0, 62);
        ctx.quadraticCurveTo(56, 56, 54, headY + 18);
        ctx.closePath();
        ctx.fill();
    } else if (avatar === 'wanita_kasual') {
        ctx.fillStyle = '#2A1B18';
        ctx.beginPath();
        ctx.roundRect(-headR - 8, headY - 8, (headR + 8) * 2, headR * 2 + 24, 34);
        ctx.fill();
    }

    // Face
    ctx.fillStyle = skinColor;
    if (isRobot) {
        ctx.beginPath();
        ctx.roundRect(-48, headY - 42, 96, 84, 24);
        ctx.fill();
        ctx.fillStyle = '#0F172A';
        ctx.beginPath();
        ctx.roundRect(-38, headY - 26, 76, 52, 14);
        ctx.fill();
    } else {
        ctx.beginPath();
        ctx.arc(0, headY, headR, 0, Math.PI * 2);
        ctx.fill();
    }

    // Hair / Peci / Antenna
    if (isPeci) {
        ctx.fillStyle = '#0F172A';
        ctx.beginPath();
        ctx.roundRect(-42, headY - headR - 12, 84, 34, [12, 12, 4, 4]);
        ctx.fill();
        ctx.fillStyle = '#FACC15';
        ctx.fillRect(-38, headY - headR + 16, 76, 3);
    } else if (isRobot) {
        ctx.strokeStyle = '#94A3B8';
        ctx.lineWidth = 4;
        ctx.beginPath();
        ctx.moveTo(0, headY - 42);
        ctx.lineTo(0, headY - 62);
        ctx.stroke();
        ctx.fillStyle = isSpeaking ? accentColor : '#64748B';
        ctx.beginPath();
        ctx.arc(0, headY - 65, 7, 0, Math.PI * 2);
        ctx.fill();
    } else if (!isHijab) {
        ctx.fillStyle = isChibi ? '#451A03' : '#1E1B18';
        ctx.beginPath();
        ctx.arc(0, headY - 8, headR + 2, Math.PI, Math.PI * 2);
        ctx.fill();
        // Stylish side swoop
        ctx.beginPath();
        ctx.moveTo(-headR, headY - 8);
        ctx.quadraticCurveTo(0, headY - 30, headR, headY - 8);
        ctx.closePath();
        ctx.fill();
    }

    // Studio Headphones (except peci / hijab where over-head band looks odd -> hijab gets sleek earcups/mic only)
    if (!isPeci && !isHijab && !isRobot) {
        ctx.strokeStyle = '#1E293B';
        ctx.lineWidth = 8;
        ctx.beginPath();
        ctx.arc(0, headY - 4, headR + 7, Math.PI * 1.06, Math.PI * 1.94);
        ctx.stroke();

        ctx.fillStyle = accentColor;
        ctx.beginPath();
        ctx.roundRect(-headR - 12, headY - 14, 14, 30, 6);
        ctx.roundRect(headR - 2, headY - 14, 14, 30, 6);
        ctx.fill();
    }

    // Eyes
    const eyeShiftX = facingRight ? 4 : -4;
    const blink = Math.sin(timeSec * 1.9 + (facingRight ? 0 : 2)) > 0.96;
    if (isRobot) {
        ctx.fillStyle = isSpeaking ? accentColor : '#38BDF8';
        ctx.beginPath();
        ctx.arc(-16 + eyeShiftX * 0.5, headY - 4, blink ? 2 : 7, 0, Math.PI * 2);
        ctx.arc(16 + eyeShiftX * 0.5, headY - 4, blink ? 2 : 7, 0, Math.PI * 2);
        ctx.fill();
    } else {
        ctx.fillStyle = '#1E293B';
        if (blink) {
            ctx.lineWidth = 3;
            ctx.strokeStyle = '#1E293B';
            ctx.beginPath();
            ctx.moveTo(-20 + eyeShiftX, headY - 4);
            ctx.lineTo(-10 + eyeShiftX, headY - 4);
            ctx.moveTo(10 + eyeShiftX, headY - 4);
            ctx.lineTo(20 + eyeShiftX, headY - 4);
            ctx.stroke();
        } else {
            ctx.beginPath();
            ctx.arc(-15 + eyeShiftX, headY - 5, isChibi ? 6.5 : 5, 0, Math.PI * 2);
            ctx.arc(15 + eyeShiftX, headY - 5, isChibi ? 6.5 : 5, 0, Math.PI * 2);
            ctx.fill();
            ctx.fillStyle = '#FFFFFF';
            ctx.beginPath();
            ctx.arc(-13 + eyeShiftX, headY - 7, 2, 0, Math.PI * 2);
            ctx.arc(17 + eyeShiftX, headY - 7, 2, 0, Math.PI * 2);
            ctx.fill();
        }

        // Eyebrows reactive to emotion
        ctx.strokeStyle = '#334155';
        ctx.lineWidth = 3;
        const browRaise = emotion === 'antusias' || emotion === 'kaget' ? -4 : emotion === 'serius' ? 2 : 0;
        ctx.beginPath();
        ctx.moveTo(-22 + eyeShiftX, headY - 16 + browRaise);
        ctx.lineTo(-8 + eyeShiftX, headY - 17);
        ctx.moveTo(8 + eyeShiftX, headY - 17);
        ctx.lineTo(22 + eyeShiftX, headY - 16 + browRaise);
        ctx.stroke();

        // Rosy cheeks for chibi / female
        if (isChibi || isFemale) {
            ctx.fillStyle = 'rgba(244, 63, 94, 0.22)';
            ctx.beginPath();
            ctx.ellipse(-24 + eyeShiftX, headY + 8, 7, 4, 0, 0, Math.PI * 2);
            ctx.ellipse(24 + eyeShiftX, headY + 8, 7, 4, 0, 0, Math.PI * 2);
            ctx.fill();
        }
    }

    // Mouth (Procedural Lip Sync!)
    const mouthY = headY + 18;
    const mouthX = eyeShiftX * 0.7;
    const openAmount = isSpeaking ? 3 + Math.abs(Math.sin(timeSec * 15)) * 10 : 0;
    if (isRobot) {
        ctx.fillStyle = isSpeaking ? accentColor : '#38BDF8';
        const bars = 5;
        for (let b = 0; b < bars; b++) {
            const h = isSpeaking ? 3 + Math.abs(Math.sin(timeSec * 14 + b * 1.1)) * 10 : 2;
            ctx.fillRect(mouthX - 18 + b * 8, mouthY - h / 2, 5, h);
        }
    } else if (openAmount > 1.5) {
        ctx.fillStyle = '#7F1D1D';
        ctx.beginPath();
        ctx.ellipse(mouthX, mouthY, 11, openAmount * 0.72, 0, 0, Math.PI * 2);
        ctx.fill();
        ctx.fillStyle = '#FFFFFF';
        ctx.fillRect(mouthX - 6, mouthY - openAmount * 0.55, 12, 3);
    } else {
        ctx.strokeStyle = '#7C2D12';
        ctx.lineWidth = 3;
        ctx.lineCap = 'round';
        ctx.beginPath();
        ctx.arc(mouthX, mouthY - 2, 10, 0.15 * Math.PI, 0.85 * Math.PI);
        ctx.stroke();
    }

    ctx.restore();
    ctx.restore();
}

function drawMicrophoneAndWave(
    ctx: CanvasRenderingContext2D,
    x: number,
    deskY: number,
    facingRight: boolean,
    isSpeaking: boolean,
    accentColor: string,
    timeSec: number,
    scale: number,
): void {
    ctx.save();
    const dir = facingRight ? 1 : -1;
    const micX = x + dir * 48 * scale;
    const micY = deskY - 46 * scale;

    // Boom stand
    ctx.strokeStyle = '#0F172A';
    ctx.lineWidth = 6 * scale;
    ctx.beginPath();
    ctx.moveTo(x + dir * 20 * scale, deskY + 4);
    ctx.lineTo(micX - dir * 10 * scale, micY + 18 * scale);
    ctx.lineTo(micX, micY);
    ctx.stroke();

    // Condenser mic capsule
    ctx.fillStyle = '#334155';
    ctx.beginPath();
    ctx.roundRect(micX - 10 * scale, micY - 18 * scale, 20 * scale, 30 * scale, 9 * scale);
    ctx.fill();
    ctx.fillStyle = isSpeaking ? accentColor : '#94A3B8';
    ctx.fillRect(micX - 7 * scale, micY - 12 * scale, 14 * scale, 4 * scale);

    // Animated sound wave bars beside active microphone
    const waveBars = 5;
    for (let i = 0; i < waveBars; i++) {
        const barH = isSpeaking
            ? (8 + Math.abs(Math.sin(timeSec * 16 + i * 0.9)) * 22) * scale
            : 4 * scale;
        ctx.fillStyle = isSpeaking ? accentColor : 'rgba(148, 163, 184, 0.35)';
        ctx.beginPath();
        ctx.roundRect(
            x - 16 * scale + i * 8 * scale,
            deskY - 14 * scale - barH,
            5 * scale,
            barH,
            3 * scale,
        );
        ctx.fill();
    }
    ctx.restore();
}

function drawNameplate(
    ctx: CanvasRenderingContext2D,
    x: number,
    y: number,
    name: string,
    roleLabel: string,
    isSpeaking: boolean,
    accentColor: string,
    scale: number,
): void {
    ctx.save();
    const pillW = 200 * scale;
    const pillH = 44 * scale;
    const bx = x - pillW / 2;
    const by = y;

    ctx.fillStyle = isSpeaking ? 'rgba(15, 23, 42, 0.95)' : 'rgba(15, 23, 42, 0.72)';
    ctx.strokeStyle = isSpeaking ? accentColor : 'rgba(148, 163, 184, 0.35)';
    ctx.lineWidth = isSpeaking ? 2.5 : 1.2;
    ctx.beginPath();
    ctx.roundRect(bx, by, pillW, pillH, 12 * scale);
    ctx.fill();
    ctx.stroke();

    // Status dot
    ctx.fillStyle = isSpeaking ? accentColor : '#64748B';
    ctx.beginPath();
    ctx.arc(bx + 18 * scale, by + pillH / 2, 5 * scale, 0, Math.PI * 2);
    ctx.fill();

    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.fillStyle = '#F8FAFC';
    ctx.font = `700 ${Math.round(14 * scale)}px "Plus Jakarta Sans", sans-serif`;
    ctx.fillText(name.slice(0, 18), bx + 32 * scale, by + pillH * 0.38);

    ctx.fillStyle = isSpeaking ? accentColor : '#94A3B8';
    ctx.font = `700 ${Math.round(10 * scale)}px "Plus Jakarta Sans", sans-serif`;
    ctx.fillText(isSpeaking ? `${roleLabel} • BICARA` : roleLabel, bx + 32 * scale, by + pillH * 0.74);

    ctx.restore();
}

export function drawPodcastFrame(ctx: CanvasRenderingContext2D, input: PodcastRenderFrameInput): void {
    const { state, title, timeMs, width, height, turnMedia } = input;
    const isPortrait = height > width;
    const timeSec = timeMs / 1000;
    const theme = getThemeSpec(state.backdrop_theme);

    const activeIdx = resolveActiveTurnIndex(state.turns, timeMs);
    const activeTurn = activeIdx >= 0 ? state.turns[activeIdx] : null;
    const holdIdx = resolveHoldTurnIndex(state.turns, timeMs);
    const holdMedia = holdIdx >= 0 && turnMedia ? turnMedia.get(holdIdx) : undefined;
    const useStoryboardMedia = state.visual_mode === 'storyboard' && Boolean(holdMedia);

    const activeSpeaker = activeTurn?.speaker ?? null;
    const hostSpeaking = activeSpeaker === 'host';
    const guestSpeaking = activeSpeaker === 'guest';
    const scale = isPortrait ? width / 720 : width / 1280;

    if (useStoryboardMedia && holdMedia) {
        ctx.fillStyle = '#020617';
        ctx.fillRect(0, 0, width, height);
        const holdTurn = state.turns[holdIdx];
        const turnDur = Math.max(400, (holdTurn?.end_ms || 2000) - (holdTurn?.start_ms || 0));
        const progress = Math.min(1, Math.max(0, (timeMs - (holdTurn?.start_ms || 0)) / turnDur));
        drawCoverMediaWithKenBurns(
            ctx,
            holdMedia,
            width,
            height,
            progress,
            holdTurn?.camera_angle || 'wide_two_shot',
            holdMedia.kind === 'image',
        );
    } else {
        // 1. Studio Wall & Theme Backdrop
        drawAcousticWall(ctx, width, height, theme);

        // Positions adapt smoothly for 16:9 vs 9:16
        const deskY = isPortrait ? height * 0.67 : height * 0.71;
        const hostX = isPortrait ? width * 0.28 : width * 0.31;
        const guestX = isPortrait ? width * 0.72 : width * 0.69;
        const charY = deskY - (isPortrait ? 52 : 66) * scale;
        const charScale = isPortrait ? 1.05 * scale : 1.38 * scale;

        // 2. Active Speaker Spotlights
        drawSpotlight(ctx, hostX, 0, deskY, (isPortrait ? 180 : 250) * scale, state.host_color || '#FACC15', hostSpeaking ? 1 : 0.25);
        drawSpotlight(ctx, guestX, 0, deskY, (isPortrait ? 180 : 250) * scale, state.guest_color || '#38BDF8', guestSpeaking ? 1 : 0.25);

        // 3. Two Characters
        drawCharacter(
            ctx,
            state.host_avatar || 'pria_kasual',
            hostX,
            charY,
            charScale,
            true,
            hostSpeaking,
            hostSpeaking ? activeTurn?.emotion || 'santai' : 'santai',
            timeSec,
            state.host_color || '#FACC15',
        );
        drawCharacter(
            ctx,
            state.guest_avatar || 'wanita_hijab',
            guestX,
            charY,
            charScale,
            false,
            guestSpeaking,
            guestSpeaking ? activeTurn?.emotion || 'santai' : 'santai',
            timeSec,
            state.guest_color || '#38BDF8',
        );

        // 4. Podcast Table Foreground
        ctx.fillStyle = theme.deskTop;
        ctx.fillRect(0, deskY, width, 16 * scale);
        ctx.fillStyle = theme.deskFront;
        ctx.fillRect(0, deskY + 16 * scale, width, height - deskY);

        // 5. Microphones & Soundwave Meters
        drawMicrophoneAndWave(ctx, hostX, deskY, true, hostSpeaking, state.host_color || '#FACC15', timeSec, scale);
        drawMicrophoneAndWave(ctx, guestX, deskY, false, guestSpeaking, state.guest_color || '#38BDF8', timeSec, scale);

        // 6. Nameplates on Desk
        drawNameplate(ctx, hostX, deskY + 24 * scale, state.host_name || 'Host', 'HOST', hostSpeaking, state.host_color || '#FACC15', scale);
        drawNameplate(ctx, guestX, deskY + 24 * scale, state.guest_name || 'Tamu', 'TAMU', guestSpeaking, state.guest_color || '#38BDF8', scale);
    }

    // 7. Top Episode Header Bar
    ctx.save();
    const padX = 24 * scale;
    const padY = (isPortrait ? 26 : 22) * scale;
    ctx.fillStyle = 'rgba(15, 23, 42, 0.72)';
    ctx.beginPath();
    ctx.roundRect(padX, padY, width - padX * 2, 42 * scale, 12 * scale);
    ctx.fill();

    ctx.fillStyle = '#EF4444';
    ctx.beginPath();
    ctx.arc(padX + 18 * scale, padY + 21 * scale, 5 * scale, 0, Math.PI * 2);
    ctx.fill();

    ctx.fillStyle = '#F8FAFC';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'middle';
    ctx.font = `700 ${Math.round(14 * scale)}px "Plus Jakarta Sans", sans-serif`;
    ctx.fillText(`PODCAST  •  ${title || 'Episode Baru'}`.slice(0, isPortrait ? 38 : 74), padX + 32 * scale, padY + 21 * scale);
    ctx.restore();

    // 8. Dialogue Subtitles (RTL Arabic + LTR ID/EN handled natively by subtitles.ts)
    if (state.show_subtitle && activeTurn) {
        const turnDur = Math.max(400, activeTurn.end_ms - activeTurn.start_ms);
        const maxChars = isPortrait ? 28 : 48;
        const chunks = splitIntoSubtitleChunks(activeTurn.text, turnDur, activeTurn.start_ms, maxChars, 2);
        const activeChunk = chunks.find((c) => timeMs >= c.startMs && timeMs <= c.endMs) ?? chunks[chunks.length - 1];

        if (activeChunk) {
            const speakerColor = activeTurn.speaker === 'guest' ? state.guest_color || '#38BDF8' : state.host_color || '#FACC15';
            const speakerName = activeTurn.speaker === 'guest' ? state.guest_name || 'Tamu' : state.host_name || 'Host';

            if (state.show_speaker_badge) {
                ctx.save();
                ctx.font = `800 ${Math.round(13 * scale)}px "Plus Jakarta Sans", sans-serif`;
                const badgeText = speakerName.toUpperCase();
                const bw = ctx.measureText(badgeText).width + 26 * scale;
                const bh = 24 * scale;
                const by = height - height * (isPortrait ? 0.21 : 0.22);
                ctx.fillStyle = speakerColor;
                ctx.beginPath();
                ctx.roundRect(width / 2 - bw / 2, by, bw, bh, 999);
                ctx.fill();
                ctx.fillStyle = '#0F172A';
                ctx.textAlign = 'center';
                ctx.textBaseline = 'middle';
                ctx.fillText(badgeText, width / 2, by + bh / 2);
                ctx.restore();
            }

            const subStyle: SubtitleCanvasStyle = {
                ...DEFAULT_SUBTITLE_STYLE,
                highlightWord: speakerColor,
                box: state.subtitle_box
                    ? { color: 'rgba(15, 23, 42, 0.78)', radius: 14, padding: 12 }
                    : null,
            };

            const progressRatio = (timeMs - activeChunk.startMs) / Math.max(1, activeChunk.endMs - activeChunk.startMs);
            drawSubtitle(ctx, width, height, activeChunk, subStyle, 'bottom', isPortrait ? 'medium' : 'large', progressRatio);
        }
    }
}
