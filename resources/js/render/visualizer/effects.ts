import { clamp } from '@/render/visualizer/lyrics';
import type {
    EffectSlotConfig,
    LogoAnimKind,
    SpectrumColorMode,
    SpectrumStyle,
    VisualizerSettings,
} from '@/render/visualizer/types';

export function hexToRgbTuple(hex: string): [number, number, number] {
    const clean = hex.replace('#', '');
    if (clean.length === 3) {
        return [
            parseInt(clean[0] + clean[0], 16) || 0,
            parseInt(clean[1] + clean[1], 16) || 0,
            parseInt(clean[2] + clean[2], 16) || 0,
        ];
    }
    return [
        parseInt(clean.slice(0, 2), 16) || 0,
        parseInt(clean.slice(2, 4), 16) || 0,
        parseInt(clean.slice(4, 6), 16) || 0,
    ];
}

export function mixHexRgb(aHex: string, bHex: string, t: number): string {
    const A = hexToRgbTuple(aHex);
    const B = hexToRgbTuple(bHex);
    const k = clamp(t, 0, 1);
    return `rgb(${A.map((v, i) => Math.round(v + (B[i] - v) * k)).join(',')})`;
}

export function hexToRgbCss(hex: string): string {
    const [r, g, b] = hexToRgbTuple(hex);
    return `rgb(${r},${g},${b})`;
}

export function colorToRgba(color: string, alpha: number): string {
    const a = clamp(alpha, 0, 1);
    if (color.startsWith('#')) {
        const [r, g, b] = hexToRgbTuple(color);
        return `rgba(${r},${g},${b},${a})`;
    }
    const replaced = color.replace(/^(\w+)\((.*)\)$/, (_, fn: string, inner: string) => {
        if (fn.endsWith('a')) {
            return `${fn}(${inner})`;
        }
        return `${fn}a(${inner},${a})`;
    });
    return replaced;
}

export function cssColorToRgbTuple(c: string): [number, number, number] {
    if (c.startsWith('#')) {
        return hexToRgbTuple(c);
    }
    const nums = (c.match(/[\d.]+/g) ?? [255, 255, 255]).map(Number);
    if (c.startsWith('r')) {
        return [nums[0] ?? 255, nums[1] ?? 255, nums[2] ?? 255];
    }
    const h = (nums[0] ?? 0) / 360;
    const sl = (nums[1] ?? 100) / 100;
    const l = (nums[2] ?? 50) / 100;
    const q = l < 0.5 ? l * (1 + sl) : l + sl - l * sl;
    const p = 2 * l - q;
    const hue2rgb = (t: number) => {
        const tt = ((t % 1) + 1) % 1;
        if (tt < 1 / 6) return p + (q - p) * 6 * tt;
        if (tt < 0.5) return q;
        if (tt < 2 / 3) return p + (q - p) * (2 / 3 - tt) * 6;
        return p;
    };
    return [hue2rgb(h + 1 / 3) * 255, hue2rgb(h) * 255, hue2rgb(h - 1 / 3) * 255];
}

export function hashRand(n: number): number {
    const x = Math.sin(n * 127.1 + 311.7) * 43758.5453;
    return x - Math.floor(x);
}

export function computeLogoAnim(kind: LogoAnimKind, speedPct: number, strengthPct: number, timeSec: number) {
    const out = { s: 1, r: 0, dy: 0, sx: 1 };
    if (!kind || kind === 'off') {
        return out;
    }
    const v = speedPct / 100;
    const k = strengthPct / 100;
    if (kind === 'zoom') out.s = 1 + k * 0.3 * Math.sin(timeSec * v * 1.6);
    else if (kind === 'spin') out.r = timeSec * v * 1.2;
    else if (kind === 'swing') out.r = Math.sin(timeSec * v * 1.8) * k * 0.5;
    else if (kind === 'flip') out.sx = Math.cos(timeSec * v * 1.5);
    else if (kind === 'float') out.dy = Math.sin(timeSec * v * 1.6) * k * 0.25;
    else if (kind === 'zoomspin') {
        out.s = 1 + k * 0.25 * Math.sin(timeSec * v * 1.6);
        out.r = timeSec * v * 0.4;
    }
    return out;
}

export class SpriteCache {
    private cache = new Map<string, HTMLCanvasElement>();

    get(color: string): HTMLCanvasElement {
        const hit = this.cache.get(color);
        if (hit) {
            return hit;
        }
        if (this.cache.size > 180) {
            this.cache.clear();
        }
        const canvas = document.createElement('canvas');
        canvas.width = 64;
        canvas.height = 64;
        const x = canvas.getContext('2d');
        if (x) {
            const grad = x.createRadialGradient(32, 32, 0, 32, 32, 32);
            grad.addColorStop(0, colorToRgba(color, 1));
            grad.addColorStop(1, colorToRgba(color, 0));
            x.fillStyle = grad;
            x.fillRect(0, 0, 64, 64);
        }
        this.cache.set(color, canvas);
        return canvas;
    }
}

export class ObjectTracker {
    readonly gw = 80;
    readonly gh = 45;
    readonly n = 80 * 45;
    readonly cum = new Float32Array(80 * 45);
    readonly rgb = new Uint8Array(80 * 45 * 3);
    tot = 0;
    cx = 0.5;
    cy = 0.5;
    sp = 0.25;
    fr = 0;
    ok = false;

    private tc: HTMLCanvasElement;
    private tcx: CanvasRenderingContext2D | null;
    readonly gmc: HTMLCanvasElement;
    private gmx: CanvasRenderingContext2D | null;
    private gmi: ImageData | null;

    constructor() {
        this.tc = document.createElement('canvas');
        this.tc.width = this.gw;
        this.tc.height = this.gh;
        this.tcx = this.tc.getContext('2d', { willReadFrequently: true });

        this.gmc = document.createElement('canvas');
        this.gmc.width = this.gw;
        this.gmc.height = this.gh;
        this.gmx = this.gmc.getContext('2d');
        this.gmi = this.gmx ? this.gmx.createImageData(this.gw, this.gh) : null;
    }

    run(
        sourceCanvas: HTMLCanvasElement,
        hasBackground: boolean,
        settings: VisualizerSettings,
        isLite: boolean,
        getEffectColor: (idx: number, t: number, dr?: boolean) => string,
    ): void {
        let needed = settings.fxctr === 'objek';
        for (let i = 18; i < 25; i++) {
            if (settings.fx[i]?.on) {
                needed = true;
            }
        }
        if (!needed || !hasBackground || !this.tcx) {
            this.tot = 0;
            return;
        }
        this.fr++;
        if (this.fr % (isLite ? 3 : 2)) {
            return;
        }

        const bloom = Boolean(settings.fx[18]?.on);
        this.tcx.drawImage(sourceCanvas, 0, 0, this.gw, this.gh);
        const data = this.tcx.getImageData(0, 0, this.gw, this.gh).data;

        let mx = 0.001;
        for (let i = 0; i < this.n; i++) {
            const lum = (data[i * 4] * 0.299 + data[i * 4 + 1] * 0.587 + data[i * 4 + 2] * 0.114) / 255;
            if (lum > mx) {
                mx = lum;
            }
        }

        let pal: Array<[number, number, number]> | null = null;
        if (bloom && settings.fx[18]?.mode !== 'asli') {
            pal = [];
            for (let i = 0; i < 12; i++) {
                pal.push(cssColorToRgbTuple(getEffectColor(18, i / 11)));
            }
        }

        let acc = 0;
        let sx = 0;
        let sy = 0;
        let sxx = 0;
        let syy = 0;
        const gd = this.gmi?.data;

        for (let i = 0; i < this.n; i++) {
            const r = data[i * 4];
            const g1 = data[i * 4 + 1];
            const b1 = data[i * 4 + 2];
            const lum = (r * 0.299 + g1 * 0.587 + b1 * 0.114) / 255;
            const ln = lum / mx;
            const sat = (Math.max(r, g1, b1) - Math.min(r, g1, b1)) / 255;
            const w = Math.pow(clamp((ln - 0.5) / 0.5, 0, 1), 2) * (0.3 + sat);
            const x = i % this.gw;
            const y = (i / this.gw) | 0;

            acc += w;
            this.cum[i] = acc;
            this.rgb[i * 3] = r;
            this.rgb[i * 3 + 1] = g1;
            this.rgb[i * 3 + 2] = b1;
            sx += w * x;
            sy += w * y;
            sxx += w * x * x;
            syy += w * y * y;

            if (bloom && gd) {
                const f = clamp((ln - 0.45) * 2.2, 0, 1);
                let rr: number;
                let gg: number;
                let bb: number;
                if (pal) {
                    const p = pal[Math.min(11, Math.floor((x / this.gw) * 12))];
                    const k2 = lum * f * 1.6;
                    rr = p[0] * k2;
                    gg = p[1] * k2;
                    bb = p[2] * k2;
                } else {
                    rr = r * f * 1.35;
                    gg = g1 * f * 1.35;
                    bb = b1 * f * 1.35;
                }
                gd[i * 4] = rr > 255 ? 255 : rr;
                gd[i * 4 + 1] = gg > 255 ? 255 : gg;
                gd[i * 4 + 2] = bb > 255 ? 255 : bb;
                gd[i * 4 + 3] = 255;
            }
        }

        if (bloom && this.gmx && this.gmi) {
            this.gmx.putImageData(this.gmi, 0, 0);
        }

        this.tot = acc > 0.5 ? acc : 0;
        let tx = 0.5;
        let ty = 0.5;
        let sp = 0.25;
        if (this.tot > 0) {
            const mx2 = sx / acc;
            const my2 = sy / acc;
            tx = (mx2 + 0.5) / this.gw;
            ty = (my2 + 0.5) / this.gh;
            sp =
                (Math.sqrt(Math.max(0, sxx / acc - mx2 * mx2)) / this.gw +
                    Math.sqrt(Math.max(0, syy / acc - my2 * my2)) / this.gh) /
                2;
        }
        this.cx += (tx - this.cx) * 0.25;
        this.cy += (ty - this.cy) * 0.25;
        this.sp += (sp - this.sp) * 0.2;
        this.ok = true;
    }

    pickPoint(W: number, H: number): { x: number; y: number; c: string | null } {
        const R = Math.random;
        if (!(this.tot > 0)) {
            return { x: W * (0.5 + (R() - 0.5) * 0.3), y: H * (0.5 + (R() - 0.5) * 0.3), c: null };
        }
        const r = R() * this.tot;
        let lo = 0;
        let hi = this.n - 1;
        while (lo < hi) {
            const m = (lo + hi) >> 1;
            if (this.cum[m] >= r) hi = m;
            else lo = m + 1;
        }
        const ix = lo % this.gw;
        const iy = (lo / this.gw) | 0;
        const r3 = lo * 3;
        const rr = this.rgb[r3];
        const gg = this.rgb[r3 + 1];
        const bb = this.rgb[r3 + 2];
        const sc = 255 / Math.max(rr, gg, bb, 1);
        const q = (v: number) => Math.min(255, Math.round((v * sc) / 51) * 51);
        return {
            x: ((ix + R()) / this.gw) * W,
            y: ((iy + R()) / this.gh) * H,
            c: `rgb(${q(rr)},${q(gg)},${q(bb)})`,
        };
    }

    center(W: number, H: number, mode: 'objek' | 'tengah'): { x: number; y: number } {
        return mode === 'objek' && this.tot > 0 ? { x: this.cx * W, y: this.cy * H } : { x: W / 2, y: H / 2 };
    }
}

export interface SpectrumDrawParams {
    style: SpectrumStyle;
    mode: SpectrumColorMode;
    c1: string;
    c2: string;
    n: number;
    bh: number;
    bw: number;
    sens: number;
    area: { x: number; y: number; w: number; h: number };
    hue: number;
    bass: number;
    freqData: Uint8Array;
    waveData: Uint8Array;
    rndPalette: string[];
}

export function spectrumBarColor(
    i: number,
    n: number,
    v: number,
    mode: SpectrumColorMode,
    c1: string,
    c2: string,
    hue: number,
    rndPalette: string[],
): string {
    if (mode === 'solid') return c1;
    if (mode === 'rainbow') return `hsl(${((i / n) * 360 + hue) % 360},90%,${50 + v * 20}%)`;
    if (mode === 'random') {
        if (!rndPalette[i]) rndPalette[i] = `hsl(${Math.random() * 360},90%,60%)`;
        return rndPalette[i];
    }
    return mixHexRgb(c1, c2, i / Math.max(1, n));
}

export function drawSpectrumToOffscreen(bx: CanvasRenderingContext2D, W: number, H: number, p: SpectrumDrawParams): void {
    bx.clearRect(0, 0, W, H);
    const R = p.area;
    const sens = p.sens / 100;

    if (p.style === 'wave') {
        const grad = bx.createLinearGradient(R.x, 0, R.x + R.w, 0);
        if (p.mode === 'solid') {
            grad.addColorStop(0, p.c1);
            grad.addColorStop(1, p.c1);
        } else if (p.mode === 'rainbow') {
            for (let i = 0; i <= 5; i++) {
                grad.addColorStop(i / 5, `hsl(${(i * 60 + p.hue) % 360},90%,60%)`);
            }
        } else if (p.mode === 'random') {
            if (!p.rndPalette[0]) p.rndPalette[0] = `hsl(${Math.random() * 360},90%,60%)`;
            if (!p.rndPalette[1]) p.rndPalette[1] = `hsl(${Math.random() * 360},90%,60%)`;
            grad.addColorStop(0, p.rndPalette[0]);
            grad.addColorStop(1, p.rndPalette[1]);
        } else {
            grad.addColorStop(0, p.c1);
            grad.addColorStop(1, p.c2);
        }

        bx.save();
        bx.lineWidth = Math.max(2, 4 * (H / 720));
        bx.strokeStyle = grad;
        bx.beginPath();
        const len = p.waveData.length || 1;
        for (let i = 0; i < len; i++) {
            const x = R.x + (i / len) * R.w;
            const y = R.y + R.h / 2 + ((p.waveData[i] - 128) / 128) * R.h * 0.4 * sens;
            if (i === 0) bx.moveTo(x, y);
            else bx.lineTo(x, y);
        }
        bx.stroke();
        bx.restore();
        return;
    }

    if (p.style === 'circle') {
        const Mn = Math.min(R.w, R.h);
        const cx = R.x + R.w / 2;
        const cy = R.y + R.h / 2;
        const baseR = Mn * 0.2 + p.bass * Mn * 0.05;
        for (let i = 0; i < p.n; i++) {
            const idx = Math.floor(Math.pow(i / p.n, 1.6) * p.freqData.length * 0.6);
            const v = Math.min(1, (p.freqData[idx] ?? 0) / 255 * sens);
            const ang = (i / p.n) * Math.PI * 2 - Math.PI / 2;
            const len = (v * Mn * 0.28 * p.bh) / 100;
            bx.strokeStyle = spectrumBarColor(i, p.n, v, p.mode, p.c1, p.c2, p.hue, p.rndPalette);
            bx.lineWidth = Math.max(1, ((Math.min(R.w, Mn * 1.78) / p.n) * 0.75 * p.bw) / 100);
            bx.lineCap = 'round';
            bx.beginPath();
            bx.moveTo(cx + Math.cos(ang) * baseR, cy + Math.sin(ang) * baseR);
            bx.lineTo(cx + Math.cos(ang) * (baseR + len + 4), cy + Math.sin(ang) * (baseR + len + 4));
            bx.stroke();
        }
        return;
    }

    const mirror = p.style === 'mirror';
    const slot = R.w / p.n;
    const bw = (slot * p.bw) / 100;
    const hs = p.bh / 100;
    for (let i = 0; i < p.n; i++) {
        const idx = Math.floor(Math.pow(i / p.n, 1.6) * p.freqData.length * 0.6);
        const v = Math.min(1, (p.freqData[idx] ?? 0) / 255 * sens);
        let h = Math.max(2, v * R.h * (mirror ? 0.4 : 0.75) * hs);
        h = Math.min(h, mirror ? R.h / 2 - 4 : R.h);
        const x = R.x + i * slot + (slot - bw) / 2;
        bx.fillStyle = spectrumBarColor(i, p.n, v, p.mode, p.c1, p.c2, p.hue, p.rndPalette);
        if (mirror) {
            bx.fillRect(x, R.y + R.h / 2 - h, bw, h * 2);
        } else {
            bx.fillRect(x, R.y + R.h - h, bw, h);
        }
    }
}

export function resolveEffectColor(
    slot: EffectSlotConfig,
    settings: VisualizerSettings,
    t: number,
    hue: number,
    drift?: boolean,
): string {
    let m = slot.mode;
    if (m === 'spektrum' && settings.mode === 'rainbow') {
        m = 'rainbow';
    }
    if (m === 'solid') {
        return hexToRgbCss(slot.c1);
    }
    if (m === 'rainbow') {
        return drift
            ? `hsl(${(t * 360 + hue) % 360 | 0},90%,60%)`
            : `hsl(${(Math.floor(t * 12) % 12) * 30},90%,60%)`;
    }
    const q = Math.round(clamp(t, 0, 1) * 5) / 5;
    return m === 'duo' ? mixHexRgb(slot.c1, slot.c2, q) : mixHexRgb(settings.c1, settings.c2, q);
}

export function renderFlare(
    g: CanvasRenderingContext2D,
    W: number,
    H: number,
    settings: VisualizerSettings,
    center: { x: number; y: number },
    bass: number,
): void {
    const k = settings.fl / 100;
    if (!k) return;
    const r = H * (0.25 + bass * 0.6) * k;
    g.save();
    g.globalCompositeOperation = 'lighter';
    const grad = g.createRadialGradient(center.x, center.y, 0, center.x, center.y, r);
    const hexColor = settings.mode === 'solid' ? settings.c1 : settings.c2;
    grad.addColorStop(0, `rgba(255,255,255,${0.5 * bass * k})`);
    grad.addColorStop(0.3, colorToRgba(hexColor, 0.28 * bass * k));
    grad.addColorStop(1, 'rgba(0,0,0,0)');
    g.fillStyle = grad;
    g.fillRect(0, 0, W, H);

    const streak = g.createLinearGradient(0, 0, W, 0);
    streak.addColorStop(0, 'rgba(255,255,255,0)');
    streak.addColorStop(0.5, `rgba(255,255,255,${bass * 0.6 * k})`);
    streak.addColorStop(1, 'rgba(255,255,255,0)');
    g.fillStyle = streak;
    g.fillRect(0, center.y - 2 - bass * 4, W, 4 + bass * 8);
    g.restore();
}
