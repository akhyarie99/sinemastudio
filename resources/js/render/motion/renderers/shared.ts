import {
    DEFAULT_STICKMAN_CONFIG,
    type MotionActor,
    type MotionObject,
    type MotionPalette,
    type MotionPlanData,
    type MotionScene,
    type StickmanStyleConfig,
} from '@/render/motion/renderers/types';

export interface ResolvedActorState {
    actor: MotionActor;
    dirSign: number; // +1 facing right, -1 facing left
}

export interface CameraFrameState {
    camZoom: number;
    camPanX: number;
    camPanY: number;
    scrollX: number;
    followCam: boolean;
    transX: number;
    transProgress: number;
    effectiveTransition: 'fade' | 'slide' | 'cut';
    sceneIdx: number;
}

export function groundStageY(rawY: number | undefined, floorY: number, h: number): number {
    const val = rawY ?? 0.77;
    const grounded = val < 0.62 ? 0.77 : val;
    return Math.min(clamp(grounded, 0.68, 0.82) * h, floorY);
}

export function actorUnitSize(
    w: number,
    h: number,
    scale = 1,
    isChild = false,
    portraitFactor = 0.172,
    landscapeFactor = 0.122,
): number {
    const base = h > w ? portraitFactor : landscapeFactor;
    return Math.min(w, h) * base * (isChild ? 0.84 : 1) * clamp(scale || 1, 0.55, 1.8);
}

export function clamp(v: number, min: number, max: number): number {
    return Math.max(min, Math.min(max, v));
}

export function easeOutCubic(x: number): number {
    const t = clamp(x, 0, 1);
    return 1 - Math.pow(1 - t, 3);
}

export function hashString(input: string): number {
    let h = 2166136261;
    for (let i = 0; i < input.length; i++) {
        h ^= input.charCodeAt(i);
        h = Math.imul(h, 16777619);
    }
    return Math.abs(h);
}

export function drawEllipsePath(ctx: CanvasRenderingContext2D, cx: number, cy: number, rx: number, ry: number): void {
    ctx.save();
    ctx.translate(cx, cy);
    ctx.scale(1, Math.max(0.05, ry / Math.max(1, rx)));
    ctx.beginPath();
    ctx.arc(0, 0, Math.max(1, rx), 0, Math.PI * 2);
    ctx.restore();
}

export function drawQuad(ctx: CanvasRenderingContext2D, cpx: number, cpy: number, x: number, y: number): void {
    if (typeof ctx.quadraticCurveTo === 'function') {
        ctx.quadraticCurveTo(cpx, cpy, x, y);
    } else {
        ctx.lineTo(x, y);
    }
}

export function inferActionFromText(narration: string, sceneIdx: number, energy: StickmanStyleConfig['energy'] = 'auto'): string {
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
    if (/tunjuk|lihat|fokus|arah|ini dia|tujuan|fakta|penting|data|grafik/.test(lower)) {
        return 'menunjuk';
    }
    if (/duduk|santai|diam|api unggun|istirahat|malam|tunggu|kopi/.test(lower)) {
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

export function inferExpressionFromText(
    narration: string,
    sceneIdx: number,
    energy: StickmanStyleConfig['energy'] = 'auto',
): string {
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

export function inferVariantFromText(narration: string, isPrehistoric: boolean, defaultVariant = 'dewasa'): string {
    if (isPrehistoric) {
        return /anak|kecil/.test(narration.toLowerCase()) ? 'anak_purba' : 'purba';
    }
    const lower = narration.toLowerCase();
    if (/wanita|perempuan|ibu|mama|istri|gadis|putri/.test(lower)) {
        return 'wanita';
    }
    if (/kakek|nenek|orang tua|lansia/.test(lower)) {
        return 'orang_tua';
    }
    if (/anak|bocah|kecil|adik/.test(lower)) {
        return 'anak';
    }
    return defaultVariant;
}

export function inferPropsForScene(narration: string, preset: string, isPrehistoric: boolean, sceneIdx: number): string[] {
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
        if (/laptop|coding|kerja/.test(lower)) {
            props.push('laptop');
        }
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

export function resolveMotionActors(
    scene: MotionScene,
    plan: MotionPlanData,
    sceneIdx: number,
    cfg: StickmanStyleConfig = DEFAULT_STICKMAN_CONFIG,
    isPrehistoric = false,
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

    const rawXs = sceneList
        .map((s) => s.actors?.[0]?.pos?.[0])
        .filter((v): v is number => typeof v === 'number');
    const uniformOrCornerX =
        rawXs.length >= 2 &&
        (new Set(rawXs.map((x) => Math.round(x * 20))).size <= 1 || rawXs.every((x) => x < 0.2 || x > 0.8));

    const allScaleOne =
        sceneList.length > 1 &&
        sceneList.every((s) => (s.actors ?? []).every((a) => Math.abs((a.scale ?? 1) - 1) < 0.04));

    const stageXAnchors = [0.38, 0.62, 0.48, 0.34, 0.66];
    const shotScales = [1.02, 1.15, 0.96, 1.22, 1.06];

    let sourceActors: MotionActor[] = existing;
    if (existing.length === 0 && autoPopulate) {
        sourceActors = [
            {
                id: `auto_${scene.id}`,
                type: plan.style || 'stickman',
                variant: inferVariantFromText(scene.narration, isPrehistoric),
                pos: [stageXAnchors[sceneIdx % stageXAnchors.length], 0.77],
                scale: shotScales[sceneIdx % shotScales.length],
                expression: inferExpressionFromText(scene.narration, sceneIdx, cfg.energy),
                action: inferActionFromText(scene.narration, sceneIdx, cfg.energy),
                props: inferPropsForScene(scene.narration, scene.background?.preset ?? 'studio_minimal', isPrehistoric, sceneIdx),
            },
        ];

        if (/kami|kita|mereka|teman|keluarga|suami|istri|pemburu|orang/.test(scene.narration.toLowerCase())) {
            sourceActors.push({
                id: `auto_companion_${scene.id}`,
                type: plan.style || 'stickman',
                variant: /suami|istri/.test(scene.narration.toLowerCase()) ? 'wanita' : isPrehistoric ? 'anak_purba' : 'anak',
                pos: [sceneIdx % 2 === 0 ? 0.72 : 0.26, 0.77],
                scale: 0.92,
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

        const action = shouldEnrich ? inferActionFromText(scene.narration, sceneIdx + aIdx, cfg.energy) : raw.action || 'berdiri';
        const expression = shouldEnrich
            ? inferExpressionFromText(scene.narration, sceneIdx + aIdx, cfg.energy)
            : raw.expression || 'datar';
        const props =
            raw.props && raw.props.length > 0
                ? raw.props
                : autoPopulate
                  ? inferPropsForScene(scene.narration, scene.background?.preset ?? 'studio_minimal', isPrehistoric, sceneIdx + aIdx)
                  : [];

        const rawPos = raw.pos ?? [0.5, 0.77];
        const fixedX =
            uniformOrCornerX || rawPos[0] < 0.2 || rawPos[0] > 0.8
                ? sourceActors.length > 1 && aIdx > 0
                    ? stageXAnchors[(sceneIdx + aIdx) % stageXAnchors.length] > 0.5
                        ? 0.28
                        : 0.72
                    : stageXAnchors[(sceneIdx + aIdx) % stageXAnchors.length]
                : clamp(rawPos[0], 0.2, 0.8);
        const fixedY = rawPos[1] < 0.62 ? 0.77 : clamp(rawPos[1], 0.7, 0.82);
        const fixedScale = allScaleOne ? shotScales[(sceneIdx + aIdx) % shotScales.length] : raw.scale || 1;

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
                pos: [fixedX, fixedY],
                scale: fixedScale,
                action,
                expression,
                props,
            },
            dirSign,
        };
    });
}

export function resolveSceneObjects(
    scene: MotionScene,
    sceneIdx: number,
    isPrehistoric: boolean,
    autoPopulate = true,
): MotionObject[] {
    const existing = scene.objects ?? [];
    if (existing.length > 0) {
        return existing.map((obj, oIdx) => {
            const typeLower = (obj.type || '').toLowerCase();
            const isSky = /awan|lampu|ide|jam|matahari|bulan|bintang/.test(typeLower);
            const rawX = obj.pos?.[0] ?? 0.76;
            const rawY = obj.pos?.[1] ?? 0.77;
            const normX = clamp(rawX, 0.14, 0.86);
            const normY = isSky
                ? clamp(rawY > 0.55 ? 0.28 + (oIdx % 2) * 0.06 : rawY, 0.18, 0.42)
                : clamp(rawY < 0.62 ? 0.77 : rawY, 0.72, 0.81);
            return {
                ...obj,
                pos: [normX, normY],
            };
        });
    }
    if (!autoPopulate) {
        return [];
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

export function computeCameraFrame(
    scene: MotionScene,
    plan: MotionPlanData,
    t: number,
    w: number,
    h: number,
    cameraIntensity = 1,
): CameraFrameState {
    const sceneList = plan.scenes ?? [];
    const foundIdx = sceneList.findIndex((s) => s.id === scene.id);
    const sceneIdx = foundIdx >= 0 ? foundIdx : Math.round((scene.start_ms || 0) / 5000);

    const sceneDurSec = Math.max(1, (scene.duration_ms || 5000) / 1000);
    const camProgress = clamp(t / sceneDurSec, 0, 1);

    const allZoomIn = sceneList.length > 1 && sceneList.every((s) => !s.camera?.move || s.camera.move === 'zoom_in_pelan');
    const camCycle = ['zoom_in_pelan', 'pan_kanan', 'follow_actor', 'zoom_out', 'pan_kiri', 'handheld'];
    const effectiveCam = allZoomIn ? camCycle[sceneIdx % camCycle.length] : scene.camera?.move || 'zoom_in_pelan';
    const camStrength = clamp(cameraIntensity, 0, 1.6);

    const allSameTrans =
        sceneList.length > 1 &&
        sceneList.every((s) => (s.transition_in || 'fade') === (sceneList[0]?.transition_in || 'fade'));
    const transCycle: Array<'fade' | 'slide' | 'cut'> = ['fade', 'slide', 'cut', 'slide', 'fade'];
    const effectiveTransition: 'fade' | 'slide' | 'cut' = allSameTrans
        ? sceneIdx === 0
            ? 'fade'
            : transCycle[sceneIdx % transCycle.length]
        : scene.transition_in === 'slide' || scene.transition_in === 'cut'
          ? scene.transition_in
          : 'fade';

    let camZoom = 1;
    let camPanX = 0;
    let camPanY = 0;
    let scrollX = 0;
    const followCam = effectiveCam.includes('follow');

    if (effectiveCam.includes('zoom_out')) {
        camZoom = 1 + (0.14 - 0.13 * easeOutCubic(camProgress)) * camStrength;
    } else if (effectiveCam.includes('pan_kiri')) {
        camZoom = 1 + 0.06 * camStrength;
        camPanX = (0.045 - 0.09 * camProgress) * w * camStrength;
        scrollX = -camPanX * 2.2;
    } else if (effectiveCam.includes('pan_kanan')) {
        camZoom = 1 + 0.06 * camStrength;
        camPanX = (-0.045 + 0.09 * camProgress) * w * camStrength;
        scrollX = -camPanX * 2.2;
    } else if (followCam) {
        camZoom = 1 + 0.05 * camStrength;
        scrollX = -t * w * 0.095 * camStrength;
    } else if (effectiveCam.includes('handheld')) {
        camZoom = 1 + 0.05 * camStrength;
        camPanX = Math.sin(t * 2.1) * w * 0.014 * camStrength;
        camPanY = Math.cos(t * 2.7) * h * 0.012 * camStrength;
    } else if (effectiveCam.includes('zoom_in')) {
        camZoom = 1 + 0.12 * easeOutCubic(camProgress) * camStrength;
    }

    const transProgress = clamp(t / 0.36, 0, 1);
    const slideDir = sceneIdx % 2 === 0 ? 1 : -1;
    const transX =
        effectiveTransition === 'slide' && transProgress < 1 ? (1 - easeOutCubic(transProgress)) * w * 0.22 * slideDir : 0;

    return {
        camZoom,
        camPanX,
        camPanY,
        scrollX,
        followCam,
        transX,
        transProgress,
        effectiveTransition,
        sceneIdx,
    };
}

export function drawMotionFaceFeatures(
    ctx: CanvasRenderingContext2D,
    headR: number,
    expression: string,
    ink: string,
    t: number,
    unit: number,
    faceOffsetX = 0,
): void {
    const blinkCycle = t % 2.9;
    const isBlinking = blinkCycle > 2.76;
    const eyeY = -headR * 0.1;
    const eyeR = Math.max(2, headR * (expression === 'kaget' ? 0.16 : 0.11));

    ctx.fillStyle = ink;
    ctx.strokeStyle = ink;
    ctx.lineWidth = Math.max(2, unit * 0.055);

    if (isBlinking && expression !== 'kaget') {
        ctx.beginPath();
        ctx.moveTo(faceOffsetX - headR * 0.36, eyeY);
        ctx.lineTo(faceOffsetX - headR * 0.1, eyeY);
        ctx.moveTo(faceOffsetX + headR * 0.1, eyeY);
        ctx.lineTo(faceOffsetX + headR * 0.38, eyeY);
        ctx.stroke();
    } else if (expression === 'kaget') {
        ctx.fillStyle = '#FFFFFF';
        ctx.beginPath();
        ctx.arc(faceOffsetX - headR * 0.24, eyeY, eyeR * 1.35, 0, Math.PI * 2);
        ctx.arc(faceOffsetX + headR * 0.26, eyeY, eyeR * 1.35, 0, Math.PI * 2);
        ctx.fill();
        ctx.stroke();
        ctx.fillStyle = ink;
        ctx.beginPath();
        ctx.arc(faceOffsetX - headR * 0.24, eyeY, eyeR * 0.5, 0, Math.PI * 2);
        ctx.arc(faceOffsetX + headR * 0.26, eyeY, eyeR * 0.5, 0, Math.PI * 2);
        ctx.fill();
    } else {
        ctx.beginPath();
        ctx.arc(faceOffsetX - headR * 0.24, eyeY, eyeR, 0, Math.PI * 2);
        ctx.arc(faceOffsetX + headR * 0.28, eyeY, eyeR, 0, Math.PI * 2);
        ctx.fill();
        // Glossy life-like sparkle in eyes
        ctx.fillStyle = '#FFFFFF';
        ctx.beginPath();
        ctx.arc(faceOffsetX - headR * 0.24 - eyeR * 0.25, eyeY - eyeR * 0.28, Math.max(1, eyeR * 0.32), 0, Math.PI * 2);
        ctx.arc(faceOffsetX + headR * 0.28 - eyeR * 0.25, eyeY - eyeR * 0.28, Math.max(1, eyeR * 0.32), 0, Math.PI * 2);
        ctx.fill();
        ctx.fillStyle = ink;
    }

    ctx.beginPath();
    if (expression === 'marah') {
        ctx.moveTo(faceOffsetX - headR * 0.42, eyeY - headR * 0.34);
        ctx.lineTo(faceOffsetX - headR * 0.1, eyeY - headR * 0.18);
        ctx.moveTo(faceOffsetX + headR * 0.44, eyeY - headR * 0.34);
        ctx.lineTo(faceOffsetX + headR * 0.12, eyeY - headR * 0.18);
    } else if (expression === 'sedih') {
        ctx.moveTo(faceOffsetX - headR * 0.42, eyeY - headR * 0.18);
        ctx.lineTo(faceOffsetX - headR * 0.1, eyeY - headR * 0.34);
        ctx.moveTo(faceOffsetX + headR * 0.44, eyeY - headR * 0.18);
        ctx.lineTo(faceOffsetX + headR * 0.12, eyeY - headR * 0.34);
    } else if (expression === 'bingung') {
        ctx.moveTo(faceOffsetX - headR * 0.4, eyeY - headR * 0.26);
        ctx.lineTo(faceOffsetX - headR * 0.1, eyeY - headR * 0.26);
        ctx.moveTo(faceOffsetX + headR * 0.12, eyeY - headR * 0.42);
        ctx.lineTo(faceOffsetX + headR * 0.42, eyeY - headR * 0.32);
    } else if (expression === 'serius') {
        ctx.moveTo(faceOffsetX - headR * 0.4, eyeY - headR * 0.24);
        ctx.lineTo(faceOffsetX - headR * 0.1, eyeY - headR * 0.2);
        ctx.moveTo(faceOffsetX + headR * 0.12, eyeY - headR * 0.2);
        ctx.lineTo(faceOffsetX + headR * 0.42, eyeY - headR * 0.24);
    }
    ctx.stroke();

    const mouthY = headR * 0.36;
    const talkOpen = Math.abs(Math.sin(t * 14) * Math.sin(t * 5.7));
    ctx.beginPath();
    ctx.lineWidth = Math.max(2, unit * 0.058);
    if (expression === 'senang') {
        if (talkOpen > 0.45) {
            ctx.fillStyle = ink;
            ctx.arc(faceOffsetX, mouthY - headR * 0.08, headR * 0.24, 0, Math.PI);
            ctx.closePath();
            ctx.fill();
        } else {
            ctx.arc(faceOffsetX, mouthY - headR * 0.12, headR * 0.28, 0.1 * Math.PI, 0.9 * Math.PI);
        }
    } else if (expression === 'sedih') {
        ctx.arc(faceOffsetX, mouthY + headR * 0.2, headR * 0.24, 1.15 * Math.PI, 1.85 * Math.PI);
    } else if (expression === 'kaget') {
        drawEllipsePath(ctx, faceOffsetX, mouthY, headR * 0.15, headR * (0.14 + talkOpen * 0.08));
    } else if (expression === 'marah') {
        ctx.moveTo(faceOffsetX - headR * 0.22, mouthY + headR * 0.05);
        ctx.lineTo(faceOffsetX, mouthY - headR * 0.04);
        ctx.lineTo(faceOffsetX + headR * 0.24, mouthY + headR * 0.05);
    } else if (talkOpen > 0.35) {
        drawEllipsePath(ctx, faceOffsetX, mouthY, headR * 0.16, headR * (0.06 + talkOpen * 0.08));
    } else {
        ctx.moveTo(faceOffsetX - headR * 0.22, mouthY);
        ctx.lineTo(faceOffsetX + headR * 0.22, mouthY);
    }
    ctx.stroke();
}

export function drawComicTitleBanner(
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

export function drawStoryAtmosphere(
    ctx: CanvasRenderingContext2D,
    preset: string,
    palette: MotionPalette,
    t: number,
    w: number,
    h: number,
    sceneIdx: number,
): void {
    const isNight = preset === 'langit_malam';
    const isOutdoor = preset === 'hutan' || preset === 'taman' || preset === 'gua_purba';

    // Subtle cinematic edge vignette to focus viewer attention on center stage
    ctx.save();
    const grad = ctx.createRadialGradient(w * 0.5, h * 0.48, Math.min(w, h) * 0.28, w * 0.5, h * 0.5, Math.max(w, h) * 0.78);
    grad.addColorStop(0, 'rgba(0, 0, 0, 0)');
    grad.addColorStop(1, isNight ? 'rgba(2, 6, 23, 0.45)' : 'rgba(15, 23, 42, 0.16)');
    ctx.fillStyle = grad;
    ctx.fillRect(0, 0, w, h);

    // Subtle cinematic light beam rays (nocturnal spotlight or warm sunbeams)
    const beamX = isNight ? w * (0.28 + 0.42 * (sceneIdx % 2)) : w * 0.82;
    const beamGrad = ctx.createLinearGradient(beamX, 0, w * 0.5, h * 0.8);
    beamGrad.addColorStop(0, isNight ? 'rgba(147, 197, 253, 0.14)' : 'rgba(254, 240, 138, 0.16)');
    beamGrad.addColorStop(1, 'rgba(255, 255, 255, 0)');
    ctx.fillStyle = beamGrad;
    ctx.beginPath();
    ctx.moveTo(beamX - w * 0.06, 0);
    ctx.lineTo(beamX + w * 0.12, 0);
    ctx.lineTo(w * 0.78, h * 0.85);
    ctx.lineTo(w * 0.22, h * 0.85);
    ctx.closePath();
    ctx.fill();

    // Floating dust motes / fireflies for living world atmosphere
    const moteCount = isNight || isOutdoor ? 10 : 6;
    ctx.fillStyle = isNight ? '#FDE68A' : palette.accent || '#F59E0B';
    for (let i = 0; i < moteCount; i++) {
        const seed = (sceneIdx + 1) * 37 + i * 71;
        const xFrac = ((seed * 17) % 90 + 5) / 100;
        const driftX = Math.sin(t * 0.9 + seed) * w * 0.025;
        const yFrac = 0.16 + (((seed * 23) % 58) / 100);
        const driftY = Math.cos(t * 1.15 + seed * 0.5) * h * 0.02;
        const pulse = 0.2 + 0.28 * (0.5 + 0.5 * Math.sin(t * 2.4 + i));
        const r = Math.max(1.5, Math.min(w, h) * (isNight ? 0.005 : 0.0038));

        ctx.globalAlpha = pulse;
        ctx.beginPath();
        ctx.arc(w * xFrac + driftX, h * yFrac + driftY, r, 0, Math.PI * 2);
        ctx.fill();
    }
    ctx.restore();
}

const STORY_FALLBACK_PALETTES: MotionPalette[] = [
    { bg: '#FFF1D6', ink: '#1B1B1B', accent: '#F59E0B' },
    { bg: '#EFF6FF', ink: '#0F172A', accent: '#2563EB' },
    { bg: '#ECFDF5', ink: '#064E3B', accent: '#059669' },
    { bg: '#FDF2F8', ink: '#1E1B4B', accent: '#EC4899' },
    { bg: '#F1F5F9', ink: '#0F172A', accent: '#DC2626' },
];

export function resolveStoryPalette(plan: MotionPlanData): MotionPalette {
    const firstText = (plan.scenes ?? [])
        .slice(0, 2)
        .map((s) => s.narration || s.title_big || '')
        .join(' ')
        .toLowerCase();

    if (plan.palette?.bg && plan.palette.bg !== '#DBEAFE' && plan.palette.bg !== '#FFF1D6') {
        return {
            bg: plan.palette.bg,
            ink: plan.palette.ink || '#0F172A',
            accent: plan.palette.accent || '#F59E0B',
        };
    }

    if (/misteri|hilang|hantu|seram|malam|gelap|horor|tragedi/.test(firstText)) {
        return { bg: '#E2E8F0', ink: '#0F172A', accent: '#DC2626' };
    }
    if (/sejarah|kerajaan|perang|purba|nusantara/.test(firstText)) {
        return { bg: '#F3E5AB', ink: '#291D0D', accent: '#B45309' };
    }
    if (/islam|nabi|allah|doa|masjid|sedekah/.test(firstText)) {
        return { bg: '#ECFDF5', ink: '#064E3B', accent: '#059669' };
    }

    const idx = hashString(`${plan.style}|${firstText}`) % STORY_FALLBACK_PALETTES.length;
    return STORY_FALLBACK_PALETTES[idx];
}

export function resolveSceneStyleForFusion(
    plan: MotionPlanData,
    scene: MotionScene,
    sceneIdx: number,
): string {
    if (scene.style && scene.style.trim() !== '') {
        return scene.style;
    }
    const primary = plan.style || 'stickman';
    const secondary = plan.secondary_style;
    const mode = plan.fusion_mode ?? 'none';

    if (mode !== 'alternate' || !secondary || secondary === primary) {
        return primary;
    }

    const lower = (scene.narration || '').toLowerCase();
    if (secondary === 'kinetic') {
        if (Boolean(scene.title_big) || /!|\?|ternyata|fakta|rahasia|ingat|penting/.test(lower) || sceneIdx % 3 === 1) {
            return 'kinetic';
        }
        return primary;
    }

    if (secondary === 'map') {
        if (/peta|kota|desa|negeri|perjalanan|jalan|jejak|hutan|dunia/.test(lower) || sceneIdx % 3 === 1) {
            return 'map';
        }
        return primary;
    }

    return sceneIdx % 2 === 1 ? secondary : primary;
}

const STOP_ACCENT_WORDS = new Set([
    'yang', 'dan', 'di', 'ke', 'dari', 'untuk', 'pada', 'dengan', 'ini', 'itu',
    'adalah', 'atau', 'akan', 'juga', 'saat', 'ketika', 'mereka', 'kami', 'kita',
    'anda', 'kamu', 'tidak', 'bukan', 'harus', 'bisa', 'sudah', 'telah', 'sangat',
    'suatu', 'pernah', 'sebuah', 'seorang', 'dalam', 'antara', 'lalu', 'kemudian', 'sambil',
]);

export function drawKineticKeywordAccentOverlay(
    ctx: CanvasRenderingContext2D,
    t: number,
    scene: MotionScene,
    palette: MotionPalette,
    w: number,
    h: number,
): void {
    const words = (scene.narration || '')
        .replace(/[^\p{L}\p{M}\p{N}\s-]/gu, ' ')
        .split(/\s+/)
        .filter((wStr) => wStr.length >= 5 && !STOP_ACCENT_WORDS.has(wStr.toLowerCase()));

    const keyword = (words[words.length - 1] || words[0] || scene.title_big || '').toUpperCase();
    if (!keyword) {
        return;
    }

    const isRtl = /[\u0600-\u06FF]/.test(keyword);
    const pop = easeOutCubic(Math.min(1, t / 0.28));
    const scale = 0.7 + 0.3 * pop;
    const fontSize = Math.round(Math.min(w, h) * 0.062);

    ctx.save();
    if ('direction' in ctx) {
        ctx.direction = isRtl ? 'rtl' : 'ltr';
    }
    ctx.globalAlpha = pop * 0.94;
    ctx.translate(w * 0.5, scene.title_big ? h * 0.165 : h * 0.12);
    ctx.rotate(-0.03);
    ctx.scale(scale, scale);
    ctx.font = `900 ${fontSize}px "Plus Jakarta Sans", system-ui, sans-serif`;
    ctx.textAlign = 'center';
    ctx.textBaseline = 'middle';

    const padX = Math.round(fontSize * 0.52);
    const padY = Math.round(fontSize * 0.3);
    const metricsW = ctx.measureText(keyword).width + padX * 2;
    const boxH = fontSize + padY * 1.4;

    ctx.fillStyle = palette.accent || '#F59E0B';
    ctx.strokeStyle = palette.ink || '#0F172A';
    ctx.lineWidth = Math.max(3, fontSize * 0.09);
    ctx.beginPath();
    ctx.roundRect(-metricsW / 2, -boxH / 2, metricsW, boxH, 12);
    ctx.fill();
    ctx.stroke();

    ctx.fillStyle = '#0F172A';
    ctx.fillText(keyword, 0, 1);
    ctx.restore();
}
