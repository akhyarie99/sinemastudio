import {
    DEFAULT_STICKMAN_CONFIG,
    STICKMAN_THEME_PRESETS,
    type MotionActor,
    type MotionDrawFn,
    type MotionObject,
    type MotionPalette,
    type MotionPlanData,
    type MotionScene,
    type StickmanStyleConfig,
} from '@/render/motion/renderers/types';

export interface StickmanRenderInternalOptions {
    isPrehistoric?: boolean;
    defaultPalette?: MotionPalette;
}

interface ResolvedActorState {
    actor: MotionActor;
    dirSign: number; // +1 facing right, -1 facing left
}

function clamp(v: number, min: number, max: number): number {
    return Math.max(min, Math.min(max, v));
}

function easeOutCubic(x: number): number {
    const t = clamp(x, 0, 1);
    return 1 - Math.pow(1 - t, 3);
}

function hashString(input: string): number {
    let h = 2166136261;
    for (let i = 0; i < input.length; i++) {
        h ^= input.charCodeAt(i);
        h = Math.imul(h, 16777619);
    }
    return Math.abs(h);
}

function resolvePalette(
    plan: MotionPlanData,
    cfg: StickmanStyleConfig,
    opts?: StickmanRenderInternalOptions,
): MotionPalette {
    if (cfg.theme !== 'auto') {
        if (cfg.theme === 'custom') {
            return {
                bg: cfg.bgColor || '#FFF1D6',
                ink: cfg.inkColor || '#1B1B1B',
                accent: cfg.accentColor || '#F59E0B',
            };
        }
        const preset = STICKMAN_THEME_PRESETS[cfg.theme];
        return {
            bg: preset.bgColor,
            ink: preset.inkColor,
            accent: preset.accentColor,
        };
    }

    if (opts?.defaultPalette) {
        return opts.defaultPalette;
    }

    return {
        bg: plan.palette?.bg || '#FFF1D6',
        accent: plan.palette?.accent || '#F59E0B',
        ink: plan.palette?.ink || '#1B1B1B',
    };
}

function inferActionFromText(narration: string, sceneIdx: number, energy: StickmanStyleConfig['energy']): string {
    const lower = narration.toLowerCase();
    if (/lari|kejar|kabur|buru|cepat|tergesa/.test(lower)) {
        return 'berlari';
    }
    if (/jalan|jejak|telusur|langkah|pergi|mengembara|cari|susur/.test(lower)) {
        return 'berjalan';
    }
    if (/pikir|tanya|kenapa|mengapa|bingung|ingat|rencana|renung|solusi/.test(lower)) {
        return 'berpikir';
    }
    if (/tunjuk|lihat|fokus|arah|ini dia|tujuan|fakta|penting/.test(lower)) {
        return 'menunjuk';
    }
    if (/duduk|santai|diam|api unggun|istirahat|malam|tunggu/.test(lower)) {
        return 'duduk';
    }
    if (/halo|hai|selamat|teman|panggil|sambut|ajak/.test(lower)) {
        return 'melambai';
    }

    if (energy === 'energetic') {
        const list = ['berjalan', 'berlari', 'menunjuk', 'melambai', 'berjalan'];
        return list[sceneIdx % list.length];
    }
    if (energy === 'storyteller') {
        const list = ['menunjuk', 'berjalan', 'berpikir', 'melambai', 'berdiri'];
        return list[sceneIdx % list.length];
    }
    if (energy === 'comedy') {
        const list = ['melambai', 'berlari', 'berpikir', 'menunjuk', 'duduk'];
        return list[sceneIdx % list.length];
    }
    if (energy === 'calm') {
        const list = ['berdiri', 'duduk', 'berpikir', 'melambai'];
        return list[sceneIdx % list.length];
    }

    const cycle = ['berjalan', 'menunjuk', 'berpikir', 'berlari', 'melambai', 'duduk', 'berjalan'];
    return cycle[sceneIdx % cycle.length];
}

function inferExpressionFromText(narration: string, sceneIdx: number, energy: StickmanStyleConfig['energy']): string {
    const lower = narration.toLowerCase();
    if (/tidak ada rasa takut|berani|tekad|fokus|siap|kuat|waspada/.test(lower)) {
        return 'serius';
    }
    if (/kaget|tiba-tiba|ternyata|wow|kejutan|heboh|hampir/.test(lower)) {
        return 'kaget';
    }
    if (/senang|gembira|bahagia|tertawa|lucu|berhasil|sukses|hebat/.test(lower)) {
        return 'senang';
    }
    if (/marah|kesal|geram|murka|lawan|serang/.test(lower)) {
        return 'marah';
    }
    if (/bingung|aneh|kenapa|mengapa|ragu|\?/.test(lower)) {
        return 'bingung';
    }
    if (/sedih|gagal|takut|kecewa|menangis|sunyi/.test(lower)) {
        return 'sedih';
    }

    if (energy === 'comedy') {
        const list = ['kaget', 'senang', 'bingung', 'datar', 'marah'];
        return list[sceneIdx % list.length];
    }

    const cycle = ['serius', 'senang', 'bingung', 'kaget', 'datar'];
    return cycle[sceneIdx % cycle.length];
}

function inferPropsForScene(
    narration: string,
    preset: string,
    isPrehistoric: boolean,
    sceneIdx: number,
): string[] {
    const lower = narration.toLowerCase();
    if (isPrehistoric) {
        if (/api|bakar|malam|gelap|gua|obor/.test(lower) || preset === 'langit_malam') {
            return ['kulit_hewan', 'obor'];
        }
        if (/buru|mamut|tombak|hewan|jejak|bahaya|takut/.test(lower)) {
            return ['kulit_hewan', 'tombak'];
        }
        return sceneIdx % 2 === 0 ? ['kulit_hewan', 'tombak'] : ['kulit_hewan', 'obor'];
    }

    const props: string[] = [];
    if (/kerja|kantor|coding|laptop|deadline|nugas/.test(lower) || preset === 'kantor') {
        props.push('kacamata');
    }
    if (/kopi|pagi|ngantuk|santai/.test(lower)) {
        props.push('kopi');
    } else if (/uang|gaji|kaya|bisnis|modal|beli/.test(lower)) {
        props.push('uang');
    } else if (/bicara|podcast|presentasi|suara/.test(lower)) {
        props.push('mikrofon');
    } else if (/jalan|sekolah|kuliah|pergi|travel/.test(lower)) {
        props.push(sceneIdx % 2 === 0 ? 'topi_biru' : 'tas');
    } else if (/baca|belajar|buku|tips|rahasia/.test(lower) || preset === 'kelas') {
        props.push('buku');
    }
    return props;
}

function resolveActors(
    scene: MotionScene,
    plan: MotionPlanData,
    sceneIdx: number,
    cfg: StickmanStyleConfig,
    isPrehistoric: boolean,
): ResolvedActorState[] {
    const existing = scene.actors ?? [];
    const autoPopulate = cfg.effects?.autoPopulate !== false;

    const sceneList = plan.scenes ?? [];
    let monotonousActors = false;
    if (sceneList.length > 1) {
        let total = 0;
        let staticCount = 0;
        for (const s of sceneList) {
            for (const a of s.actors ?? []) {
                total++;
                if ((a.action === 'berdiri' || !a.action) && (a.expression === 'datar' || !a.expression)) {
                    staticCount++;
                }
            }
        }
        monotonousActors = total > 0 && staticCount / total >= 0.75;
    }

    let sourceActors: MotionActor[] = existing;
    if (existing.length === 0 && autoPopulate) {
        const anchors = [0.38, 0.62, 0.48, 0.35, 0.6];
        sourceActors = [
            {
                id: `auto_${scene.id}`,
                type: isPrehistoric ? 'stickman_prehistoric' : 'stickman',
                variant: isPrehistoric ? 'purba' : 'dewasa',
                pos: [anchors[sceneIdx % anchors.length], 0.77],
                scale: 1.08,
                expression: inferExpressionFromText(scene.narration, sceneIdx, cfg.energy),
                action: inferActionFromText(scene.narration, sceneIdx, cfg.energy),
                props: inferPropsForScene(scene.narration, scene.background?.preset ?? 'studio_minimal', isPrehistoric, sceneIdx),
            },
        ];

        // Add companion when narration references group/other character
        if (/kami|kita|mereka|teman|keluarga|suami|istri|pemburu|orang/.test(scene.narration.toLowerCase())) {
            sourceActors.push({
                id: `auto_companion_${scene.id}`,
                type: isPrehistoric ? 'stickman_prehistoric' : 'stickman',
                variant: isPrehistoric ? 'anak_purba' : 'anak',
                pos: [sceneIdx % 2 === 0 ? 0.72 : 0.26, 0.77],
                scale: 0.9,
                expression: 'senang',
                action: sceneIdx % 2 === 0 ? 'melambai' : 'berjalan',
                props: isPrehistoric ? ['kulit_hewan'] : ['topi_biru'],
            });
        }
    }

    return sourceActors.map((raw, aIdx) => {
        const shouldEnrich =
            autoPopulate &&
            (monotonousActors || (cfg.energy !== 'calm' && raw.action === 'berdiri' && raw.expression === 'datar' && sceneIdx > 0));

        const action = shouldEnrich
            ? inferActionFromText(scene.narration, sceneIdx + aIdx, cfg.energy)
            : raw.action || 'berdiri';
        const expression = shouldEnrich
            ? inferExpressionFromText(scene.narration, sceneIdx + aIdx, cfg.energy)
            : raw.expression || 'datar';
        const props =
            raw.props && raw.props.length > 0
                ? raw.props
                : autoPopulate
                  ? inferPropsForScene(scene.narration, scene.background?.preset ?? 'studio_minimal', isPrehistoric, sceneIdx + aIdx)
                  : [];

        const dirSign =
            cfg.direction === 'left_to_right'
                ? 1
                : cfg.direction === 'right_to_left'
                  ? -1
                  : cfg.direction === 'center'
                    ? aIdx % 2 === 0
                        ? 1
                        : -1
                    : (sceneIdx + aIdx) % 2 === 0
                      ? 1
                      : -1;

        return {
            actor: {
                ...raw,
                action,
                expression,
                props,
            },
            dirSign,
        };
    });
}

function resolveSceneObjects(
    scene: MotionScene,
    sceneIdx: number,
    isPrehistoric: boolean,
    autoPopulate: boolean,
): MotionObject[] {
    const existing = scene.objects ?? [];
    if (existing.length > 0 || !autoPopulate) {
        return existing;
    }

    const lower = scene.narration.toLowerCase();
    const out: MotionObject[] = [];
    if (isPrehistoric) {
        if (/mamut|gajah|raksasa|hewan|buru/.test(lower)) {
            out.push({ type: 'mamut', pos: [0.76, 0.76] });
        }
        if (/jejak|tanah|berbatu|langkah|telusur/.test(lower)) {
            out.push({ type: 'jejak', pos: [0.65, 0.78] });
        }
        if (/api|malam|hangat|gua|masak/.test(lower) || sceneIdx % 3 === 0) {
            out.push({ type: 'api_unggun', pos: [0.22, 0.77] });
        }
        if (out.length === 0) {
            const fallbackTypes: Array<{ type: string; pos: [number, number] }> = [
                { type: 'batu', pos: [0.8, 0.77] },
                { type: 'pohon', pos: [0.16, 0.77] },
                { type: 'jejak', pos: [0.72, 0.78] },
                { type: 'mamut', pos: [0.78, 0.76] },
            ];
            out.push(fallbackTypes[sceneIdx % fallbackTypes.length]);
        }
        return out;
    }

    if (/ide|solusi|kreatif|paham|aha|kunci/.test(lower)) {
        out.push({ type: 'lampu_ide', pos: [0.78, 0.34] });
    } else if (/waktu|jam|deadline|telat|menunda/.test(lower)) {
        out.push({ type: 'jam', pos: [0.8, 0.34] });
    } else if (/uang|nabung|investasi|kaya|biaya|harga/.test(lower)) {
        out.push({ type: 'uang', pos: [0.78, 0.77] });
    } else if (/grafik|naik|turun|target|data|hasil/.test(lower)) {
        out.push({ type: 'grafik', pos: [0.78, 0.76] });
    } else if (scene.background?.preset === 'taman' || scene.background?.preset === 'hutan') {
        out.push({ type: 'pohon', pos: [0.82, 0.77] });
    } else if (scene.background?.preset === 'kantor') {
        out.push({ type: 'meja', pos: [0.75, 0.77] });
    }

    return out;
}

function drawEllipsePath(ctx: CanvasRenderingContext2D, cx: number, cy: number, rx: number, ry: number): void {
    ctx.save();
    ctx.translate(cx, cy);
    ctx.scale(1, Math.max(0.05, ry / Math.max(1, rx)));
    ctx.beginPath();
    ctx.arc(0, 0, Math.max(1, rx), 0, Math.PI * 2);
    ctx.restore();
}

function drawQuad(
    ctx: CanvasRenderingContext2D,
    cpx: number,
    cpy: number,
    x: number,
    y: number,
): void {
    if (typeof ctx.quadraticCurveTo === 'function') {
        ctx.quadraticCurveTo(cpx, cpy, x, y);
    } else {
        ctx.lineTo(x, y);
    }
}

function drawBackdrop(
    ctx: CanvasRenderingContext2D,
    preset: string,
    variant: number,
    palette: MotionPalette,
    t: number,
    floorY: number,
    isPrehistoric: boolean,
    scrollX: number,
    w: number,
    h: number,
): void {
    const skyGrad = ctx.createLinearGradient(0, 0, 0, floorY);
    if (preset === 'langit_malam') {
        skyGrad.addColorStop(0, '#070B1A');
        skyGrad.addColorStop(1, '#1E293B');
    } else if (isPrehistoric || preset === 'gua_purba') {
        if (variant === 2) {
            skyGrad.addColorStop(0, '#FDBA74');
            skyGrad.addColorStop(0.55, '#FDE68A');
            skyGrad.addColorStop(1, palette.bg);
        } else if (variant === 3) {
            skyGrad.addColorStop(0, '#78350F');
            skyGrad.addColorStop(0.45, '#B45309');
            skyGrad.addColorStop(1, '#E7D3B0');
        } else {
            skyGrad.addColorStop(0, '#F3E1C0');
            skyGrad.addColorStop(1, palette.bg);
        }
    } else if (preset === 'hutan' || preset === 'taman') {
        skyGrad.addColorStop(0, variant === 2 ? '#BAE6FD' : '#E0F2FE');
        skyGrad.addColorStop(1, palette.bg);
    } else if (preset === 'papan_tulis') {
        skyGrad.addColorStop(0, '#0F3D2E');
        skyGrad.addColorStop(1, '#14532D');
    } else {
        skyGrad.addColorStop(0, palette.bg);
        skyGrad.addColorStop(1, '#FFFFFF');
    }
    ctx.fillStyle = skyGrad;
    ctx.fillRect(0, 0, w, h);

    const pScroll = scrollX * 0.35;

    ctx.save();
    if (preset === 'langit_malam') {
        // Stars & Moon
        for (let i = 0; i < 24; i++) {
            const sx = ((i * 97 + hashString(`st${i}`)) % 100) * 0.01 * w;
            const sy = ((i * 53 + 11) % 58) * 0.01 * floorY;
            const twinkle = 0.35 + 0.65 * Math.abs(Math.sin(t * 2.2 + i * 1.1));
            ctx.fillStyle = `rgba(248, 250, 252, ${twinkle.toFixed(2)})`;
            ctx.beginPath();
            ctx.arc(sx, sy, (i % 3) + 1.2, 0, Math.PI * 2);
            ctx.fill();
        }
        ctx.fillStyle = '#FEF08A';
        ctx.beginPath();
        ctx.arc(w * 0.78, h * 0.19, Math.min(w, h) * 0.065, 0, Math.PI * 2);
        ctx.fill();
        // Distant hills
        ctx.fillStyle = '#0F172A';
        ctx.beginPath();
        ctx.moveTo(0, floorY);
        ctx.lineTo(0, floorY - h * 0.14);
        drawQuad(ctx, w * 0.32, floorY - h * 0.24, w * 0.6, floorY - h * 0.1);
        drawQuad(ctx, w * 0.85, floorY - h * 0.22, w, floorY - h * 0.12);
        ctx.lineTo(w, floorY);
        ctx.fill();
    } else if (preset === 'gua_purba' || (isPrehistoric && preset === 'studio_minimal')) {
        // Distant prehistoric mesa / mountain silhouettes
        ctx.fillStyle = 'rgba(120, 53, 15, 0.16)';
        ctx.beginPath();
        ctx.moveTo(-w * 0.1, floorY);
        ctx.lineTo(w * 0.18 + pScroll * 0.4, floorY - h * 0.18);
        ctx.lineTo(w * 0.46 + pScroll * 0.4, floorY - h * 0.06);
        ctx.lineTo(w * 0.76 + pScroll * 0.4, floorY - h * 0.22);
        ctx.lineTo(w * 1.1, floorY);
        ctx.fill();

        // Warm sun / cave skylight
        ctx.fillStyle = variant === 3 ? 'rgba(251, 146, 60, 0.28)' : 'rgba(245, 158, 11, 0.24)';
        ctx.beginPath();
        ctx.arc(w * (variant === 2 ? 0.26 : 0.74), h * 0.23, Math.min(w, h) * 0.09, 0, Math.PI * 2);
        ctx.fill();

        // Cave stone walls & hanging stalactites (varies by variant)
        ctx.fillStyle = '#5C2D12';
        ctx.globalAlpha = 0.28;
        if (variant === 1 || variant === 3) {
            // Right cave rock wall + petroglyphs
            ctx.beginPath();
            ctx.moveTo(w, 0);
            ctx.lineTo(w * 0.72, 0);
            ctx.lineTo(w * 0.82, h * 0.26);
            ctx.lineTo(w * 0.88, h * 0.56);
            ctx.lineTo(w * 0.78, floorY);
            ctx.lineTo(w, floorY);
            ctx.fill();
        }
        // Overhead stalactites
        for (let i = 0; i < 5; i++) {
            const sx = w * (0.12 + i * 0.2) + pScroll * 0.2;
            const sh = h * (0.04 + ((i + variant) % 3) * 0.025);
            ctx.beginPath();
            ctx.moveTo(sx - w * 0.05, 0);
            ctx.lineTo(sx, sh);
            ctx.lineTo(sx + w * 0.05, 0);
            ctx.fill();
        }

        // Cave wall petroglyph chalk-ochre doodles
        ctx.globalAlpha = 0.24;
        ctx.strokeStyle = '#7C2D12';
        ctx.lineWidth = Math.max(2, w * 0.004);
        const gx = w * (variant === 2 ? 0.78 : 0.24);
        const gy = h * 0.34;
        // Spiral sun petroglyph
        ctx.beginPath();
        ctx.arc(gx, gy, w * 0.032, 0, Math.PI * 1.85);
        ctx.stroke();
        // Tiny ancient animal symbol
        ctx.beginPath();
        ctx.moveTo(gx - w * 0.04, gy + h * 0.05);
        ctx.lineTo(gx + w * 0.03, gy + h * 0.05);
        ctx.moveTo(gx - w * 0.03, gy + h * 0.05);
        ctx.lineTo(gx - w * 0.035, gy + h * 0.075);
        ctx.moveTo(gx + w * 0.02, gy + h * 0.05);
        ctx.lineTo(gx + w * 0.025, gy + h * 0.075);
        ctx.stroke();
    } else if (preset === 'hutan') {
        // Sun rays
        ctx.fillStyle = 'rgba(253, 224, 71, 0.22)';
        ctx.beginPath();
        ctx.moveTo(w * 0.15, 0);
        ctx.lineTo(w * 0.38, 0);
        ctx.lineTo(w * 0.68, floorY);
        ctx.lineTo(w * 0.25, floorY);
        ctx.fill();

        // Multi-depth trees swaying in wind
        const treePositions = variant === 2 ? [0.08, 0.28, 0.68, 0.9] : [0.12, 0.38, 0.78, 0.92];
        treePositions.forEach((px, idx) => {
            const tx = px * w + pScroll * (idx % 2 === 0 ? 0.7 : 0.4);
            const trunkH = h * (0.22 + (idx % 2) * 0.08);
            const sway = Math.sin(t * 1.5 + idx) * w * 0.008;
            ctx.fillStyle = isPrehistoric ? 'rgba(92, 45, 18, 0.45)' : 'rgba(120, 53, 15, 0.4)';
            ctx.fillRect(tx - w * 0.015, floorY - trunkH, w * 0.03, trunkH);

            ctx.fillStyle = isPrehistoric
                ? idx % 2 === 0
                    ? 'rgba(101, 163, 13, 0.38)'
                    : 'rgba(21, 128, 61, 0.34)'
                : 'rgba(34, 197, 94, 0.34)';
            ctx.beginPath();
            ctx.arc(tx + sway, floorY - trunkH, w * 0.095, 0, Math.PI * 2);
            ctx.arc(tx - w * 0.05 + sway, floorY - trunkH + h * 0.03, w * 0.07, 0, Math.PI * 2);
            ctx.arc(tx + w * 0.05 + sway, floorY - trunkH + h * 0.03, w * 0.07, 0, Math.PI * 2);
            ctx.fill();
        });
    } else if (preset === 'taman') {
        // Rolling hills + drifting clouds
        ctx.fillStyle = 'rgba(255, 255, 255, 0.85)';
        for (let c = 0; c < 2; c++) {
            const cx = ((w * (0.25 + c * 0.45) + t * 14) % (w * 1.2)) - w * 0.1;
            const cy = h * (0.16 + c * 0.07);
            ctx.beginPath();
            ctx.arc(cx, cy, w * 0.055, 0, Math.PI * 2);
            ctx.arc(cx + w * 0.05, cy - h * 0.01, w * 0.065, 0, Math.PI * 2);
            ctx.arc(cx + w * 0.1, cy, w * 0.05, 0, Math.PI * 2);
            ctx.fill();
        }
        ctx.fillStyle = 'rgba(134, 239, 172, 0.55)';
        ctx.beginPath();
        ctx.moveTo(0, floorY);
        drawQuad(ctx, w * 0.35, floorY - h * 0.13, w * 0.7, floorY);
        drawQuad(ctx, w * 0.85, floorY - h * 0.09, w, floorY);
        ctx.fill();
        // Sun
        ctx.fillStyle = 'rgba(250, 204, 21, 0.75)';
        ctx.beginPath();
        ctx.arc(w * 0.82, h * 0.18, Math.min(w, h) * 0.06, 0, Math.PI * 2);
        ctx.fill();
    } else if (preset === 'jalan_kota') {
        // City skyline silhouettes
        const bHeights = [0.28, 0.36, 0.22, 0.4, 0.3, 0.25];
        const bw = w / bHeights.length;
        bHeights.forEach((bh, idx) => {
            const bx = idx * bw + pScroll * 0.5;
            const by = floorY - h * bh;
            ctx.fillStyle = 'rgba(100, 116, 139, 0.24)';
            ctx.fillRect(bx + 2, by, bw - 4, h * bh);
            ctx.fillStyle = 'rgba(253, 224, 71, 0.38)';
            for (let wy = by + 12; wy < floorY - 18; wy += 24) {
                for (let wx = bx + 8; wx < bx + bw - 14; wx += 18) {
                    ctx.fillRect(wx, wy, 8, 11);
                }
            }
        });
    } else if (preset === 'ruang_tamu') {
        // Window + framed picture + sofa outline
        ctx.strokeStyle = palette.ink;
        ctx.globalAlpha = 0.22;
        ctx.lineWidth = 2.5;
        ctx.fillStyle = '#BAE6FD';
        ctx.fillRect(w * 0.1, h * 0.2, w * 0.24, h * 0.18);
        ctx.strokeRect(w * 0.1, h * 0.2, w * 0.24, h * 0.18);
        ctx.beginPath();
        ctx.moveTo(w * 0.22, h * 0.2);
        ctx.lineTo(w * 0.22, h * 0.38);
        ctx.moveTo(w * 0.1, h * 0.29);
        ctx.lineTo(w * 0.34, h * 0.29);
        ctx.stroke();

        // Cozy sofa silhouette on right
        ctx.fillStyle = palette.accent;
        ctx.beginPath();
        ctx.roundRect(w * 0.58, floorY - h * 0.11, w * 0.32, h * 0.11, 10);
        ctx.fill();
        ctx.stroke();
    } else if (preset === 'kantor') {
        // Office window + chart frame on wall
        ctx.globalAlpha = 0.24;
        ctx.strokeStyle = palette.ink;
        ctx.lineWidth = 2.5;
        ctx.fillStyle = '#E0F2FE';
        ctx.fillRect(w * 0.62, h * 0.18, w * 0.28, h * 0.22);
        ctx.strokeRect(w * 0.62, h * 0.18, w * 0.28, h * 0.22);

        // Presentation board
        ctx.fillStyle = '#FFFFFF';
        ctx.fillRect(w * 0.1, h * 0.22, w * 0.28, h * 0.16);
        ctx.strokeRect(w * 0.1, h * 0.22, w * 0.28, h * 0.16);
        ctx.strokeStyle = palette.accent;
        ctx.beginPath();
        ctx.moveTo(w * 0.13, h * 0.34);
        ctx.lineTo(w * 0.19, h * 0.3);
        ctx.lineTo(w * 0.25, h * 0.32);
        ctx.lineTo(w * 0.34, h * 0.25);
        ctx.stroke();
    } else if (preset === 'kelas' || preset === 'papan_tulis') {
        const isDarkBoard = preset === 'papan_tulis';
        ctx.fillStyle = isDarkBoard ? 'rgba(255,255,255,0.08)' : '#14532D';
        ctx.strokeStyle = '#92400E';
        ctx.lineWidth = 5;
        ctx.fillRect(w * 0.1, h * 0.18, w * 0.8, h * 0.26);
        ctx.strokeRect(w * 0.1, h * 0.18, w * 0.8, h * 0.26);
        // Chalk doodles
        ctx.strokeStyle = 'rgba(255,255,255,0.45)';
        ctx.lineWidth = 2;
        ctx.beginPath();
        ctx.moveTo(w * 0.16, h * 0.28);
        ctx.lineTo(w * 0.42, h * 0.28);
        ctx.moveTo(w * 0.16, h * 0.34);
        ctx.lineTo(w * 0.35, h * 0.34);
        ctx.arc(w * 0.72, h * 0.31, Math.min(w, h) * 0.05, 0, Math.PI * 2);
        ctx.stroke();
    } else if (preset === 'peta_perkamen') {
        ctx.globalAlpha = 0.26;
        ctx.strokeStyle = '#78350F';
        ctx.lineWidth = 2;
        // Dashed dotted map route
        ctx.beginPath();
        ctx.moveTo(w * 0.14, h * 0.56);
        drawQuad(ctx, w * 0.45, h * 0.34, w * 0.84, h * 0.46);
        ctx.stroke();
        // Compass rose
        const rx = w * 0.82;
        const ry = h * 0.24;
        const rr = Math.min(w, h) * 0.05;
        ctx.beginPath();
        ctx.arc(rx, ry, rr, 0, Math.PI * 2);
        ctx.moveTo(rx, ry - rr * 1.2);
        ctx.lineTo(rx, ry + rr * 1.2);
        ctx.moveTo(rx - rr * 1.2, ry);
        ctx.lineTo(rx + rr * 1.2, ry);
        ctx.stroke();
    } else {
        // Studio minimal: subtle radial spotlight + halftone accents
        const spot = ctx.createRadialGradient(w * 0.5, floorY * 0.65, 10, w * 0.5, floorY * 0.65, Math.max(w, h) * 0.55);
        spot.addColorStop(0, 'rgba(255,255,255,0.55)');
        spot.addColorStop(1, 'rgba(255,255,255,0)');
        ctx.fillStyle = spot;
        ctx.fillRect(0, 0, w, floorY);
    }
    ctx.restore();

    // Ground strip & pebbles/scroll texture
    ctx.save();
    ctx.fillStyle = isPrehistoric
        ? 'rgba(146, 64, 14, 0.16)'
        : preset === 'langit_malam'
          ? 'rgba(15, 23, 42, 0.55)'
          : 'rgba(0, 0, 0, 0.05)';
    ctx.fillRect(0, floorY, w, h - floorY);

    ctx.strokeStyle = preset === 'langit_malam' || preset === 'papan_tulis' ? 'rgba(248,250,252,0.75)' : palette.ink;
    ctx.lineWidth = Math.max(2.5, w * 0.0045);
    ctx.beginPath();
    ctx.moveTo(0, floorY);
    ctx.lineTo(w, floorY);
    ctx.stroke();

    // Ground rocks / dashes scrolling for motion feedback
    ctx.fillStyle = ctx.strokeStyle;
    ctx.globalAlpha = 0.25;
    for (let i = 0; i < 9; i++) {
        const gx = (((i * w * 0.16 + scrollX) % (w * 1.2)) + w * 1.2) % (w * 1.2) - w * 0.1;
        const gy = floorY + h * (0.025 + (i % 3) * 0.015);
        ctx.beginPath();
        ctx.roundRect(gx, gy, w * 0.035, Math.max(3, h * 0.006), 3);
        ctx.fill();
    }
    ctx.restore();
}

function drawCampfire(
    ctx: CanvasRenderingContext2D,
    x: number,
    y: number,
    s: number,
    t: number,
    ink: string,
): void {
    const flicker = 1 + Math.sin(t * 15) * 0.14;
    const sway = Math.cos(t * 11) * s * 0.1;
    ctx.save();

    // Warm campfire halo
    const glow = ctx.createRadialGradient(x, y - s * 0.45, 2, x, y - s * 0.45, s * 2.1);
    glow.addColorStop(0, 'rgba(251, 146, 60, 0.35)');
    glow.addColorStop(1, 'rgba(251, 146, 60, 0)');
    ctx.fillStyle = glow;
    ctx.beginPath();
    ctx.arc(x, y - s * 0.45, s * 2.1, 0, Math.PI * 2);
    ctx.fill();

    // Crossed logs
    ctx.strokeStyle = '#5C2D12';
    ctx.lineWidth = Math.max(4, s * 0.22);
    ctx.lineCap = 'round';
    ctx.beginPath();
    ctx.moveTo(x - s * 0.7, y + s * 0.04);
    ctx.lineTo(x + s * 0.65, y - s * 0.18);
    ctx.moveTo(x + s * 0.7, y + s * 0.04);
    ctx.lineTo(x - s * 0.65, y - s * 0.18);
    ctx.stroke();

    // Stones ring
    ctx.fillStyle = '#78716C';
    ctx.strokeStyle = ink;
    ctx.lineWidth = 2;
    for (let i = -2; i <= 2; i++) {
        ctx.beginPath();
        ctx.arc(x + i * s * 0.28, y + s * 0.05, s * 0.14, 0, Math.PI * 2);
        ctx.fill();
        ctx.stroke();
    }

    // Outer & inner flames
    ctx.fillStyle = '#EA580C';
    ctx.beginPath();
    ctx.moveTo(x - s * 0.55, y - s * 0.08);
    drawQuad(ctx, x - s * 0.45, y - s * 0.9 * flicker, x + sway, y - s * 1.45 * flicker);
    drawQuad(ctx, x + s * 0.45, y - s * 0.9 * flicker, x + s * 0.55, y - s * 0.08);
    ctx.fill();

    ctx.fillStyle = '#FACC15';
    ctx.beginPath();
    ctx.moveTo(x - s * 0.3, y - s * 0.08);
    drawQuad(ctx, x - s * 0.18, y - s * 0.55 * flicker, x - sway * 0.5, y - s * 0.92 * flicker);
    drawQuad(ctx, x + s * 0.18, y - s * 0.55 * flicker, x + s * 0.3, y - s * 0.08);
    ctx.fill();

    // Rising spark
    const spY = y - s * (0.9 + ((t * 1.4) % 1) * 1.2);
    ctx.fillStyle = '#FEF08A';
    ctx.beginPath();
    ctx.arc(x + Math.sin(t * 7) * s * 0.28, spY, Math.max(2, s * 0.07), 0, Math.PI * 2);
    ctx.fill();

    ctx.restore();
}

function drawMammoth(
    ctx: CanvasRenderingContext2D,
    x: number,
    y: number,
    s: number,
    t: number,
    ink: string,
): void {
    const walkBob = Math.abs(Math.sin(t * 3.2)) * s * 0.08;
    const trunkWave = Math.sin(t * 2.8) * s * 0.14;
    ctx.save();
    ctx.translate(x, y - walkBob);
    ctx.strokeStyle = ink;
    ctx.lineWidth = Math.max(2.5, s * 0.08);
    ctx.lineJoin = 'round';
    ctx.lineCap = 'round';

    // Thick legs
    ctx.fillStyle = '#78350F';
    for (const lx of [-s * 0.65, -s * 0.25, s * 0.25, s * 0.62]) {
        ctx.fillRect(lx - s * 0.12, -s * 0.65, s * 0.24, s * 0.65);
        ctx.strokeRect(lx - s * 0.12, -s * 0.65, s * 0.24, s * 0.65);
    }

    // Shaggy wool body + head hump
    ctx.fillStyle = '#92400E';
    ctx.beginPath();
    ctx.arc(0, -s * 1.05, s * 0.9, 0, Math.PI * 2);
    ctx.arc(-s * 0.72, -s * 1.28, s * 0.6, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();

    // Trunk
    ctx.strokeStyle = '#78350F';
    ctx.lineWidth = Math.max(5, s * 0.22);
    ctx.beginPath();
    ctx.moveTo(-s * 1.15, -s * 1.1);
    drawQuad(ctx, -s * 1.55, -s * 0.8 + trunkWave, -s * 1.4, -s * 0.45 + trunkWave);
    ctx.stroke();

    // Ivory tusk
    ctx.strokeStyle = '#FEF3C7';
    ctx.lineWidth = Math.max(3, s * 0.13);
    ctx.beginPath();
    ctx.moveTo(-s * 1.08, -s * 0.95);
    drawQuad(ctx, -s * 1.65, -s * 0.75, -s * 1.55, -s * 1.32);
    ctx.stroke();

    // Eye
    ctx.fillStyle = '#FFFFFF';
    ctx.beginPath();
    ctx.arc(-s * 0.9, -s * 1.32, Math.max(2.5, s * 0.1), 0, Math.PI * 2);
    ctx.fill();
    ctx.fillStyle = ink;
    ctx.beginPath();
    ctx.arc(-s * 0.92, -s * 1.32, Math.max(1.5, s * 0.05), 0, Math.PI * 2);
    ctx.fill();

    ctx.restore();
}

function drawSceneObject(
    ctx: CanvasRenderingContext2D,
    obj: MotionObject,
    t: number,
    floorY: number,
    palette: MotionPalette,
    isPrehistoric: boolean,
    w: number,
    h: number,
): void {
    const type = (obj.type || 'ikon').toLowerCase();
    const ox = clamp(obj.pos[0] ?? 0.25, 0.08, 0.92) * w;
    const rawY = clamp(obj.pos[1] ?? 0.77, 0.18, 0.82) * h;
    const isGroundObj = /api|unggun|mamut|batu|pohon|meja|kursi|jejak|uang|grafik|gua/.test(type);
    const oy = isGroundObj ? Math.min(rawY, floorY) : Math.min(rawY, floorY - h * 0.12);
    const s = Math.min(w, h) * (h > w ? 0.072 : 0.058);
    const ink = palette.ink;
    const accent = palette.accent;

    if (type.includes('api') || type.includes('unggun')) {
        drawCampfire(ctx, ox, oy, s * 0.95, t, ink);
        return;
    }

    if (type.includes('mamut')) {
        drawMammoth(ctx, ox, oy, s * 1.05, t, ink);
        return;
    }

    if (type.includes('jejak')) {
        ctx.save();
        ctx.fillStyle = ink;
        ctx.globalAlpha = 0.55;
        for (let i = 0; i < 4; i++) {
            const fx = ox - s * 1.4 + i * s * 0.85;
            const fy = oy - (i % 2 === 0 ? s * 0.05 : -s * 0.12);
            drawEllipsePath(ctx, fx, fy, s * 0.22, s * 0.11);
            ctx.fill();
        }
        ctx.restore();
        return;
    }

    if (type.includes('batu') || type.includes('gua')) {
        ctx.save();
        ctx.fillStyle = '#A8A29E';
        ctx.strokeStyle = ink;
        ctx.lineWidth = 2.5;
        ctx.beginPath();
        ctx.arc(ox, oy - s * 0.25, s * 0.7, Math.PI, 0);
        ctx.lineTo(ox + s * 0.75, oy);
        ctx.lineTo(ox - s * 0.75, oy);
        ctx.fill();
        ctx.stroke();

        ctx.fillStyle = '#78716C';
        ctx.beginPath();
        ctx.arc(ox + s * 0.55, oy - s * 0.15, s * 0.42, Math.PI, 0);
        ctx.fill();
        ctx.stroke();
        ctx.restore();
        return;
    }

    if (type.includes('pohon')) {
        const sway = Math.sin(t * 2 + ox * 0.01) * s * 0.12;
        ctx.save();
        ctx.fillStyle = isPrehistoric ? '#78350F' : '#92400E';
        ctx.strokeStyle = ink;
        ctx.lineWidth = 2.5;
        ctx.fillRect(ox - s * 0.18, oy - s * 1.6, s * 0.36, s * 1.6);
        ctx.strokeRect(ox - s * 0.18, oy - s * 1.6, s * 0.36, s * 1.6);
        ctx.fillStyle = isPrehistoric ? '#65A30D' : '#22C55E';
        ctx.beginPath();
        ctx.arc(ox + sway, oy - s * 2.0, s * 0.9, 0, Math.PI * 2);
        ctx.fill();
        ctx.stroke();
        ctx.restore();
        return;
    }

    if (type.includes('lampu') || type.includes('ide')) {
        const pulse = 1 + Math.sin(t * 6) * 0.1;
        ctx.save();
        ctx.translate(ox, oy);
        ctx.fillStyle = '#FACC15';
        ctx.strokeStyle = ink;
        ctx.lineWidth = 2.5;
        ctx.beginPath();
        ctx.arc(0, -s * 0.35, s * 0.55 * pulse, 0, Math.PI * 2);
        ctx.fill();
        ctx.stroke();
        ctx.fillStyle = '#94A3B8';
        ctx.fillRect(-s * 0.24, s * 0.15, s * 0.48, s * 0.3);
        // Rays
        ctx.strokeStyle = '#F59E0B';
        for (let a = 0; a < 6; a++) {
            const ang = (a * Math.PI) / 3 + t * 0.5;
            ctx.beginPath();
            ctx.moveTo(Math.cos(ang) * s * 0.72, -s * 0.35 + Math.sin(ang) * s * 0.72);
            ctx.lineTo(Math.cos(ang) * s * 1.05, -s * 0.35 + Math.sin(ang) * s * 1.05);
            ctx.stroke();
        }
        ctx.restore();
        return;
    }

    if (type.includes('jam')) {
        ctx.save();
        ctx.translate(ox, oy);
        ctx.fillStyle = '#FFFFFF';
        ctx.strokeStyle = ink;
        ctx.lineWidth = 3;
        ctx.beginPath();
        ctx.arc(0, 0, s * 0.72, 0, Math.PI * 2);
        ctx.fill();
        ctx.stroke();
        // Hands
        ctx.beginPath();
        ctx.moveTo(0, 0);
        ctx.lineTo(Math.cos(t * 4) * s * 0.48, Math.sin(t * 4) * s * 0.48);
        ctx.moveTo(0, 0);
        ctx.lineTo(Math.cos(t * 0.5) * s * 0.34, Math.sin(t * 0.5) * s * 0.34);
        ctx.stroke();
        ctx.restore();
        return;
    }

    if (type.includes('uang') || type.includes('grafik')) {
        ctx.save();
        ctx.strokeStyle = ink;
        ctx.lineWidth = 2.5;
        const bars = [0.55, 0.95, 1.35];
        bars.forEach((bh, i) => {
            const animH = s * bh * (0.85 + 0.15 * Math.sin(t * 3 + i));
            ctx.fillStyle = i === 2 ? accent : '#10B981';
            ctx.fillRect(ox - s * 0.9 + i * s * 0.65, oy - animH, s * 0.48, animH);
            ctx.strokeRect(ox - s * 0.9 + i * s * 0.65, oy - animH, s * 0.48, animH);
        });
        ctx.restore();
        return;
    }

    if (type.includes('meja') || type.includes('laptop')) {
        ctx.save();
        ctx.fillStyle = '#B45309';
        ctx.strokeStyle = ink;
        ctx.lineWidth = 2.5;
        ctx.fillRect(ox - s * 1.05, oy - s * 0.72, s * 2.1, s * 0.22);
        ctx.strokeRect(ox - s * 1.05, oy - s * 0.72, s * 2.1, s * 0.22);
        ctx.fillRect(ox - s * 0.85, oy - s * 0.5, s * 0.18, s * 0.5);
        ctx.fillRect(ox + s * 0.67, oy - s * 0.5, s * 0.18, s * 0.5);
        // Laptop screen on desk
        ctx.fillStyle = '#334155';
        ctx.fillRect(ox - s * 0.42, oy - s * 1.25, s * 0.84, s * 0.52);
        ctx.strokeRect(ox - s * 0.42, oy - s * 1.25, s * 0.84, s * 0.52);
        ctx.restore();
        return;
    }

    // Stylized comic badge fallback (instead of bare plain box)
    const bob = Math.sin(t * 3.5) * s * 0.12;
    ctx.save();
    ctx.translate(ox, oy - s * 0.65 + bob);
    ctx.fillStyle = accent;
    ctx.strokeStyle = ink;
    ctx.lineWidth = 2.5;
    ctx.beginPath();
    ctx.arc(0, 0, s * 0.58, 0, Math.PI * 2);
    ctx.fill();
    ctx.stroke();
    ctx.fillStyle = ink;
    ctx.font = `900 ${Math.round(s * 0.65)}px "Plus Jakarta Sans", system-ui, sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';
    ctx.fillText('★', 0, 1);
    ctx.restore();
}

function drawArticulatedStickman(
    ctx: CanvasRenderingContext2D,
    resolved: ResolvedActorState,
    scene: MotionScene,
    t: number,
    floorY: number,
    palette: MotionPalette,
    cfg: StickmanStyleConfig,
    isPrehistoric: boolean,
    followCam: boolean,
    w: number,
    h: number,
): void {
    const { actor, dirSign } = resolved;
    const action = actor.action || 'berdiri';
    const expression = actor.expression || 'datar';
    const isChild = actor.variant?.includes('anak');
    const isPrehistoricActor =
        isPrehistoric || actor.variant?.includes('purba') || actor.variant?.includes('kulit') || actor.props.includes('kulit_hewan');

    const sceneDurSec = Math.max(2.5, (scene.duration_ms || 5000) / 1000);
    const progress = clamp(t / sceneDurSec, 0, 1);

    const scaleMult = clamp(cfg.actorScale || 1, 0.5, 2.6) * (isChild ? 0.82 : 1) * clamp(actor.scale || 1, 0.5, 1.8);
    const baseUnitFactor = h > w ? 0.145 : 0.115;
    const unit = Math.min(w, h) * baseUnitFactor * scaleMult;
    const strokeW = Math.max(3, unit * 0.095 * (cfg.strokeScale || 1));

    // Horizontal travel when walking / running (unless follow_actor locks center)
    let cx = clamp(actor.pos[0] ?? 0.5, 0.16, 0.84) * w;
    if (!followCam && cfg.direction !== 'center' && (action === 'berjalan' || action === 'berlari')) {
        const span = w * (action === 'berlari' ? 0.42 : 0.28);
        const startX = clamp(cx - dirSign * span * 0.45, w * 0.18, w * 0.82);
        const endX = clamp(cx + dirSign * span * 0.55, w * 0.18, w * 0.82);
        cx = startX + (endX - startX) * progress;
    }

    const baseY = Math.min(clamp(actor.pos[1] ?? 0.77, 0.35, 0.82) * h, floorY);

    // Bounce / stride dynamics
    const speed = action === 'berlari' ? 12.5 : action === 'berjalan' ? 7.2 : 3.0;
    const walkPhase = t * speed;
    const bounce =
        action === 'berlari'
            ? Math.abs(Math.sin(walkPhase)) * unit * 0.22
            : action === 'berjalan'
              ? Math.abs(Math.sin(walkPhase)) * unit * 0.11
              : action === 'melambai'
                ? Math.abs(Math.sin(t * 5.2)) * unit * 0.08
                : Math.sin(t * 2.5) * unit * 0.025;

    // Ground contact shadow
    if (cfg.effects?.shadows !== false) {
        ctx.save();
        ctx.fillStyle = 'rgba(0, 0, 0, 0.18)';
        const shScale = 1 - clamp(bounce / Math.max(1, unit * 0.4), 0, 0.35);
        drawEllipsePath(ctx, cx, baseY + 2, unit * 0.55 * shScale, unit * 0.13 * shScale);
        ctx.fill();
        ctx.restore();
    }

    // Running dust puffs
    if (cfg.effects?.particles !== false && (action === 'berlari' || action === 'berjalan')) {
        ctx.save();
        ctx.fillStyle = isPrehistoricActor ? 'rgba(180, 83, 9, 0.28)' : 'rgba(148, 163, 184, 0.35)';
        for (let p = 0; p < 3; p++) {
            const pAge = (t * 2.4 + p * 0.33) % 1;
            const px = cx - dirSign * (unit * 0.4 + pAge * unit * 1.1);
            const py = baseY - pAge * unit * 0.35;
            ctx.globalAlpha = (1 - pAge) * 0.7;
            ctx.beginPath();
            ctx.arc(px, py, unit * (0.1 + pAge * 0.14), 0, Math.PI * 2);
            ctx.fill();
        }
        ctx.restore();
    }

    ctx.save();
    ctx.translate(cx, baseY - bounce);

    // Optional stone/wood stool when sitting
    if (action === 'duduk') {
        ctx.fillStyle = isPrehistoricActor ? '#78716C' : '#B45309';
        ctx.strokeStyle = palette.ink;
        ctx.lineWidth = Math.max(2, strokeW * 0.65);
        ctx.beginPath();
        ctx.roundRect(-unit * 0.42, -unit * 0.55, unit * 0.84, unit * 0.55, 6);
        ctx.fill();
        ctx.stroke();
    }

    // Flip horizontally to match facing direction for asymmetric poses
    ctx.scale(dirSign, 1);

    ctx.strokeStyle = palette.ink;
    ctx.lineWidth = strokeW;
    ctx.lineCap = 'round';
    ctx.lineJoin = 'round';

    const hipY = action === 'duduk' ? -unit * 0.62 : -unit * 0.82;
    const spineLean =
        action === 'berlari'
            ? unit * 0.28
            : action === 'berjalan'
              ? unit * 0.1
              : action === 'berpikir'
                ? -unit * 0.05
                : action === 'sedih'
                  ? unit * 0.12
                  : 0;
    const shoulderX = spineLean;
    const shoulderY = action === 'duduk' ? -unit * 1.52 : -unit * 1.72;

    // 2-segment Legs (hip -> knee -> foot)
    let fKnee: [number, number] = [unit * 0.22, -unit * 0.42];
    let fFoot: [number, number] = [unit * 0.28, 0];
    let bKnee: [number, number] = [-unit * 0.18, -unit * 0.42];
    let bFoot: [number, number] = [-unit * 0.26, 0];

    if (action === 'berjalan' || action === 'berlari') {
        const amp = action === 'berlari' ? 0.65 : 0.42;
        const s1 = Math.sin(walkPhase);
        const s2 = Math.sin(walkPhase + Math.PI);
        fKnee = [s1 * unit * amp * 0.65 + unit * 0.12, -unit * 0.44 - Math.max(0, -s1) * unit * 0.14];
        fFoot = [s1 * unit * amp, -Math.max(0, Math.cos(walkPhase)) * unit * (action === 'berlari' ? 0.24 : 0.1)];
        bKnee = [s2 * unit * amp * 0.65 + unit * 0.12, -unit * 0.44 - Math.max(0, -s2) * unit * 0.14];
        bFoot = [s2 * unit * amp, -Math.max(0, Math.cos(walkPhase + Math.PI)) * unit * (action === 'berlari' ? 0.24 : 0.1)];
    } else if (action === 'duduk') {
        fKnee = [unit * 0.55, hipY + unit * 0.06];
        fFoot = [unit * 0.62, 0];
        bKnee = [unit * 0.35, hipY + unit * 0.1];
        bFoot = [unit * 0.42 + Math.sin(t * 4) * unit * 0.08, -unit * 0.04];
    }

    ctx.beginPath();
    ctx.moveTo(0, hipY);
    ctx.lineTo(bKnee[0], bKnee[1]);
    ctx.lineTo(bFoot[0], bFoot[1]);
    ctx.moveTo(0, hipY);
    ctx.lineTo(fKnee[0], fKnee[1]);
    ctx.lineTo(fFoot[0], fFoot[1]);
    ctx.stroke();

    // Spine / Torso
    ctx.beginPath();
    ctx.moveTo(0, hipY);
    ctx.lineTo(shoulderX, shoulderY);
    ctx.stroke();

    // Prehistoric animal-skin fur tunic draped diagonally across torso!
    if (isPrehistoricActor) {
        ctx.save();
        ctx.fillStyle = '#D97706';
        ctx.strokeStyle = palette.ink;
        ctx.lineWidth = Math.max(2, strokeW * 0.55);
        ctx.beginPath();
        ctx.moveTo(shoulderX - unit * 0.22, shoulderY + unit * 0.05);
        ctx.lineTo(shoulderX + unit * 0.2, shoulderY + unit * 0.26);
        ctx.lineTo(unit * 0.28, hipY + unit * 0.1);
        ctx.lineTo(-unit * 0.28, hipY + unit * 0.04);
        ctx.closePath();
        ctx.fill();
        ctx.stroke();
        // Fur spots
        ctx.fillStyle = '#78350F';
        ctx.beginPath();
        ctx.arc(-unit * 0.05, (shoulderY + hipY) * 0.5, unit * 0.07, 0, Math.PI * 2);
        ctx.arc(unit * 0.1, hipY - unit * 0.18, unit * 0.06, 0, Math.PI * 2);
        ctx.fill();
        ctx.restore();
    }

    // 2-segment Arms (shoulder -> elbow -> hand)
    let rElbow: [number, number] = [shoulderX + unit * 0.32, shoulderY + unit * 0.42];
    let rHand: [number, number] = [shoulderX + unit * 0.48, shoulderY + unit * 0.65];
    let lElbow: [number, number] = [shoulderX - unit * 0.28, shoulderY + unit * 0.42];
    let lHand: [number, number] = [shoulderX - unit * 0.42, shoulderY + unit * 0.68];

    if (action === 'berjalan' || action === 'berlari') {
        const swing = Math.sin(walkPhase) * (action === 'berlari' ? 0.55 : 0.36);
        rElbow = [shoulderX - swing * unit, shoulderY + unit * 0.4];
        rHand = [rElbow[0] + unit * 0.25, rElbow[1] - (action === 'berlari' ? unit * 0.22 : -unit * 0.22)];
        lElbow = [shoulderX + swing * unit, shoulderY + unit * 0.4];
        lHand = [lElbow[0] + unit * 0.22, lElbow[1] - (action === 'berlari' ? unit * 0.22 : -unit * 0.22)];
    } else if (action === 'melambai') {
        const wv = Math.sin(t * 9) * unit * 0.24;
        rElbow = [shoulderX + unit * 0.42, shoulderY - unit * 0.15];
        rHand = [shoulderX + unit * 0.58 + wv, shoulderY - unit * 0.62];
        lElbow = [shoulderX - unit * 0.24, shoulderY + unit * 0.42];
        lHand = [shoulderX - unit * 0.3, shoulderY + unit * 0.72];
    } else if (action === 'menunjuk') {
        const tap = Math.sin(t * 7) * unit * 0.08;
        rElbow = [shoulderX + unit * 0.5, shoulderY + unit * 0.05];
        rHand = [shoulderX + unit * 0.98 + tap, shoulderY - unit * 0.08];
        lElbow = [shoulderX - unit * 0.3, shoulderY + unit * 0.45];
        lHand = [shoulderX - unit * 0.12, hipY - unit * 0.05];
    } else if (action === 'berpikir') {
        rElbow = [shoulderX + unit * 0.36, shoulderY + unit * 0.24];
        rHand = [shoulderX + unit * 0.16, shoulderY - unit * 0.15];
        lElbow = [shoulderX - unit * 0.25, shoulderY + unit * 0.35];
        lHand = [shoulderX + unit * 0.18, shoulderY + unit * 0.32];
    } else if (action === 'duduk') {
        rElbow = [shoulderX + unit * 0.26, shoulderY + unit * 0.42];
        rHand = [shoulderX + unit * 0.45, hipY + unit * 0.02];
        lElbow = [shoulderX - unit * 0.18, shoulderY + unit * 0.42];
        lHand = [shoulderX + unit * 0.1, hipY + unit * 0.04];
    } else {
        // Talking hand gesture
        const talkGest = Math.sin(t * 6.5) * unit * 0.12;
        rElbow = [shoulderX + unit * 0.35, shoulderY + unit * 0.34];
        rHand = [shoulderX + unit * 0.62, shoulderY + unit * 0.18 + talkGest];
    }

    ctx.strokeStyle = palette.ink;
    ctx.lineWidth = strokeW;
    ctx.beginPath();
    ctx.moveTo(shoulderX, shoulderY + unit * 0.08);
    ctx.lineTo(lElbow[0], lElbow[1]);
    ctx.lineTo(lHand[0], lHand[1]);
    ctx.moveTo(shoulderX, shoulderY + unit * 0.08);
    ctx.lineTo(rElbow[0], rElbow[1]);
    ctx.lineTo(rHand[0], rHand[1]);
    ctx.stroke();

    // Hand-held Props (Tombak, Obor, Mikrofon, Kopi, Laptop, Uang, Buku)
    if (actor.props.includes('tombak')) {
        ctx.save();
        ctx.strokeStyle = '#78350F';
        ctx.lineWidth = Math.max(3, strokeW * 0.72);
        ctx.beginPath();
        ctx.moveTo(rHand[0] - unit * 0.55, rHand[1] + unit * 0.75);
        ctx.lineTo(rHand[0] + unit * 0.85, rHand[1] - unit * 1.15);
        ctx.stroke();
        // Stone spearhead
        ctx.fillStyle = '#94A3B8';
        ctx.strokeStyle = palette.ink;
        ctx.lineWidth = 2;
        ctx.beginPath();
        ctx.moveTo(rHand[0] + unit * 0.85, rHand[1] - unit * 1.15);
        ctx.lineTo(rHand[0] + unit * 0.72, rHand[1] - unit * 1.45);
        ctx.lineTo(rHand[0] + unit * 1.04, rHand[1] - unit * 1.42);
        ctx.closePath();
        ctx.fill();
        ctx.stroke();
        ctx.restore();
    } else if (actor.props.includes('obor')) {
        ctx.save();
        const fx = rHand[0] + unit * 0.12;
        const fy = rHand[1] - unit * 0.65;
        ctx.strokeStyle = '#78350F';
        ctx.lineWidth = Math.max(3, strokeW * 0.85);
        ctx.beginPath();
        ctx.moveTo(rHand[0] - unit * 0.08, rHand[1] + unit * 0.25);
        ctx.lineTo(fx, fy);
        ctx.stroke();
        const fl = 1 + Math.sin(t * 17) * 0.18;
        ctx.fillStyle = '#EA580C';
        ctx.beginPath();
        ctx.arc(fx, fy - unit * 0.12, unit * 0.2 * fl, 0, Math.PI * 2);
        ctx.fill();
        ctx.fillStyle = '#FACC15';
        ctx.beginPath();
        ctx.arc(fx, fy - unit * 0.1, unit * 0.11 * fl, 0, Math.PI * 2);
        ctx.fill();
        ctx.restore();
    } else if (actor.props.includes('kopi')) {
        ctx.fillStyle = '#FFFFFF';
        ctx.strokeStyle = palette.ink;
        ctx.lineWidth = 2;
        ctx.fillRect(rHand[0] - unit * 0.12, rHand[1] - unit * 0.22, unit * 0.24, unit * 0.26);
        ctx.strokeRect(rHand[0] - unit * 0.12, rHand[1] - unit * 0.22, unit * 0.24, unit * 0.26);
    } else if (actor.props.includes('uang')) {
        ctx.fillStyle = '#10B981';
        ctx.strokeStyle = palette.ink;
        ctx.lineWidth = 2;
        ctx.fillRect(rHand[0], rHand[1] - unit * 0.18, unit * 0.32, unit * 0.2);
        ctx.strokeRect(rHand[0], rHand[1] - unit * 0.18, unit * 0.32, unit * 0.2);
    } else if (actor.props.includes('mikrofon')) {
        ctx.strokeStyle = palette.ink;
        ctx.lineWidth = 3;
        ctx.beginPath();
        ctx.moveTo(rHand[0], rHand[1]);
        ctx.lineTo(rHand[0] - unit * 0.1, rHand[1] - unit * 0.32);
        ctx.stroke();
        ctx.fillStyle = '#334155';
        ctx.beginPath();
        ctx.arc(rHand[0] - unit * 0.12, rHand[1] - unit * 0.38, unit * 0.12, 0, Math.PI * 2);
        ctx.fill();
    }

    // Head (with subtle nod while speaking/acting)
    const headR = unit * (isChild ? 0.46 : 0.42);
    const headX = shoulderX + (action === 'berlari' ? unit * 0.08 : 0);
    const headY = shoulderY - headR - unit * 0.08;
    const headTilt =
        action === 'berpikir'
            ? -0.14
            : expression === 'bingung'
              ? 0.16
              : Math.sin(t * 4.5) * 0.04;

    ctx.save();
    ctx.translate(headX, headY);
    ctx.rotate(headTilt);

    ctx.beginPath();
    ctx.arc(0, 0, headR, 0, Math.PI * 2);
    ctx.fillStyle = '#FFFFFF';
    ctx.fill();
    ctx.strokeStyle = palette.ink;
    ctx.lineWidth = strokeW;
    ctx.stroke();

    // Hair / Hat Props
    if (isPrehistoricActor) {
        // Messy caveman hair tufts + bone pin
        ctx.fillStyle = '#291D12';
        ctx.beginPath();
        ctx.moveTo(-headR * 0.85, -headR * 0.45);
        ctx.lineTo(-headR * 0.5, -headR * 1.15);
        ctx.lineTo(-headR * 0.1, -headR * 0.85);
        ctx.lineTo(headR * 0.25, -headR * 1.18);
        ctx.lineTo(headR * 0.55, -headR * 0.82);
        ctx.lineTo(headR * 0.88, -headR * 0.55);
        ctx.arc(0, 0, headR * 0.96, -0.35, Math.PI + 0.35, true);
        ctx.fill();
    } else if (actor.props.includes('topi_biru')) {
        ctx.fillStyle = '#2563EB';
        ctx.beginPath();
        ctx.arc(0, -headR * 0.3, headR * 0.96, Math.PI, 0);
        ctx.fill();
        ctx.fillRect(-headR * 0.9, -headR * 0.36, headR * 2.1, headR * 0.18);
    }

    // Eyes with automatic blink cycle every ~2.9s
    const blinkCycle = t % 2.9;
    const isBlinking = blinkCycle > 2.76;
    const eyeY = -headR * 0.1;
    const eyeR = Math.max(2, headR * (expression === 'kaget' ? 0.16 : 0.11));

    ctx.fillStyle = palette.ink;
    ctx.strokeStyle = palette.ink;
    ctx.lineWidth = Math.max(2, unit * 0.055);

    if (isBlinking && expression !== 'kaget') {
        ctx.beginPath();
        ctx.moveTo(-headR * 0.34, eyeY);
        ctx.lineTo(-headR * 0.08, eyeY);
        ctx.moveTo(headR * 0.18, eyeY);
        ctx.lineTo(headR * 0.46, eyeY);
        ctx.stroke();
    } else if (expression === 'kaget') {
        ctx.fillStyle = '#FFFFFF';
        ctx.beginPath();
        ctx.arc(-headR * 0.16, eyeY, eyeR * 1.4, 0, Math.PI * 2);
        ctx.arc(headR * 0.36, eyeY, eyeR * 1.4, 0, Math.PI * 2);
        ctx.fill();
        ctx.stroke();
        ctx.fillStyle = palette.ink;
        ctx.beginPath();
        ctx.arc(-headR * 0.16, eyeY, eyeR * 0.5, 0, Math.PI * 2);
        ctx.arc(headR * 0.36, eyeY, eyeR * 0.5, 0, Math.PI * 2);
        ctx.fill();
    } else {
        ctx.beginPath();
        ctx.arc(-headR * 0.16, eyeY, eyeR, 0, Math.PI * 2);
        ctx.arc(headR * 0.38, eyeY, eyeR, 0, Math.PI * 2);
        ctx.fill();
    }

    // Eyebrows for expression!
    ctx.beginPath();
    if (expression === 'marah') {
        ctx.moveTo(-headR * 0.34, eyeY - headR * 0.34);
        ctx.lineTo(-headR * 0.04, eyeY - headR * 0.18);
        ctx.moveTo(headR * 0.52, eyeY - headR * 0.34);
        ctx.lineTo(headR * 0.22, eyeY - headR * 0.18);
    } else if (expression === 'sedih') {
        ctx.moveTo(-headR * 0.34, eyeY - headR * 0.18);
        ctx.lineTo(-headR * 0.04, eyeY - headR * 0.34);
        ctx.moveTo(headR * 0.52, eyeY - headR * 0.18);
        ctx.lineTo(headR * 0.22, eyeY - headR * 0.34);
    } else if (expression === 'bingung') {
        ctx.moveTo(-headR * 0.34, eyeY - headR * 0.26);
        ctx.lineTo(-headR * 0.04, eyeY - headR * 0.26);
        ctx.moveTo(headR * 0.22, eyeY - headR * 0.42);
        ctx.lineTo(headR * 0.52, eyeY - headR * 0.34);
    } else if (expression === 'serius') {
        ctx.moveTo(-headR * 0.34, eyeY - headR * 0.24);
        ctx.lineTo(-headR * 0.04, eyeY - headR * 0.2);
        ctx.moveTo(headR * 0.22, eyeY - headR * 0.2);
        ctx.lineTo(headR * 0.52, eyeY - headR * 0.24);
    }
    ctx.stroke();

    if (actor.props.includes('kacamata')) {
        ctx.strokeStyle = palette.ink;
        ctx.lineWidth = Math.max(2, unit * 0.05);
        ctx.strokeRect(-headR * 0.38, eyeY - headR * 0.18, headR * 0.42, headR * 0.34);
        ctx.strokeRect(headR * 0.14, eyeY - headR * 0.18, headR * 0.42, headR * 0.34);
        ctx.beginPath();
        ctx.moveTo(headR * 0.04, eyeY);
        ctx.lineTo(headR * 0.14, eyeY);
        ctx.stroke();
    }

    // Talking mouth lip-sync + expression
    const mouthY = headR * 0.36;
    const talkOpen = Math.abs(Math.sin(t * 14) * Math.sin(t * 5.7));
    ctx.beginPath();
    ctx.lineWidth = Math.max(2, unit * 0.058);
    if (expression === 'senang') {
        ctx.arc(headR * 0.1, mouthY - headR * 0.12, headR * 0.28, 0.1 * Math.PI, 0.9 * Math.PI);
    } else if (expression === 'sedih') {
        ctx.arc(headR * 0.1, mouthY + headR * 0.2, headR * 0.24, 1.15 * Math.PI, 1.85 * Math.PI);
    } else if (expression === 'kaget') {
        drawEllipsePath(ctx, headR * 0.1, mouthY, headR * 0.15, headR * (0.14 + talkOpen * 0.08));
    } else if (expression === 'marah') {
        ctx.moveTo(-headR * 0.14, mouthY + headR * 0.05);
        ctx.lineTo(headR * 0.1, mouthY - headR * 0.04);
        ctx.lineTo(headR * 0.34, mouthY + headR * 0.05);
    } else if (talkOpen > 0.35) {
        drawEllipsePath(ctx, headR * 0.1, mouthY, headR * 0.16, headR * (0.06 + talkOpen * 0.08));
    } else {
        ctx.moveTo(-headR * 0.12, mouthY);
        ctx.lineTo(headR * 0.32, mouthY);
    }
    ctx.stroke();

    ctx.restore(); // end head transform
    ctx.restore(); // end actor transform (before drawing non-flipped comic badge)

    // Floating Comic Reaction Symbols (outside flip so text never mirrors!)
    if (cfg.effects?.reactions !== false) {
        const badgeFloat = Math.sin(t * 5) * unit * 0.08;
        const bx = cx + dirSign * unit * 0.68;
        const by = baseY - bounce + headY - headR * 0.95 + badgeFloat;
        let sym = '';
        let badgeBg = palette.accent;
        if (expression === 'kaget') {
            sym = '!';
            badgeBg = '#EF4444';
        } else if (expression === 'bingung' || action === 'berpikir') {
            sym = '?';
            badgeBg = '#3B82F6';
        } else if (expression === 'marah') {
            sym = '💢';
            badgeBg = '#DC2626';
        } else if (action === 'menunjuk') {
            sym = '💡';
            badgeBg = '#F59E0B';
        }

        if (sym) {
            ctx.save();
            ctx.fillStyle = badgeBg;
            ctx.strokeStyle = palette.ink;
            ctx.lineWidth = 2;
            ctx.beginPath();
            ctx.arc(bx, by, unit * 0.24, 0, Math.PI * 2);
            ctx.fill();
            ctx.stroke();
            ctx.fillStyle = '#FFFFFF';
            ctx.font = `900 ${Math.round(unit * 0.3)}px "Plus Jakarta Sans", system-ui, sans-serif`;
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(sym, bx, by + 1);
            ctx.restore();
        }
    }
}

function drawTitleBanner(
    ctx: CanvasRenderingContext2D,
    scene: MotionScene,
    palette: MotionPalette,
    t: number,
    w: number,
    h: number,
): void {
    if (!scene.title_big) {
        return;
    }

    const intro = easeOutCubic(t / 0.35);
    ctx.save();
    ctx.globalAlpha = intro;
    ctx.translate(0, (1 - intro) * -18);

    const fontSize = Math.round(Math.min(w, h) * 0.052);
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

    const startY = h * 0.075;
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

export function renderStickmanFrame(
    ctx: CanvasRenderingContext2D,
    t: number,
    scene: MotionScene,
    plan: MotionPlanData,
    w: number,
    h: number,
    opts?: StickmanRenderInternalOptions,
): void {
    const cfg: StickmanStyleConfig = {
        ...DEFAULT_STICKMAN_CONFIG,
        ...(plan.stickman ?? {}),
        effects: {
            ...DEFAULT_STICKMAN_CONFIG.effects,
            ...(plan.stickman?.effects ?? {}),
        },
    };
    const isPrehistoric = Boolean(opts?.isPrehistoric);
    const palette = resolvePalette(plan, cfg, opts);
    const sceneList = plan.scenes ?? [];
    const foundIdx = sceneList.findIndex((s) => s.id === scene.id);
    const sceneIdx = foundIdx >= 0 ? foundIdx : Math.round((scene.start_ms || 0) / 5000);

    const sceneDurSec = Math.max(1, (scene.duration_ms || 5000) / 1000);
    const camProgress = clamp(t / sceneDurSec, 0, 1);

    // Diversify monotonous 'zoom_in_pelan' plans dynamically
    const allZoomIn =
        sceneList.length > 1 && sceneList.every((s) => !s.camera?.move || s.camera.move === 'zoom_in_pelan');
    const camCycle = ['zoom_in_pelan', 'pan_kanan', 'follow_actor', 'zoom_out', 'pan_kiri', 'handheld'];
    const effectiveCam = allZoomIn ? camCycle[sceneIdx % camCycle.length] : scene.camera?.move || 'zoom_in_pelan';
    const camStrength = clamp(cfg.cameraIntensity ?? 1, 0, 1.6);

    let camZoom = 1;
    let camPanX = 0;
    let camPanY = 0;
    let scrollX = 0;
    const followCam = effectiveCam.includes('follow');

    if (effectiveCam.includes('zoom_out')) {
        camZoom = 1 + (0.12 - 0.12 * easeOutCubic(camProgress)) * camStrength;
    } else if (effectiveCam.includes('pan_kiri')) {
        camZoom = 1 + 0.05 * camStrength;
        camPanX = (0.04 - 0.08 * camProgress) * w * camStrength;
        scrollX = -camPanX * 2;
    } else if (effectiveCam.includes('pan_kanan')) {
        camZoom = 1 + 0.05 * camStrength;
        camPanX = (-0.04 + 0.08 * camProgress) * w * camStrength;
        scrollX = -camPanX * 2;
    } else if (followCam) {
        camZoom = 1 + 0.04 * camStrength;
        scrollX = -t * w * 0.085 * camStrength;
    } else if (effectiveCam.includes('handheld')) {
        camZoom = 1 + 0.04 * camStrength;
        camPanX = Math.sin(t * 2.1) * w * 0.012 * camStrength;
        camPanY = Math.cos(t * 2.7) * h * 0.01 * camStrength;
    } else if (effectiveCam.includes('zoom_in')) {
        camZoom = 1 + 0.1 * easeOutCubic(camProgress) * camStrength;
    }

    // Scene transition_in
    const transProgress = clamp(t / 0.34, 0, 1);
    let transX = 0;
    if (scene.transition_in === 'slide' && transProgress < 1) {
        transX = (1 - easeOutCubic(transProgress)) * w * 0.18;
    }

    const floorY = h * 0.77;

    ctx.save();
    ctx.translate(w / 2 + camPanX + transX, h / 2 + camPanY);
    ctx.scale(camZoom, camZoom);
    ctx.translate(-w / 2, -h / 2);

    drawBackdrop(
        ctx,
        scene.background?.preset ?? (isPrehistoric ? 'gua_purba' : 'studio_minimal'),
        scene.background?.variant ?? ((sceneIdx % 3) + 1),
        palette,
        t,
        floorY,
        isPrehistoric,
        scrollX,
        w,
        h,
    );

    const objects = resolveSceneObjects(scene, sceneIdx, isPrehistoric, cfg.effects?.autoPopulate !== false);
    for (const obj of objects) {
        drawSceneObject(ctx, obj, t, floorY, palette, isPrehistoric, w, h);
    }

    const actors = resolveActors(scene, plan, sceneIdx, cfg, isPrehistoric);
    for (const resolved of actors) {
        drawArticulatedStickman(ctx, resolved, scene, t, floorY, palette, cfg, isPrehistoric, followCam, w, h);
    }

    ctx.restore();

    drawTitleBanner(ctx, scene, palette, t, w, h);

    if (scene.transition_in === 'fade' && transProgress < 1) {
        ctx.save();
        ctx.fillStyle = palette.bg;
        ctx.globalAlpha = (1 - transProgress) * 0.45;
        ctx.fillRect(0, 0, w, h);
        ctx.restore();
    }
}

export const drawStickmanScene: MotionDrawFn = (ctx, t, scene, plan, w, h) => {
    renderStickmanFrame(ctx, t, scene, plan, w, h, { isPrehistoric: false });
};
