export type SpectrumStyle = 'bars' | 'mirror' | 'circle' | 'wave';
export type SpectrumColorMode = 'gradient' | 'solid' | 'random' | 'rainbow';
export type EffectColorMode = 'spektrum' | 'solid' | 'duo' | 'rainbow' | 'asli';
export type LogoAnimKind = 'off' | 'zoom' | 'bass' | 'spin' | 'swing' | 'flip' | 'float' | 'zoomspin';
export type LyricAnimStyle =
    | 'acak'
    | 'fade'
    | 'pop'
    | 'slide'
    | 'rotate'
    | 'wave'
    | 'zoom'
    | 'letters'
    | 'flip'
    | 'stack'
    | 'neon'
    | 'tulis';
export type LyricPosition = 'acak' | 'c' | 't' | 'b' | 'tl' | 'tr' | 'bl' | 'br';
export type DragTarget = 'none' | 'spectrum' | 'lyric' | 'title_logo' | 'image_layer' | 'player_card';

export interface EffectSlotConfig {
    on: boolean;
    mode: EffectColorMode;
    c1: string;
    c2: string;
}

export interface SpectrumLayer {
    id: string;
    style: SpectrumStyle;
    mode: SpectrumColorMode;
    c1: string;
    c2: string;
    n: 32 | 64 | 96;
    bh: number;
    bw: number;
    sens: number;
    sL: number;
    sR: number;
    sT: number;
    sB: number;
    op: number;
    on: boolean;
}

export interface ImageLayer {
    id: string;
    n: string;
    src: string;
    img?: HTMLImageElement;
    x: number;
    y: number;
    w: number;
    op: number;
    rot: number;
    fd: number;
    t0: number;
    t1: number | null;
    z: 'bg' | 'mid' | 'top';
    on: boolean;
    cl: number;
    cr: number;
    ct: number;
    cb: number;
    an: LogoAnimKind;
    as: number;
    ak: number;
}

export interface BgMediaRuntime {
    id: string;
    asset_uuid?: string;
    n: string;
    v: boolean;
    u: string;
    el?: HTMLImageElement | HTMLVideoElement;
    act: boolean;
    tx: string;
    td: number;
    sl?: number;
    kt?: number;
    kbm?: string;
}

export interface LyricLine {
    t: number;
    x: string;
    tr: string;
    p?: string;
    z?: number;
}

export interface RawLyricLine {
    t: number | null;
    raw: string;
    x: string;
    tr: string;
    p?: string;
    z?: number;
}

export interface VisualizerSettings {
    style: SpectrumStyle;
    mode: SpectrumColorMode;
    c1: string;
    c2: string;
    fl: number;
    sens: number;
    n: 32 | 64 | 96;
    bh: number;
    bw: number;
    sL: number;
    sR: number;
    sT: number;
    sB: number;
    spon: boolean;
    spl: SpectrumLayer[];
    // Background & Title & Logo
    bgsq: 'nama' | 'acak' | 'manual';
    bgm: 'fit' | 'fix';
    bgd: number;
    bgt: number;
    bgx: string;
    kbm: 'acak' | 'zi' | 'zo' | 'pl' | 'pr' | 'off';
    kbs: number;
    bgo: number;
    tt1: string;
    tt2: string;
    tp: 'tc' | 'tl' | 'tr' | 'c' | 'bc' | 'bl' | 'custom';
    ts: number;
    tm: 'all' | 'intro' | 'off';
    lgp: 'tr' | 'tl' | 'br' | 'bl' | 'custom';
    lgs: number;
    lga: LogoAnimKind;
    lgv: number;
    lgk: number;
    tpx: number;
    tpy: number;
    lgx: number;
    lgy: number;
    // Progress bar / player card
    pb: 'off' | 'card' | 'b' | 't';
    pbh: number;
    pbc: 'spektrum' | 'lirik' | 'biru' | 'putih';
    pbt: boolean;
    pbm: 'dark' | 'light';
    pbi: boolean;
    pbx: number;
    pby: number;
    pbw: number;
    pbk: number;
    pbo: number;
    // Effects
    fxi: number;
    fxctr: 'objek' | 'tengah';
    fx: EffectSlotConfig[];
    // Lyrics
    lyr: string;
    lon: boolean;
    ls: LyricAnimStyle;
    lp: LyricPosition;
    lrows: 1 | 2 | 3;
    dr: 'auto' | 'ltr' | 'rtl';
    ft: 'sans' | 'serif' | 'script' | 'naskh';
    fs: number;
    off: number;
    lcm: 'alternate' | 'solid' | 'gradient' | 'spectrum' | 'rainbow' | 'random';
    lc: string;
    lc2: string;
    tron: boolean;
    trs: number;
    trc: string;
    lbg: 'off' | 'teks' | 'area';
    lbgc: string;
    lbgo: number;
    lbgb: boolean;
    cds: 'off' | 'titik' | 'angka';
    cdg: number;
    lmL: number;
    lmR: number;
    lmT: number;
    lmB: number;
    lal: 'auto' | 'l' | 'c' | 'r';
    // Output
    rs: '1280x720' | '1920x1080' | '2560x1440' | '3840x2160' | '1080x1920';
    ofps: 30 | 60;
    ql: 'auto' | 'full' | 'lite';
    rb: number;
    sg: number;
    sz9: boolean;
    // Optional embedded layers (for JSON export/import; server keeps lightweight state)
    layers?: ImageLayer[];
}

export interface EffectDefinition {
    id: number;
    label: string;
    group: 'basic' | 'extra' | 'tracker';
    supportsAsli?: boolean;
    defaultOn: boolean;
    defaultMode: EffectColorMode;
    defaultC1: string;
    defaultC2: string;
}

export const EFFECT_DEFINITIONS: EffectDefinition[] = [
    { id: 0, label: 'Asap', group: 'basic', defaultOn: true, defaultMode: 'spektrum', defaultC1: '#c8c8d7', defaultC2: '#6d5df6' },
    { id: 1, label: 'Sinar neon', group: 'basic', defaultOn: true, defaultMode: 'spektrum', defaultC1: '#ff3d81', defaultC2: '#3dc8ff' },
    { id: 2, label: 'Bokeh cahaya', group: 'basic', defaultOn: false, defaultMode: 'spektrum', defaultC1: '#ffd36b', defaultC2: '#ff7ab8' },
    { id: 3, label: 'Percikan api', group: 'basic', defaultOn: false, defaultMode: 'spektrum', defaultC1: '#ff7a1a', defaultC2: '#ffd23d' },
    { id: 4, label: 'Hujan meteor', group: 'extra', defaultOn: false, defaultMode: 'duo', defaultC1: '#ffffff', defaultC2: '#5cc8ff' },
    { id: 5, label: 'Kembang api', group: 'extra', defaultOn: false, defaultMode: 'rainbow', defaultC1: '#ff5a5a', defaultC2: '#ffd23d' },
    { id: 6, label: 'Bintang berkelip', group: 'extra', defaultOn: false, defaultMode: 'duo', defaultC1: '#ffffff', defaultC2: '#ffe9a8' },
    { id: 7, label: 'Gelombang kejut', group: 'extra', defaultOn: false, defaultMode: 'duo', defaultC1: '#3dc8ff', defaultC2: '#ff3d81' },
    { id: 8, label: 'Kunang-kunang', group: 'extra', defaultOn: false, defaultMode: 'duo', defaultC1: '#d8ff5c', defaultC2: '#7dffb0' },
    { id: 9, label: 'Hujan matrix', group: 'extra', defaultOn: false, defaultMode: 'solid', defaultC1: '#22ff88', defaultC2: '#b8ffd8' },
    { id: 10, label: 'Petir', group: 'extra', defaultOn: false, defaultMode: 'duo', defaultC1: '#9ad7ff', defaultC2: '#c6a0ff' },
    { id: 11, label: 'Gelembung', group: 'extra', defaultOn: false, defaultMode: 'duo', defaultC1: '#8fe3ff', defaultC2: '#c3a6ff' },
    { id: 12, label: 'Aurora', group: 'extra', defaultOn: false, defaultMode: 'duo', defaultC1: '#3dffa8', defaultC2: '#8a5cff' },
    { id: 13, label: 'Confetti', group: 'extra', defaultOn: false, defaultMode: 'rainbow', defaultC1: '#ff3d81', defaultC2: '#ffe14d' },
    { id: 14, label: 'Spiral galaksi', group: 'extra', defaultOn: false, defaultMode: 'duo', defaultC1: '#ff8ad8', defaultC2: '#5cc8ff' },
    { id: 15, label: 'Laser pemindai', group: 'extra', defaultOn: false, defaultMode: 'duo', defaultC1: '#ff2d55', defaultC2: '#2dd4ff' },
    { id: 16, label: 'Lampu sorot', group: 'extra', defaultOn: false, defaultMode: 'duo', defaultC1: '#ffe9a8', defaultC2: '#ffffff' },
    { id: 17, label: 'Denyut tepi layar', group: 'extra', defaultOn: false, defaultMode: 'duo', defaultC1: '#ff3d81', defaultC2: '#6d5df6' },
    { id: 18, label: 'Bloom denyut (urat neon)', group: 'tracker', supportsAsli: true, defaultOn: false, defaultMode: 'asli', defaultC1: '#ff5ad8', defaultC2: '#5cc8ff' },
    { id: 19, label: 'Percikan dari objek', group: 'tracker', supportsAsli: true, defaultOn: false, defaultMode: 'asli', defaultC1: '#ffd36b', defaultC2: '#ff5ad8' },
    { id: 20, label: 'Busur listrik di objek', group: 'tracker', defaultOn: false, defaultMode: 'duo', defaultC1: '#7fd4ff', defaultC2: '#ff7bf2' },
    { id: 21, label: 'Aura & sinar objek', group: 'tracker', defaultOn: false, defaultMode: 'duo', defaultC1: '#ff7bf2', defaultC2: '#5c8aff' },
    { id: 22, label: 'Garis flare lensa', group: 'tracker', defaultOn: false, defaultMode: 'duo', defaultC1: '#3d9bff', defaultC2: '#3dff8a' },
    { id: 23, label: 'Debu cahaya parallax', group: 'tracker', defaultOn: false, defaultMode: 'duo', defaultC1: '#ffffff', defaultC2: '#8fd0ff' },
    { id: 24, label: 'Asap dari objek', group: 'tracker', supportsAsli: true, defaultOn: false, defaultMode: 'asli', defaultC1: '#9aa7ff', defaultC2: '#ff9ad8' },
];

export const TRANSITION_OPTIONS: Array<[string, string]> = [
    ['fade', 'Fade'],
    ['slide', 'Geser kiri'],
    ['pushR', 'Geser kanan'],
    ['pushD', 'Geser turun'],
    ['slideup', 'Geser naik'],
    ['zoom', 'Zoom'],
    ['wipe', 'Wipe kiri-kanan'],
    ['circle', 'Lingkaran membuka'],
    ['diamond', 'Belah ketupat'],
    ['clock', 'Putar jarum jam'],
    ['split', 'Pintu terbuka (horizontal)'],
    ['splitv', 'Pintu terbuka (vertikal)'],
    ['blinds', 'Tirai vertikal'],
    ['hblinds', 'Tirai horizontal'],
    ['flash', 'Kilatan putih'],
    ['fadeblack', 'Memudar lewat hitam'],
    ['blur', 'Blur'],
    ['spin', 'Putar masuk'],
    ['glitch', 'Glitch'],
];

export const LOGO_ANIMATIONS: Array<[LogoAnimKind, string]> = [
    ['off', 'Mati (diam)'],
    ['zoom', 'Zoom masuk-keluar'],
    ['bass', 'Denyut ikut bass'],
    ['spin', 'Berputar terus'],
    ['swing', 'Berayun kiri-kanan'],
    ['flip', 'Putar 3D (koin)'],
    ['float', 'Melayang naik-turun'],
    ['zoomspin', 'Zoom + putar pelan'],
];

export function createDefaultVisualizerSettings(overrides?: Partial<VisualizerSettings>): VisualizerSettings {
    const base: VisualizerSettings = {
        style: 'bars',
        mode: 'gradient',
        c1: '#ff3d81',
        c2: '#3dc8ff',
        fl: 70,
        sens: 100,
        n: 64,
        bh: 100,
        bw: 80,
        sL: 0,
        sR: 0,
        sT: 0,
        sB: 20,
        spon: true,
        spl: [],
        bgsq: 'nama',
        bgm: 'fit',
        bgd: 10,
        bgt: 1.5,
        bgx: 'acak',
        kbm: 'acak',
        kbs: 10,
        bgo: 35,
        tt1: '',
        tt2: '',
        tp: 'tc',
        ts: 56,
        tm: 'all',
        lgp: 'tr',
        lgs: 14,
        lga: 'off',
        lgv: 100,
        lgk: 50,
        tpx: 50,
        tpy: 9,
        lgx: 90,
        lgy: 12,
        pb: 'off',
        pbh: 5,
        pbc: 'spektrum',
        pbt: false,
        pbm: 'dark',
        pbi: true,
        pbx: 50,
        pby: 88,
        pbw: 50,
        pbk: 64,
        pbo: 90,
        fxi: 100,
        fxctr: 'objek',
        fx: EFFECT_DEFINITIONS.map((d) => ({
            on: d.defaultOn,
            mode: d.defaultMode,
            c1: d.defaultC1,
            c2: d.defaultC2,
        })),
        lyr: '',
        lon: true,
        ls: 'acak',
        lp: 'acak',
        lrows: 3,
        dr: 'auto',
        ft: 'sans',
        fs: 64,
        off: 0,
        lcm: 'alternate',
        lc: '#ffe14d',
        lc2: '#ff3d81',
        tron: true,
        trs: 45,
        trc: '#ffffff',
        lbg: 'off',
        lbgc: '#000000',
        lbgo: 45,
        lbgb: false,
        cds: 'off',
        cdg: 8,
        lmL: 77,
        lmR: 77,
        lmT: 90,
        lmB: 104,
        lal: 'auto',
        rs: '1280x720',
        ofps: 30,
        ql: 'auto',
        rb: 10,
        sg: 10,
        sz9: false,
    };

    if (!overrides) {
        return base;
    }

    // Laravel ConvertEmptyStringsToNull middleware turns "" into null on POST; strip null/undefined before merging defaults.
    const cleanedOverrides: Partial<VisualizerSettings> = {};
    for (const [key, value] of Object.entries(overrides)) {
        if (value !== null && value !== undefined) {
            (cleanedOverrides as Record<string, unknown>)[key] = value;
        }
    }

    return {
        ...base,
        ...cleanedOverrides,
        fx: Array.isArray(overrides.fx) && overrides.fx.length === EFFECT_DEFINITIONS.length ? overrides.fx : base.fx,
        spl: Array.isArray(overrides.spl) ? overrides.spl : base.spl,
    };
}

export interface VisualizerTemplatePreset {
    id: string;
    nameKey: string;
    patch: Partial<VisualizerSettings>;
    enableEffects: number[];
}

export const VISUALIZER_TEMPLATES: VisualizerTemplatePreset[] = [
    {
        id: 'murotal_quran',
        nameKey: 'visualizer.tpl_murotal',
        patch: {
            spon: false,
            bgo: 40,
            kbm: 'zi',
            kbs: 4,
            tp: 'tr',
            ts: 42,
            tm: 'all',
            lgp: 'tl',
            lgs: 12,
            dr: 'auto',
            ft: 'naskh',
            fs: 68,
            ls: 'fade',
            lp: 'c',
            lrows: 1,
            tron: true,
            trs: 42,
            trc: '#f8fafc',
            lbg: 'off',
            lcm: 'solid',
            lc: '#fbbf24',
            lc2: '#ffffff',
            pb: 'off',
        },
        enableEffects: [4, 6, 23],
    },
    {
        id: 'nasyid_arab',
        nameKey: 'visualizer.tpl_nasyid',
        patch: {
            style: 'mirror',
            mode: 'gradient',
            c1: '#fbbf24',
            c2: '#10b981',
            dr: 'auto',
            ft: 'naskh',
            ls: 'pop',
            lp: 'c',
            lrows: 2,
            tron: true,
            lbg: 'teks',
            lbgo: 50,
            pb: 'card',
            pbm: 'dark',
            pbt: true,
            lc: '#fde047',
            lc2: '#34d399',
        },
        enableEffects: [2, 6, 8, 12],
    },
    {
        id: 'cerita_podcast',
        nameKey: 'visualizer.tpl_podcast',
        patch: {
            style: 'bars',
            mode: 'gradient',
            c1: '#f59e0b',
            c2: '#38bdf8',
            sL: 40,
            sR: 40,
            sT: 500,
            sB: 40,
            pb: 'card',
            pbm: 'dark',
            pbt: true,
            pby: 88,
            ls: 'slide',
            lp: 'c',
            lbg: 'teks',
            lbgo: 55,
            lbgb: true,
            rs: '1280x720',
        },
        enableEffects: [0, 2, 23],
    },
    {
        id: 'bass_neon',
        nameKey: 'visualizer.tpl_neon',
        patch: {
            style: 'circle',
            mode: 'rainbow',
            c1: '#ff3d81',
            c2: '#3dc8ff',
            fl: 90,
            sens: 135,
            sL: 0,
            sR: 0,
            sT: 40,
            sB: 40,
            ls: 'neon',
            lp: 'b',
            pb: 'b',
            pbc: 'spektrum',
        },
        enableEffects: [1, 7, 17, 18, 21],
    },
    {
        id: 'shorts_karaoke',
        nameKey: 'visualizer.tpl_shorts',
        patch: {
            rs: '1080x1920',
            sz9: true,
            style: 'mirror',
            mode: 'gradient',
            c1: '#ff3d81',
            c2: '#ffe14d',
            sL: 60,
            sR: 160,
            sT: 1420,
            sB: 320,
            lmL: 65,
            lmR: 172,
            lmT: 240,
            lmB: 430,
            ls: 'pop',
            lp: 'c',
            lbg: 'teks',
            lbgo: 48,
            pb: 't',
            pbt: true,
        },
        enableEffects: [1, 6, 19],
    },
];
