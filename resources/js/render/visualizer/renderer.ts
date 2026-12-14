import {
    computeLogoAnim,
    drawSpectrumToOffscreen,
    hashRand,
    mixHexRgb,
    ObjectTracker,
    renderFlare,
} from '@/render/visualizer/effects';
import { clamp, isRtlText } from '@/render/visualizer/lyrics';
import { VisualizerEffectsRunner } from '@/render/visualizer/particles';
import {
    TRANSITION_OPTIONS,
    type BgMediaRuntime,
    type DragTarget,
    type ImageLayer,
    type LyricLine,
    type VisualizerSettings,
} from '@/render/visualizer/types';

export interface AudioFrameInput {
    active: boolean;
    freq: Uint8Array;
    wave: Uint8Array;
}

export interface RenderFrameOptions {
    isPlaying: boolean;
    isOffline: boolean;
    showGuides: boolean;
    dragTarget: DragTarget;
    selectedSpLayerIdx: number;
    selectedImgLayerIdx: number;
}

export interface BoxRect {
    x: number;
    y: number;
    w: number;
    h: number;
    cx?: number;
    cy?: number;
}

const FONT_MAP: Record<string, string> = {
    sans: '800 @ system-ui,sans-serif',
    serif: '700 @ Georgia,"Times New Roman",serif',
    naskh: '700 @ "Noto Naskh Arabic","Amiri","Traditional Arabic","Geeza Pro",serif',
    script: 'italic 700 @ "Segoe Script","Brush Script MT","Lucida Handwriting",cursive',
    poster: '900 @ Impact,"Arial Narrow","Roboto Condensed",sans-serif',
};

const LYRIC_STYLES = ['pop', 'slide', 'rotate', 'wave', 'zoom', 'letters', 'flip', 'stack', 'neon', 'tulis'] as const;
const LYRIC_POSITIONS = ['c', 't', 'b', 'tl', 'tr', 'bl', 'br'] as const;
const ALL_TRANSITIONS = TRANSITION_OPTIONS.map((x) => x[0]);

export function trimImageTransparentMargins(img: HTMLImageElement): { cl: number; cr: number; ct: number; cb: number } | null {
    const nw = img.naturalWidth;
    const nh = img.naturalHeight;
    if (!nw || !nh) return null;

    const k = Math.min(1, 1000 / Math.max(nw, nh));
    const w = Math.max(1, Math.round(nw * k));
    const h = Math.max(1, Math.round(nh * k));
    const c = document.createElement('canvas');
    c.width = w;
    c.height = h;
    const x = c.getContext('2d', { willReadFrequently: true });
    if (!x) return null;

    x.drawImage(img, 0, 0, w, h);
    let data: Uint8ClampedArray;
    try {
        data = x.getImageData(0, 0, w, h).data;
    } catch {
        return null;
    }

    let x0 = w;
    let x1 = -1;
    let y0 = h;
    let y1 = -1;
    for (let j = 0; j < h; j++) {
        for (let i = 0; i < w; i++) {
            if (data[(j * w + i) * 4 + 3] > 12) {
                if (i < x0) x0 = i;
                if (i > x1) x1 = i;
                if (j < y0) y0 = j;
                if (j > y1) y1 = j;
            }
        }
    }

    if (x1 < 0 || (x0 <= 0 && y0 <= 0 && x1 >= w - 1 && y1 >= h - 1)) {
        return null;
    }

    return {
        cl: Math.max(0, ((x0 - 1) / w) * 100),
        cr: Math.max(0, ((w - 2 - x1) / w) * 100),
        ct: Math.max(0, ((y0 - 1) / h) * 100),
        cb: Math.max(0, ((h - 2 - y1) / h) * 100),
    };
}

export class VisualizerCanvasEngine {
    readonly cv: HTMLCanvasElement;
    readonly g: CanvasRenderingContext2D;
    readonly bc: HTMLCanvasElement;
    readonly bx: CanvasRenderingContext2D;
    readonly gc: HTMLCanvasElement;
    readonly gx: CanvasRenderingContext2D;
    readonly tracker = new ObjectTracker();
    readonly fxRunner = new VisualizerEffectsRunner();

    W = 1280;
    H = 720;
    ema = 16;
    lite = false;
    hue = 0;
    tick = 0;
    bass = 0;
    prevBass = 0;
    mid = 0;
    treble = 0;
    prevTreble = 0;
    rndPalette: string[] = [];

    titleBox: BoxRect | null = null;
    logoBox: BoxRect | null = null;
    playerBox: BoxRect | null = null;

    private layoutCache = new Map<string, unknown>();

    constructor(canvas: HTMLCanvasElement) {
        this.cv = canvas;
        const ctx = canvas.getContext('2d', { alpha: false });
        if (!ctx) throw new Error('Canvas 2D context unavailable');
        this.g = ctx;

        this.bc = document.createElement('canvas');
        this.gc = document.createElement('canvas');
        this.bx = this.bc.getContext('2d')!;
        this.gx = this.gc.getContext('2d')!;
        this.resize(canvas.width || 1280, canvas.height || 720);
    }

    resize(w: number, h: number): void {
        this.W = w;
        this.H = h;
        this.cv.width = w;
        this.cv.height = h;
        this.bc.width = w;
        this.bc.height = h;
        this.gc.width = Math.max(1, Math.ceil(w / 6));
        this.gc.height = Math.max(1, Math.ceil(h / 6));
        this.layoutCache.clear();
        this.rndPalette = [];
    }

    resetForOffline(): void {
        this.fxRunner.reset();
        this.rndPalette = [];
        this.lite = false;
        this.bass = 0;
        this.prevBass = 0;
        this.mid = 0;
        this.treble = 0;
        this.prevTreble = 0;
        this.tick = 0;
        this.hue = 0;
    }

    clearLayoutCache(): void {
        this.layoutCache.clear();
    }

    private isLite(settings: VisualizerSettings): boolean {
        return settings.ql === 'lite' || (settings.ql === 'auto' && this.lite);
    }

    private compositeSpectrum(): void {
        const g = this.g;
        this.gx.clearRect(0, 0, this.gc.width, this.gc.height);
        this.gx.drawImage(this.bc, 0, 0, this.gc.width, this.gc.height);
        g.drawImage(this.bc, 0, 0);
        if (!this.lite) {
            g.save();
            g.globalCompositeOperation = 'lighter';
            g.globalAlpha = 0.6;
            g.imageSmoothingEnabled = true;
            g.drawImage(this.gc, 0, 0, this.W, this.H);
            g.restore();
        }
    }

    getSpectrumArea(settings: VisualizerSettings, spLayerIdx = -1): BoxRect {
        const q = spLayerIdx >= 0 ? settings.spl[spLayerIdx] : null;
        const k = Math.max(this.W, this.H) / 1280;
        const L = ((q ? q.sL : settings.sL) || 0) * k;
        const R = ((q ? q.sR : settings.sR) || 0) * k;
        const T = ((q ? q.sT : settings.sT) || 0) * k;
        const B = ((q ? q.sB : settings.sB) || 0) * k;
        return { x: L, y: T, w: Math.max(20, this.W - L - R), h: Math.max(20, this.H - T - B) };
    }

    getLyricArea(settings: VisualizerSettings): BoxRect {
        const kx = this.W / 1280;
        const ky = this.H / 720;
        const l = (settings.lmL || 0) * kx;
        const r = (settings.lmR || 0) * kx;
        const t = (settings.lmT || 0) * ky;
        const b = (settings.lmB || 0) * ky;
        return { x: l, y: t, w: Math.max(40, this.W - l - r), h: Math.max(40, this.H - t - b) };
    }

    getSafeZoneRect(): BoxRect & { v: boolean } {
        if (this.H > this.W) {
            return {
                x: this.W * 0.05,
                y: this.H * 0.12,
                w: this.W * (1 - 0.05 - 0.15),
                h: this.H * (1 - 0.12 - 0.22),
                v: true,
            };
        }
        const cw = Math.min(this.W, (this.H * 9) / 16);
        return { x: (this.W - cw) / 2, y: 0, w: cw, h: this.H, v: false };
    }

    imageLayerFullRect(l: ImageLayer): BoxRect {
        const w = (this.W * l.w) / 100;
        const nh = l.img?.naturalHeight || 1;
        const nw = l.img?.naturalWidth || 1;
        const h = (w * nh) / nw;
        return { x: (this.W * l.x) / 100 - w / 2, y: (this.H * l.y) / 100 - h / 2, w, h };
    }

    imageLayerBoxRect(l: ImageLayer): BoxRect {
        const F = this.imageLayerFullRect(l);
        return {
            x: F.x + (F.w * l.cl) / 100,
            y: F.y + (F.h * l.ct) / 100,
            w: F.w * (1 - (l.cl + l.cr) / 100),
            h: F.h * (1 - (l.ct + l.cb) / 100),
        };
    }

    renderFrame(
        timeSec: number,
        durationSec: number,
        dtMs: number,
        audio: AudioFrameInput,
        settings: VisualizerSettings,
        bgMedia: BgMediaRuntime[],
        logoImg: HTMLImageElement | null,
        imgLayers: ImageLayer[],
        lyrics: LyricLine[],
        opts: RenderFrameOptions,
    ): void {
        const g = this.g;
        const K = clamp(dtMs / 16.67, 0.05, 4);
        if (!opts.isOffline) {
            this.ema = this.ema * 0.97 + dtMs * 0.03;
            if (this.ema > 26) this.lite = true;
        }
        const liteMode = this.isLite(settings);
        if (settings.ql === 'full') this.lite = false;

        g.setTransform(1, 0, 0, 1, 0, 0);
        g.globalAlpha = 1;
        g.globalCompositeOperation = 'source-over';
        g.shadowBlur = 0;

        const hasBg = this.drawBackground(timeSec, durationSec, settings, bgMedia, opts.isPlaying && !opts.isOffline);
        this.tracker.run(this.cv, hasBg, settings, liteMode, (idx, t, dr) => {
            const slot = settings.fx[idx];
            if (!slot) return 'rgb(255,255,255)';
            let m = slot.mode;
            if (m === 'spektrum' && settings.mode === 'rainbow') m = 'rainbow';
            if (m === 'solid') return slot.c1;
            if (m === 'rainbow') {
                return dr
                    ? `hsl(${(t * 360 + this.hue) % 360 | 0},90%,60%)`
                    : `hsl(${(Math.floor(t * 12) % 12) * 30},90%,60%)`;
            }
            const q = Math.round(clamp(t, 0, 1) * 5) / 5;
            return m === 'duo' ? mixHexRgb(slot.c1, slot.c2, q) : mixHexRgb(settings.c1, settings.c2, q);
        });

        if (!hasBg) {
            g.fillStyle = '#07070a';
            g.fillRect(0, 0, this.W, this.H);
        }

        this.drawImageLayers('bg', timeSec, durationSec, imgLayers, settings);

        if (!audio.active) {
            this.drawImageLayers('mid', timeSec, durationSec, imgLayers, settings);
            const hasLyricsPreview = settings.lon && lyrics.length > 0;
            if (hasLyricsPreview) {
                const previewT = !opts.isPlaying && timeSec <= lyrics[0].t + 0.05 ? lyrics[0].t + 0.6 : timeSec;
                this.drawLyricsSafe(previewT, durationSec || 60, settings, lyrics, liteMode);
            }
            if (!hasBg) {
                g.fillStyle = hasLyricsPreview ? 'rgba(255,255,255,0.45)' : 'rgba(255,255,255,0.75)';
                g.font = `600 ${(hasLyricsPreview ? 16 : 24) * (this.H / 720)}px system-ui,sans-serif`;
                g.textAlign = 'center';
                g.textBaseline = 'middle';
                g.fillText('Pilih file audio / musik & tekan Putar', this.W / 2, hasLyricsPreview ? this.H * 0.9 : this.H / 2);
            }
            this.drawTitleAndLogo(timeSec, settings, logoImg);
            this.drawImageLayers('top', timeSec, durationSec, imgLayers, settings);
            this.drawProgressBar(timeSec, durationSec, settings, liteMode);
            if (opts.showGuides && !opts.isOffline) {
                this.drawGuides(timeSec, durationSec, settings, imgLayers, opts);
            }
            return;
        }

        // Multi-band energy calculation
        const sens = settings.sens / 100;
        let b = 0;
        for (let i = 0; i < 10; i++) b += audio.freq[i] ?? 0;
        this.bass = Math.min(1, (b / 10 / 255) * sens);

        let m = 0;
        for (let i = 10; i < 60; i++) m += audio.freq[i] ?? 0;
        this.mid = Math.min(1, (m / 50 / 255) * sens * 1.4);

        let tr = 0;
        for (let i = 60; i < 260; i++) tr += audio.freq[i] ?? 0;
        this.treble = Math.min(1, (tr / 200 / 255) * sens * 3);
        const trebleBeat = this.treble - this.prevTreble > 0.08;
        this.prevTreble = this.treble;

        const beat = this.bass > 0.72 && this.bass - this.prevBass > 0.06;
        this.prevBass = this.bass;

        this.hue += 0.5 * K;
        this.tick += K;

        this.fxRunner.renderBasic(g, this.W, this.H, settings, this.bass, trebleBeat, K, this.tick, this.hue, liteMode);
        this.fxRunner.renderAdvanced(
            g,
            this.W,
            this.H,
            settings,
            this.tracker,
            { bass: this.bass, mid: this.mid, treble: this.treble, beat, trebleBeat },
            K,
            this.tick,
            this.hue,
            liteMode,
        );

        if (settings.mode === 'random' && beat) {
            this.rndPalette = [];
        }

        if (settings.spon) {
            drawSpectrumToOffscreen(this.bx, this.W, this.H, {
                style: settings.style,
                mode: settings.mode,
                c1: settings.c1,
                c2: settings.c2,
                n: settings.n,
                bh: settings.bh,
                bw: settings.bw,
                sens: settings.sens,
                area: this.getSpectrumArea(settings),
                hue: this.hue,
                bass: this.bass,
                freqData: audio.freq,
                waveData: audio.wave,
                rndPalette: this.rndPalette,
            });
            this.compositeSpectrum();
        }

        for (let idx = 0; idx < settings.spl.length; idx++) {
            const q = settings.spl[idx];
            if (!q.on) continue;
            drawSpectrumToOffscreen(this.bx, this.W, this.H, {
                style: q.style,
                mode: q.mode,
                c1: q.c1,
                c2: q.c2,
                n: q.n,
                bh: q.bh,
                bw: q.bw,
                sens: q.sens,
                area: this.getSpectrumArea(settings, idx),
                hue: this.hue,
                bass: this.bass,
                freqData: audio.freq,
                waveData: audio.wave,
                rndPalette: this.rndPalette,
            });
            g.save();
            g.globalAlpha = clamp(q.op / 100, 0, 1);
            this.compositeSpectrum();
            g.restore();
        }

        const center = this.tracker.center(this.W, this.H, settings.fxctr);
        renderFlare(g, this.W, this.H, settings, center, this.bass);
        this.fxRunner.renderBeatParticles(g, center, settings, beat, K);

        this.drawImageLayers('mid', timeSec, durationSec, imgLayers, settings);
        this.drawTitleAndLogo(timeSec, settings, logoImg);
        this.drawLyricsSafe(timeSec, durationSec, settings, lyrics, liteMode);
        this.drawImageLayers('top', timeSec, durationSec, imgLayers, settings);
        this.drawProgressBar(timeSec, durationSec, settings, liteMode);

        if (opts.showGuides && !opts.isOffline) {
            this.drawGuides(timeSec, durationSec, settings, imgLayers, opts);
        }
    }

    private drawMediaFrame(
        b: BgMediaRuntime,
        timeSec: number,
        segDur: number,
        settings: VisualizerSettings,
        al: number,
        ox: number,
        oy: number,
        sc: number,
        clip?: ((g: CanvasRenderingContext2D) => void) | number | null,
    ): void {
        const el = b.el;
        if (!el) return;
        const w = b.v ? (el as HTMLVideoElement).videoWidth : (el as HTMLImageElement).naturalWidth;
        const h = b.v ? (el as HTMLVideoElement).videoHeight : (el as HTMLImageElement).naturalHeight;
        if (!w || !h || (b.v && (el as HTMLVideoElement).readyState < 2)) return;

        let dx = ox;
        let dy = oy;
        let scaleMul = 1;

        if (!b.v && settings.kbm !== 'off') {
            const st = settings.kbs / 100;
            const u0 = clamp((timeSec - ((b.sl || 0) * segDur - (b.kt || 0))) / (segDur + (b.kt || 0)), 0, 1);
            const u = u0 * u0 * (3 - 2 * u0);
            const choices = ['zi', 'zo', 'pl', 'pr', 'pu', 'pd'];
            const md = settings.kbm === 'acak' ? b.kbm || (b.kbm = choices[Math.floor(Math.random() * choices.length)]) : settings.kbm;
            if (md === 'zi') scaleMul = 1 + st * u;
            else if (md === 'zo') scaleMul = 1 + st * (1 - u);
            else {
                scaleMul = 1 + st;
                const d = (0.5 - u) * st;
                if (md === 'pl') dx += d * this.W;
                else if (md === 'pr') dx -= d * this.W;
                else if (md === 'pu') dy += d * this.H;
                else dy -= d * this.H;
            }
        }

        const k = Math.max(this.W / w, this.H / h) * sc * scaleMul;
        const g = this.g;
        g.save();
        g.globalAlpha = al;
        if (typeof clip === 'function') {
            g.beginPath();
            clip(g);
            g.clip();
        } else if (clip != null) {
            g.beginPath();
            g.rect(0, 0, clip, this.H);
            g.clip();
        }
        g.drawImage(el, (this.W - w * k) / 2 + dx, (this.H - h * k) / 2 + dy, w * k, h * k);
        g.restore();
    }

    private drawBackground(
        timeSec: number,
        durationSec: number,
        settings: VisualizerSettings,
        bg: BgMediaRuntime[],
        shouldPlayVideos: boolean,
    ): boolean {
        if (!bg.length) return false;
        const N = bg.length;
        const dur = Number.isFinite(durationSec) && durationSec > 0 ? durationSec : N * 10;
        const fit = settings.bgm === 'fit';
        const D = Math.max(2, fit ? dur / N : settings.bgd);
        const Tg = Math.min(settings.bgt, D / 2);

        let idx = Math.floor(timeSec / D);
        idx = fit ? Math.min(idx, N - 1) : idx % N;
        const T = Math.min(bg[idx].td || Tg, D / 2);
        const loc = timeSec - Math.floor(timeSec / D) * D;
        const nx = fit ? (idx < N - 1 ? idx + 1 : -1) : (idx + 1) % N;
        const p = nx >= 0 && N > 1 ? clamp((loc - (D - T)) / T, 0, 1) : 0;

        bg.forEach((b, j) => {
            if (!b.v || !b.el) return;
            const vid = b.el as HTMLVideoElement;
            const need = shouldPlayVideos && (j === idx || (p > 0 && j === nx));
            if (need && !b.act) {
                vid.currentTime = 0;
                vid.play().catch(() => {});
            }
            if (!need && b.act) vid.pause();
            b.act = need;
        });

        const g = this.g;
        g.fillStyle = '#000';
        g.fillRect(0, 0, this.W, this.H);

        const A = bg[idx];
        A.sl = fit ? idx : Math.floor(timeSec / D);
        if (p <= 0 || nx < 0) {
            this.drawMediaFrame(A, timeSec, D, settings, 1, 0, 0, 1, null);
        } else {
            const B = bg[nx];
            B.sl = A.sl + 1;
            B.kt = T;
            let x = A.tx && A.tx !== 'global' ? A.tx : settings.bgx;
            if (x === 'acak') x = ALL_TRANSITIONS[Math.floor(hashRand(idx * 5 + 2) * ALL_TRANSITIONS.length)];

            const hyp = Math.hypot(this.W, this.H) / 2;
            const clipDraw = (fn: (gg: CanvasRenderingContext2D) => void) => {
                this.drawMediaFrame(A, timeSec, D, settings, 1, 0, 0, 1, null);
                this.drawMediaFrame(B, timeSec, D, settings, 1, 0, 0, 1, fn);
            };

            if (x === 'fade') {
                this.drawMediaFrame(A, timeSec, D, settings, 1, 0, 0, 1, null);
                this.drawMediaFrame(B, timeSec, D, settings, p, 0, 0, 1, null);
            } else if (x === 'slide') {
                this.drawMediaFrame(A, timeSec, D, settings, 1, -p * this.W, 0, 1, null);
                this.drawMediaFrame(B, timeSec, D, settings, 1, this.W - p * this.W, 0, 1, null);
            } else if (x === 'slideup') {
                this.drawMediaFrame(A, timeSec, D, settings, 1, 0, -p * this.H, 1, null);
                this.drawMediaFrame(B, timeSec, D, settings, 1, 0, this.H - p * this.H, 1, null);
            } else if (x === 'pushR') {
                this.drawMediaFrame(A, timeSec, D, settings, 1, p * this.W, 0, 1, null);
                this.drawMediaFrame(B, timeSec, D, settings, 1, -this.W + p * this.W, 0, 1, null);
            } else if (x === 'pushD') {
                this.drawMediaFrame(A, timeSec, D, settings, 1, 0, p * this.H, 1, null);
                this.drawMediaFrame(B, timeSec, D, settings, 1, 0, -this.H + p * this.H, 1, null);
            } else if (x === 'circle') {
                clipDraw((gg) => gg.arc(this.W / 2, this.H / 2, p * hyp, 0, 7));
            } else if (x === 'diamond') {
                clipDraw((gg) => {
                    const r = p * hyp * 1.45;
                    gg.moveTo(this.W / 2, this.H / 2 - r);
                    gg.lineTo(this.W / 2 + r, this.H / 2);
                    gg.lineTo(this.W / 2, this.H / 2 + r);
                    gg.lineTo(this.W / 2 - r, this.H / 2);
                    gg.closePath();
                });
            } else if (x === 'clock') {
                clipDraw((gg) => {
                    gg.moveTo(this.W / 2, this.H / 2);
                    gg.arc(this.W / 2, this.H / 2, hyp * 1.1, -Math.PI / 2, -Math.PI / 2 + p * Math.PI * 2);
                    gg.closePath();
                });
            } else if (x === 'split') {
                clipDraw((gg) => gg.rect((this.W / 2) * (1 - p), 0, this.W * p, this.H));
            } else if (x === 'splitv') {
                clipDraw((gg) => gg.rect(0, (this.H / 2) * (1 - p), this.W, this.H * p));
            } else if (x === 'blinds') {
                clipDraw((gg) => {
                    for (let k = 0; k < 10; k++) gg.rect((k * this.W) / 10, 0, (this.W / 10) * p + 1, this.H);
                });
            } else if (x === 'hblinds') {
                clipDraw((gg) => {
                    for (let k = 0; k < 8; k++) gg.rect(0, (k * this.H) / 8, this.W, (this.H / 8) * p + 1);
                });
            } else if (x === 'flash' || x === 'fadeblack') {
                const col = x === 'flash' ? '#fff' : '#000';
                if (p < 0.5) {
                    this.drawMediaFrame(A, timeSec, D, settings, 1, 0, 0, 1, null);
                    g.fillStyle = col;
                    g.globalAlpha = p * 2;
                    g.fillRect(0, 0, this.W, this.H);
                    g.globalAlpha = 1;
                } else {
                    this.drawMediaFrame(B, timeSec, D, settings, 1, 0, 0, 1, null);
                    g.fillStyle = col;
                    g.globalAlpha = 2 - p * 2;
                    g.fillRect(0, 0, this.W, this.H);
                    g.globalAlpha = 1;
                }
            } else if (x === 'blur' && 'filter' in g) {
                g.filter = `blur(${(p * 26 * this.H) / 720}px)`;
                this.drawMediaFrame(A, timeSec, D, settings, 1, 0, 0, 1, null);
                g.filter = `blur(${((1 - p) * 26 * this.H) / 720}px)`;
                this.drawMediaFrame(B, timeSec, D, settings, p, 0, 0, 1, null);
                g.filter = 'none';
            } else if (x === 'spin') {
                this.drawMediaFrame(A, timeSec, D, settings, 1, 0, 0, 1, null);
                g.save();
                g.translate(this.W / 2, this.H / 2);
                g.rotate((1 - p) * -0.7);
                const k = 0.55 + 0.45 * p;
                g.scale(k, k);
                g.translate(-this.W / 2, -this.H / 2);
                this.drawMediaFrame(B, timeSec, D, settings, p, 0, 0, 1, null);
                g.restore();
            } else if (x === 'glitch') {
                this.drawMediaFrame(A, timeSec, D, settings, 1, 0, 0, 1, null);
                const bands = 12;
                const fr = Math.floor(p * 24);
                for (let k = 0; k < bands; k++) {
                    if (hashRand(k * 3.1 + fr * 7.7) < p * 1.15) {
                        this.drawMediaFrame(
                            B,
                            timeSec,
                            D,
                            settings,
                            1,
                            (hashRand(k + fr) - 0.5) * 120 * (1 - p),
                            0,
                            1,
                            (gg) => gg.rect(0, (k * this.H) / bands, this.W, this.H / bands + 1),
                        );
                    }
                }
                if (p > 0.97) this.drawMediaFrame(B, timeSec, D, settings, 1, 0, 0, 1, null);
            } else if (x === 'zoom') {
                this.drawMediaFrame(A, timeSec, D, settings, 1, 0, 0, 1 + p * 0.6, null);
                this.drawMediaFrame(B, timeSec, D, settings, p, 0, 0, 1.5 - p * 0.5, null);
            } else {
                this.drawMediaFrame(A, timeSec, D, settings, 1, 0, 0, 1, null);
                this.drawMediaFrame(B, timeSec, D, settings, 1, 0, 0, 1, this.W * p);
            }
        }

        g.fillStyle = `rgba(0,0,0,${settings.bgo / 100})`;
        g.fillRect(0, 0, this.W, this.H);
        return true;
    }

    private drawImageLayers(
        zOrder: 'bg' | 'mid' | 'top',
        timeSec: number,
        durationSec: number,
        layers: ImageLayer[],
        settings: VisualizerSettings,
    ): void {
        if (!layers.length) return;
        const d = Number.isFinite(durationSec) && durationSec > 0 ? durationSec : 1e9;
        for (const l of layers) {
            if (l.z !== zOrder || !l.on || !l.img?.naturalWidth) continue;
            const end = l.t1 == null ? d : l.t1;
            if (timeSec < l.t0 || timeSec > end) continue;
            let al = 1;
            if (l.fd > 0) {
                if (l.t0 > 0.01) al = Math.min(al, (timeSec - l.t0) / l.fd);
                if (end < d - 0.01) al = Math.min(al, (end - timeSec) / l.fd);
            }
            this.putImageLayer(l, al * (l.op / 100), timeSec, settings);
        }
    }

    private putImageLayer(l: ImageLayer, al: number, timeSec: number, _settings: VisualizerSettings): void {
        if (!l.img?.naturalWidth) return;
        const F = this.imageLayerFullRect(l);
        const nw = l.img.naturalWidth;
        const nh = l.img.naturalHeight;
        const fx = 1 - (l.cl + l.cr) / 100;
        const fy = 1 - (l.ct + l.cb) / 100;
        if (fx <= 0 || fy <= 0) return;

        const bw = F.w * fx;
        const bh = F.h * fy;
        const anim = l.an === 'bass' ? { s: 1 + (l.ak / 100) * 0.5 * this.bass, r: 0, dy: 0, sx: 1 } : computeLogoAnim(l.an, l.as, l.ak, timeSec);
        const g = this.g;
        g.save();
        g.globalAlpha = clamp(al, 0, 1);
        g.translate(F.x + (F.w * l.cl) / 100 + bw / 2, F.y + (F.h * l.ct) / 100 + bh / 2 + anim.dy * bh);
        g.rotate((l.rot * Math.PI) / 180 + anim.r);
        g.scale(anim.s * anim.sx, anim.s);
        g.drawImage(l.img, (nw * l.cl) / 100, (nh * l.ct) / 100, nw * fx, nh * fy, -bw / 2, -bh / 2, bw, bh);
        g.restore();
    }

    private drawTitleAndLogo(timeSec: number, settings: VisualizerSettings, logoImg: HTMLImageElement | null): void {
        const S = this.H / 720;
        const g = this.g;
        this.titleBox = null;
        this.logoBox = null;

        if (logoImg && logoImg.naturalWidth > 0) {
            const w = (this.W * settings.lgs) / 100;
            const h = (w * logoImg.naturalHeight) / logoImg.naturalWidth;
            const m = this.W * 0.03;
            const q = settings.lgp;
            const x = q === 'custom' ? (this.W * settings.lgx) / 100 - w / 2 : q[1] === 'r' ? this.W - w - m : m;
            const y = q === 'custom' ? (this.H * settings.lgy) / 100 - h / 2 : q[0] === 'b' ? this.H - h - m : m;
            const A =
                settings.lga === 'bass'
                    ? { s: 1 + (settings.lgk / 100) * 0.5 * this.bass, r: 0, dy: 0, sx: 1 }
                    : computeLogoAnim(settings.lga, settings.lgv, settings.lgk, timeSec);
            g.save();
            g.translate(x + w / 2, y + h / 2 + A.dy * h);
            g.rotate(A.r);
            g.scale(A.s * A.sx, A.s);
            g.drawImage(logoImg, -w / 2, -h / 2, w, h);
            g.restore();
            this.logoBox = { x, y, w, h };
        }

        if (settings.tm === 'off') return;
        const t1 = settings.tt1.trim();
        const t2 = settings.tt2.trim();
        if (!t1 && !t2) return;

        const al = settings.tm === 'intro' ? (timeSec < 1 ? timeSec : clamp(11 - timeSec, 0, 1)) : 1;
        if (al <= 0) return;

        const tp = settings.tp;
        const sz = settings.ts * S;
        const custom = tp === 'custom';
        const left = !custom && (tp === 'tl' || tp === 'bl');
        const right = !custom && tp === 'tr';
        const x = custom ? (this.W * settings.tpx) / 100 : left ? this.W * 0.05 : right ? this.W * 0.95 : this.W / 2;
        let y = custom ? (this.H * settings.tpy) / 100 : tp[0] === 't' ? this.H * 0.09 : tp[0] === 'b' ? this.H * 0.9 : this.H / 2;
        if (t2 && !custom && tp[0] === 'b') y -= sz * 0.8;

        let tw = 0;
        g.save();
        g.globalAlpha = al;
        g.textAlign = left ? 'left' : right ? 'right' : 'center';
        g.textBaseline = 'middle';
        g.shadowColor = settings.lc;
        g.shadowBlur = 24 * S;
        if (t1) {
            const rtl = isRtlText(t1);
            g.direction = rtl ? 'rtl' : 'ltr';
            g.font = this.fontSpec('', 0, sz, rtl, settings);
            tw = Math.max(tw, Math.min(this.W * 0.9, g.measureText(t1).width));
            g.fillStyle = '#fff';
            g.fillText(t1, x, y, this.W * 0.9);
        }
        if (t2) {
            const rtl = isRtlText(t2);
            g.direction = rtl ? 'rtl' : 'ltr';
            g.font = this.fontSpec('', 0, sz * 0.5, rtl, settings);
            tw = Math.max(tw, Math.min(this.W * 0.9, g.measureText(t2).width));
            g.shadowBlur = 10 * S;
            g.fillStyle = settings.lc;
            g.fillText(t2, x, y + sz * 0.8, this.W * 0.9);
        }
        g.restore();
        const bx = left ? x : right ? x - tw : x - tw / 2;
        this.titleBox = { x: bx - sz * 0.15, y: y - sz * 0.65, w: tw + sz * 0.3, h: t2 ? sz * 1.85 : sz * 1.3, cx: bx + tw / 2, cy: y };
    }

    private fontSpec(sty: string, idx: number, fs: number, rtl: boolean, settings: VisualizerSettings): string {
        let k = settings.ft;
        if (rtl) k = 'naskh';
        else if (sty === 'stack') k = 'sans';
        else if (sty === 'neon') k = idx % 2 ? 'script' : 'serif';
        else if (sty === 'tulis') k = 'script';
        const template = sty === 'stack' ? FONT_MAP.poster : FONT_MAP[k] || FONT_MAP.sans;
        return template.replace('@', `${fs}px`);
    }

    private layoutWords(text: string, fs: number, maxW: number, sty: string, rtl: boolean, settings: VisualizerSettings) {
        const key = [text, fs, maxW, sty, rtl, settings.ft].join('|');
        const hit = this.layoutCache.get(key) as { items: Array<{ w: string; wd: number; idx: number; r: number; x: number; f: string }>; nr: number; rw: number[] } | undefined;
        if (hit) return hit;
        if (this.layoutCache.size > 200) this.layoutCache.clear();

        const rows = [0];
        const items: Array<{ w: string; wd: number; idx: number; r: number; x: number; f: string }> = [];
        let r = 0;
        let cx = 0;
        text.split(/\s+/).forEach((rawWord, idx) => {
            const w = sty === 'stack' ? rawWord.toUpperCase() : rawWord;
            this.g.font = this.fontSpec(sty, idx, fs, rtl, settings);
            const wd = this.g.measureText(w).width;
            const sp = this.g.measureText(' ').width;
            if (items.length && (sty === 'stack' || cx + sp + wd > maxW)) {
                r++;
                cx = 0;
                rows[r] = 0;
            }
            const it = { w, wd, idx, r, x: cx ? cx + sp : 0, f: this.g.font };
            cx = it.x + wd;
            rows[r] = cx;
            items.push(it);
        });
        const out = { items, nr: r + 1, rw: rows };
        this.layoutCache.set(key, out);
        return out;
    }

    private wrapTranslation(text: string, fs: number, maxW: number, rtl: boolean, settings: VisualizerSettings) {
        const key = 'T2|' + [text, fs, maxW, rtl, settings.ft].join('|');
        const hit = this.layoutCache.get(key) as
            | { lines: Array<{ tokens: Array<{ t: string; gold: boolean }>; w: number }>; f: string; w: number[] }
            | undefined;
        if (hit) return hit;

        const tokens: Array<{ t: string; gold: boolean }> = [];
        for (const chunk of text.split(/(\*\*[^*]+\*\*)/g)) {
            if (!chunk) continue;
            const isGold = chunk.startsWith('**') && chunk.endsWith('**') && chunk.length > 4;
            const body = isGold ? chunk.slice(2, -2) : chunk;
            for (const word of body.split(/\s+/)) {
                if (word) tokens.push({ t: word, gold: isGold });
            }
        }

        this.g.save();
        this.g.font = this.fontSpec('', 0, fs, rtl, settings);
        const lines: Array<{ tokens: Array<{ t: string; gold: boolean }>; w: number }> = [];
        let curTokens: Array<{ t: string; gold: boolean }> = [];
        let curText = '';

        for (const tok of tokens) {
            const candidate = curText ? `${curText} ${tok.t}` : tok.t;
            if (curText && this.g.measureText(candidate).width > maxW) {
                lines.push({ tokens: curTokens, w: this.g.measureText(curText).width });
                curTokens = [tok];
                curText = tok.t;
            } else {
                curTokens.push(tok);
                curText = candidate;
            }
        }
        if (curText) {
            lines.push({ tokens: curTokens, w: this.g.measureText(curText).width });
        }
        const widths = lines.map((ln) => ln.w);
        const f = this.g.font;
        this.g.restore();
        const out = { lines, w: widths, f };
        this.layoutCache.set(key, out);
        return out;
    }

    private drawLyricsSafe(
        timeSec: number,
        durationSec: number,
        settings: VisualizerSettings,
        lyrics: LyricLine[],
        liteMode: boolean,
    ): void {
        try {
            this.drawLyrics(timeSec, durationSec, settings, lyrics, liteMode);
        } catch {
            // Reset stack cleanly and fall back to simple caption rendering.
            for (let i = 0; i < 16; i++) this.g.restore();
            this.g.setTransform(1, 0, 0, 1, 0, 0);
            this.g.globalAlpha = 1;
            this.g.globalCompositeOperation = 'source-over';
            this.g.shadowBlur = 0;
            this.g.direction = 'ltr';
        }
    }

    private drawLyrics(
        timeSec: number,
        durationSec: number,
        settings: VisualizerSettings,
        lyrics: LyricLine[],
        liteMode: boolean,
    ): void {
        if (!settings.lon || !lyrics.length) return;
        const ct = timeSec + settings.off;
        const fs0 = (settings.fs * this.H) / 720;
        let i = -1;
        for (let k = 0; k < lyrics.length; k++) {
            if (lyrics[k].t <= ct) i = k;
            else break;
        }
        const A = this.getLyricArea(settings);
        const acx = A.x + A.w / 2;
        const g = this.g;

        const smallHint = (line: LyricLine | undefined, y: number, al: number, fs: number) => {
            if (!line) return;
            g.save();
            g.font = `700 ${fs * 0.45}px system-ui,sans-serif`;
            g.textAlign = 'center';
            g.globalAlpha = al;
            g.fillStyle = '#fff';
            g.shadowColor = '#000';
            g.shadowBlur = 8;
            g.fillText(line.x, acx, y, A.w);
            g.restore();
        };

        const nx = lyrics[i + 1];
        const rem = nx ? nx.t - ct : 9;
        if (nx && settings.cds !== 'off' && rem > 0 && rem <= 3.2 && (i < 0 ? nx.t >= 4 : nx.t - lyrics[i].t >= settings.cdg)) {
            const yc = A.y + A.h * 0.46;
            const c = settings.lc;
            const al = clamp((3.2 - rem) / 0.2, 0, 1);
            const y = yc - fs0 * 1.1;
            if (settings.lrows !== 1) smallHint(nx, yc, 0.6 * al, fs0 * 1.6);
            g.save();
            g.shadowColor = c;
            g.shadowBlur = liteMode ? 4 : (18 * this.H) / 720;
            if (settings.cds === 'angka') {
                const n = clamp(Math.ceil(rem), 1, 3);
                const fr = n - rem;
                const k = 1.45 - 0.45 * Math.min(1, fr * 3);
                g.globalAlpha = al * (1 - clamp((fr - 0.75) / 0.25, 0, 1));
                g.translate(acx, y);
                g.scale(k, k);
                g.font = `800 ${fs0 * 1.2}px system-ui,sans-serif`;
                g.textAlign = 'center';
                g.textBaseline = 'middle';
                g.lineJoin = 'round';
                g.lineWidth = fs0 * 0.12;
                g.strokeStyle = 'rgba(0,0,0,.7)';
                g.strokeText(String(n), 0, 0);
                g.fillStyle = c;
                g.fillText(String(n), 0, 0);
            } else {
                for (let j = 0; j < 3; j++) {
                    const v = clamp(rem - j, 0, 1);
                    const x = acx + (1 - j) * fs0 * 0.75;
                    const r = fs0 * 0.17;
                    g.globalAlpha = al * 0.3;
                    g.fillStyle = '#fff';
                    g.shadowBlur = 0;
                    g.beginPath();
                    g.arc(x, y, r * 0.55, 0, 7);
                    g.fill();
                    if (v > 0) {
                        g.globalAlpha = al * Math.min(1, v * 2);
                        g.shadowBlur = liteMode ? 4 : (18 * this.H) / 720;
                        g.fillStyle = c;
                        g.beginPath();
                        g.arc(x, y, r * (0.55 + 0.45 * v) * (1 + this.bass * 0.15), 0, 7);
                        g.fill();
                    }
                }
            }
            g.restore();
            return;
        }

        if (i < 0) {
            if (settings.lrows !== 1) smallHint(lyrics[0], A.y + A.h * 0.46, 0.6, fs0 * 1.6);
            return;
        }

        const cur = lyrics[i];
        const t = cur.t;
        const e = lyrics[i + 1] ? lyrics[i + 1].t : Math.min(durationSec || t + 5, t + 5);
        const dm = settings.dr;
        const rtl = dm === 'rtl' || (dm === 'auto' && isRtlText(cur.x));
        let sty: string = settings.ls;
        let pp: string = cur.p || settings.lp;
        if (sty === 'acak') sty = LYRIC_STYLES[Math.floor(hashRand(i * 7 + 1) * LYRIC_STYLES.length)];
        if (pp === 'acak') pp = LYRIC_POSITIONS[Math.floor(hashRand(i * 13 + 5) * LYRIC_POSITIONS.length)];
        if (rtl && sty === 'letters') sty = 'pop';

        const hal = settings.lal;
        const ax = hal !== 'auto' ? hal : /l/.test(pp) ? 'l' : /r/.test(pp) ? 'r' : 'c';
        const av = pp[0] === 't' ? 't' : pp[0] === 'b' ? 'b' : 'm';
        const nw = cur.x.split(/\s+/).length;
        const fz = (fs0 * (cur.z || 100)) / 100;
        const fs = sty === 'stack' ? Math.min(fz * 1.5, (A.h * 0.958) / (nw * 1.15)) : fz;
        const ly = this.layoutWords(cur.x, fs, hal !== 'auto' ? A.w : ax === 'c' ? A.w * 0.98 : A.w * 0.625, sty, rtl, settings);
        const lh = fs * 1.25;
        const trx = settings.tron && cur.tr ? cur.tr : '';
        const tfs = (fs0 * settings.trs) / 100;
        const tl = trx ? this.wrapTranslation(trx, tfs, hal !== 'auto' || ax === 'c' ? A.w : A.w * 0.625, isRtlText(trx), settings) : null;
        const trH = tl ? tl.lines.length * tfs * 1.3 + fs * 0.15 : 0;
        const top =
            av === 't'
                ? A.y + lh / 2
                : av === 'm'
                  ? A.y + A.h * 0.46 - ((ly.nr - 1) * lh) / 2 - trH / 2
                  : A.y + A.h - lh / 2 - (ly.nr - 1) * lh - trH;

        const drawPlate = (x: number, y: number, w: number, h: number, r: number, al: number) => {
            g.save();
            const rr = Math.min(r, w / 2, h / 2);
            g.beginPath();
            g.moveTo(x + rr, y);
            g.arcTo(x + w, y, x + w, y + h, rr);
            g.arcTo(x + w, y + h, x, y + h, rr);
            g.arcTo(x, y + h, x, y, rr);
            g.arcTo(x, y, x + w, y, rr);
            g.closePath();
            g.clip();
            if (settings.lbgb && !liteMode && 'filter' in g) {
                const m = (24 * this.H) / 720;
                const sx = Math.max(0, x - m);
                const sy = Math.max(0, y - m);
                const sw = Math.min(this.W, x + w + m) - sx;
                const sh = Math.min(this.H, y + h + m) - sy;
                if (sw > 0 && sh > 0) {
                    g.globalAlpha = al;
                    g.filter = `blur(${(12 * this.H) / 720}px)`;
                    g.drawImage(this.cv, sx, sy, sw, sh, sx, sy, sw, sh);
                    g.filter = 'none';
                }
            }
            g.globalAlpha = al * (settings.lbgo / 100);
            g.fillStyle = settings.lbgc;
            g.fillRect(x, y, w, h);
            g.restore();
        };

        if (settings.lbg === 'area') {
            drawPlate(A.x, A.y, A.w, A.h, fs * 0.35, 1);
        } else if (settings.lbg === 'teks') {
            const mw = Math.max(...ly.rw, ...(tl ? tl.w : [0]));
            const pd = fs * 0.4;
            const x0 = ax === 'l' ? A.x : ax === 'r' ? A.x + A.w - mw : A.x + (A.w - mw) / 2;
            const y0 = top - lh / 2 - pd * 0.5;
            drawPlate(x0 - pd, y0, mw + pd * 2, (ly.nr - 1) * lh + lh + trH + pd, fs * 0.35, clamp((ct - t) / 0.25, 0, 1));
        }

        if (ax === 'c' && sty !== 'stack') {
            if (settings.lrows >= 3) smallHint(lyrics[i - 1], top - fs * 1.1, 0.35, fs);
            if (settings.lrows >= 2) smallHint(lyrics[i + 1], top + (ly.nr - 1) * lh + fs * 1.2 + trH, 0.5, fs);
        }

        const dur = Math.max(0.3, Math.min(e - t, Math.max(1.2, cur.x.length * 0.11)));
        const p = (ct - t) / dur;
        const tot = cur.x.length + ly.items.length;
        const eob = (v: number) => {
            const c = 1.70158;
            return 1 + (c + 1) * Math.pow(v - 1, 3) + c * Math.pow(v - 1, 2);
        };
        const clipRect = (w: number, full: boolean, wd: number) => {
            g.beginPath();
            g.rect(rtl ? wd - w - (full ? 8 : 0) : -8, -fs, w + 8 + (full ? 8 : 0), fs * 2);
            g.clip();
        };

        let cum = 0;
        g.textBaseline = 'middle';
        g.textAlign = 'left';
        g.direction = rtl ? 'rtl' : 'ltr';

        ly.items.forEach((it) => {
            const s0 = cum / tot;
            cum += it.w.length + 1;
            const s1 = cum / tot;
            const wp = clamp((p - s0) / Math.max(0.0001, s1 - s0), 0, 1);

            let wc: string;
            const lcm = settings.lcm;
            const nWords = ly.items.length;
            if (lcm === 'solid') wc = settings.lc;
            else if (lcm === 'gradient') wc = mixHexRgb(settings.lc, settings.lc2, nWords > 1 ? it.idx / (nWords - 1) : 0);
            else if (lcm === 'spectrum') wc = mixHexRgb(settings.c1, settings.c2, nWords > 1 ? it.idx / (nWords - 1) : 0);
            else if (lcm === 'rainbow') wc = `hsl(${((it.idx / Math.max(1, nWords)) * 360 + this.hue) % 360},90%,60%)`;
            else if (lcm === 'random') wc = `hsl(${(hashRand(i * 31 + it.idx) * 360) | 0},90%,60%)`;
            else wc = [settings.lc, '#fff', '#aaa'][it.idx % 3];

            let en = sty === 'fade' ? clamp((ct - t) / 0.45, 0, 1) : clamp((ct - t - it.idx * (sty === 'stack' ? 0.18 : 0.07)) / 0.4, 0, 1);
            const rv = sty === 'tulis' ? clamp((ct - t - it.idx * 0.25) / 0.8, 0, 1) : 1;
            if (sty === 'tulis' || sty === 'letters') en = 1;

            const rl = ax === 'l' ? A.x : ax === 'r' ? A.x + A.w - ly.rw[it.r] : A.x + (A.w - ly.rw[it.r]) / 2;
            const x0 = rtl ? rl + ly.rw[it.r] - it.x - it.wd : rl + it.x;
            const y = top + it.r * lh;

            g.save();
            g.translate(x0 + it.wd / 2, y);
            g.globalAlpha = sty === 'neon' ? en * (0.85 + 0.15 * Math.sin(ct * 40 + it.idx)) : en;
            if (sty === 'pop' || sty === 'neon') {
                const k = eob(en);
                g.scale(k, k);
            } else if (sty === 'slide') {
                g.translate(0, (1 - en) * 70);
            } else if (sty === 'rotate') {
                g.rotate((1 - en) * -0.6);
                const k = 0.4 + 0.6 * en;
                g.scale(k, k);
            } else if (sty === 'wave') {
                g.translate(0, (1 - en) * 40 + Math.sin(ct * 5 + it.idx * 0.8) * fs * 0.12 * (0.4 + this.bass));
            } else if (sty === 'zoom') {
                const k = 1 + (1 - en) * 2.5;
                g.scale(k, k);
            } else if (sty === 'flip') {
                g.scale(1, Math.max(0.01, eob(en)));
            } else if (sty === 'stack') {
                g.translate((1 - en) * this.W * 0.3 * (it.idx % 2 ? 1 : -1), 0);
            }
            if (wp > 0 && wp < 1 && sty !== 'fade') {
                const k = 1.06 + this.bass * 0.12;
                g.scale(k, k);
            }
            g.translate(-it.wd / 2, 0);
            g.font = it.f;
            g.lineJoin = 'round';
            g.lineWidth = fs * 0.12;
            g.strokeStyle = 'rgba(0,0,0,.7)';

            const paintTxt = (fill: boolean) => {
                if (sty !== 'letters') {
                    if (fill) g.fillText(it.w, 0, 0);
                    else g.strokeText(it.w, 0, 0);
                    return;
                }
                for (let c = 0; c < it.w.length; c++) {
                    const ec = clamp((ct - t - it.idx * 0.07 - c * 0.05) / 0.35, 0, 1);
                    const cx = g.measureText(it.w.slice(0, c)).width;
                    g.save();
                    g.globalAlpha = ec;
                    g.translate(cx, (1 - eob(ec)) * -fs * 0.9);
                    if (fill) g.fillText(it.w[c], 0, 0);
                    else g.strokeText(it.w[c], 0, 0);
                    g.restore();
                }
            };

            g.save();
            if (sty === 'tulis') clipRect(it.wd * rv, rv >= 1, it.wd);
            paintTxt(false);
            g.fillStyle = sty === 'fade' ? '#ffffff' : 'rgba(255,255,255,.55)';
            paintTxt(true);
            if (wp > 0 && sty !== 'fade') {
                g.save();
                clipRect(it.wd * wp, wp >= 1, it.wd);
                g.shadowColor = wc;
                g.shadowBlur = liteMode ? 6 : 22 + (sty === 'neon' ? 20 + this.bass * 30 : 0);
                g.fillStyle = wc;
                paintTxt(true);
                g.restore();
            }
            g.restore();

            if (rv > 0 && rv < 1) {
                g.save();
                clipRect(Math.min(it.wd, it.wd * rv + it.wd * 0.35), false, it.wd);
                g.setLineDash([5, 7]);
                g.lineWidth = 2;
                g.strokeStyle = wc;
                paintTxt(false);
                g.restore();
            }
            g.restore();
        });

        if (tl) {
            const te = clamp((ct - t) / 0.4, 0, 1);
            const ty0 = top + (ly.nr - 1) * lh + lh / 2 + fs * 0.15 + tfs * 0.65;
            const tx0 = ax === 'l' ? A.x : ax === 'r' ? A.x + A.w : acx;
            const trRtl = isRtlText(trx);
            g.save();
            g.globalAlpha = te;
            g.font = tl.f;
            g.direction = trRtl ? 'rtl' : 'ltr';
            g.textBaseline = 'middle';
            g.lineJoin = 'round';
            g.lineWidth = tfs * 0.14;
            g.strokeStyle = 'rgba(0,0,0,.78)';

            if (trRtl) {
                g.textAlign = ax === 'l' ? 'left' : ax === 'r' ? 'right' : 'center';
                tl.lines.forEach((ln, j) => {
                    const y = ty0 + j * tfs * 1.3;
                    const txt = ln.tokens.map((tok) => tok.t).join(' ');
                    g.fillStyle = ln.tokens.some((tok) => tok.gold) ? settings.lc : settings.trc;
                    g.strokeText(txt, tx0, y);
                    g.fillText(txt, tx0, y);
                });
            } else {
                g.textAlign = 'left';
                const spaceW = g.measureText(' ').width;
                tl.lines.forEach((ln, j) => {
                    const y = ty0 + j * tfs * 1.3;
                    let cursorX = ax === 'l' ? tx0 : ax === 'r' ? tx0 - ln.w : tx0 - ln.w / 2;
                    ln.tokens.forEach((tok, tidx) => {
                        g.fillStyle = tok.gold ? settings.lc : settings.trc;
                        g.strokeText(tok.t, cursorX, y);
                        g.fillText(tok.t, cursorX, y);
                        cursorX += g.measureText(tok.t).width + (tidx < ln.tokens.length - 1 ? spaceW : 0);
                    });
                });
            }
            g.restore();
        }
        g.direction = 'ltr';
    }

    private drawRoundedRect(x: number, y: number, w: number, h: number, r: number): void {
        const rr = Math.max(0, Math.min(r, w / 2, h / 2));
        const g = this.g;
        g.beginPath();
        g.moveTo(x + rr, y);
        g.arcTo(x + w, y, x + w, y + h, rr);
        g.arcTo(x + w, y + h, x, y + h, rr);
        g.arcTo(x, y + h, x, y, rr);
        g.arcTo(x, y, x + w, y, rr);
        g.closePath();
    }

    private drawProgressBar(timeSec: number, durationSec: number, settings: VisualizerSettings, liteMode: boolean): void {
        this.playerBox = null;
        if (settings.pb === 'off') return;
        const ok = Number.isFinite(durationSec) && durationSec > 0;
        if (!ok && settings.pb !== 'card') return;

        const S = Math.max(this.W, this.H) / 1280;
        const p = ok ? clamp(timeSec / durationSec, 0, 1) : 0;
        const cm = settings.pbc;
        const c1 = cm === 'lirik' ? settings.lc : cm === 'putih' ? '#ffffff' : cm === 'biru' ? '#1e9bff' : settings.c1;
        const c2 = cm === 'lirik' ? settings.lc2 : cm === 'putih' ? '#ffffff' : cm === 'biru' ? '#4fc3ff' : settings.c2;
        const fmtTime = (t: number) => {
            const mm = Math.floor(t / 60);
            return `${mm}:${String(Math.floor(t - mm * 60)).padStart(2, '0')}`;
        };
        const g = this.g;
        g.save();

        if (settings.pb === 'card') {
            const light = settings.pbm === 'light';
            const w = (this.W * settings.pbw) / 100;
            const h = settings.pbk * S;
            const x = (this.W * settings.pbx) / 100 - w / 2;
            const y = (this.H * settings.pby) / 100 - h / 2;
            const cy = y + h / 2;
            const op = settings.pbo / 100;
            const fg = light ? '#1b2330' : '#ffffff';
            const fg2 = light ? 'rgba(27,35,48,.6)' : 'rgba(255,255,255,.65)';

            this.playerBox = { x, y, w, h };
            g.shadowColor = 'rgba(0,0,0,.45)';
            g.shadowBlur = 18 * S;
            g.shadowOffsetY = 4 * S;
            this.drawRoundedRect(x, y, w, h, h * 0.22);
            g.fillStyle = light ? `rgba(255,255,255,${op})` : `rgba(13,16,22,${op})`;
            g.fill();
            g.shadowColor = 'transparent';
            g.shadowBlur = 0;
            g.shadowOffsetY = 0;
            g.lineWidth = Math.max(1, S);
            g.strokeStyle = light ? 'rgba(0,0,0,.1)' : 'rgba(255,255,255,.12)';
            g.stroke();

            let xl = x + h * 0.2;
            let xr = x + w - h * 0.2;
            if (settings.pbi && w > h * 4) {
                const b = h * 0.6;
                const u = b * 0.11;
                const nx = xl + b / 2 - u * 0.5;
                this.drawRoundedRect(xl, cy - b / 2, b, b, b * 0.22);
                g.fillStyle = light ? '#e2e8f2' : '#1d2838';
                g.fill();
                g.fillStyle = fg;
                g.strokeStyle = fg;
                g.lineCap = 'round';
                g.lineJoin = 'round';
                g.beginPath();
                g.ellipse(nx - u * 1.3, cy + u * 1.7, u * 0.95, u * 0.7, -0.3, 0, 7);
                g.fill();
                g.beginPath();
                g.ellipse(nx + u * 1.5, cy + u * 1.2, u * 0.95, u * 0.7, -0.3, 0, 7);
                g.fill();
                g.lineWidth = u * 0.5;
                g.beginPath();
                g.moveTo(nx - u * 0.5, cy + u * 1.6);
                g.lineTo(nx - u * 0.5, cy - u * 1.6);
                g.lineTo(nx + u * 2.3, cy - u * 2.1);
                g.lineTo(nx + u * 2.3, cy + u * 1.1);
                g.stroke();
                g.lineWidth = u * 0.9;
                g.beginPath();
                g.moveTo(nx - u * 0.5, cy - u * 1.2);
                g.lineTo(nx + u * 2.3, cy - u * 1.7);
                g.stroke();
                xl += b + h * 0.28;

                const r = h * 0.25;
                const q = h * 0.09;
                const ccx = xr - r - h * 0.34;
                g.fillStyle = light ? '#d7dce6' : '#3b4049';
                g.beginPath();
                g.arc(ccx, cy, r, 0, 7);
                g.fill();
                const bw = r * 0.22;
                const bh = r * 0.85;
                g.fillStyle = fg;
                g.fillRect(ccx - bw * 1.6, cy - bh / 2, bw, bh);
                g.fillRect(ccx + bw * 0.6, cy - bh / 2, bw, bh);
                const tri = (tx: number, dir: number) => {
                    g.beginPath();
                    g.moveTo(tx, cy - q);
                    g.lineTo(tx + dir * q * 1.1, cy);
                    g.lineTo(tx, cy + q);
                    g.closePath();
                    g.fill();
                };
                g.fillStyle = fg2;
                tri(ccx + r + h * 0.1, 1);
                tri(ccx + r + h * 0.2, 1);
                tri(ccx - r - h * 0.1, -1);
                tri(ccx - r - h * 0.2, -1);
                xr = ccx - r - h * 0.2 - q * 1.1 - h * 0.24;
            } else {
                xl += h * 0.12;
                xr -= h * 0.12;
            }

            if (settings.pbt) {
                const s1 = fmtTime(timeSec);
                const s2 = fmtTime(ok ? durationSec : 0);
                g.font = `600 ${h * 0.26}px system-ui,sans-serif`;
                g.textBaseline = 'middle';
                g.fillStyle = fg;
                g.textAlign = 'left';
                g.fillText(s1, xl, cy);
                xl += g.measureText(s1).width + h * 0.22;
                g.textAlign = 'right';
                g.fillText(s2, xr, cy);
                xr -= g.measureText(s2).width + h * 0.22;
            }

            const th = Math.max(2, h * 0.07);
            const tw = Math.max(4, xr - xl);
            const kr = h * 0.1;
            g.fillStyle = light ? 'rgba(0,0,0,.15)' : 'rgba(255,255,255,.2)';
            this.drawRoundedRect(xl, cy - th / 2, tw, th, th / 2);
            g.fill();
            const gr = g.createLinearGradient(xl, 0, xl + tw, 0);
            gr.addColorStop(0, c1);
            gr.addColorStop(1, c2);
            if (p > 0) {
                g.fillStyle = gr;
                this.drawRoundedRect(xl, cy - th / 2, Math.max(th, tw * p), th, th / 2);
                g.fill();
            }
            g.shadowColor = 'rgba(0,0,0,.4)';
            g.shadowBlur = 6 * S;
            g.fillStyle = '#fff';
            g.beginPath();
            g.arc(xl + tw * p, cy, kr, 0, 7);
            g.fill();
            if (light) {
                g.shadowColor = 'transparent';
                g.shadowBlur = 0;
                g.lineWidth = Math.max(1, kr * 0.35);
                g.strokeStyle = gr;
                g.stroke();
            }
            g.restore();
            return;
        }

        const h = settings.pbh * S;
        const y = settings.pb === 't' ? 0 : this.H - h;
        g.fillStyle = 'rgba(255,255,255,.16)';
        g.fillRect(0, y, this.W, h);
        const gr = g.createLinearGradient(0, 0, this.W, 0);
        gr.addColorStop(0, c1);
        gr.addColorStop(1, c2);
        g.fillStyle = gr;
        g.shadowColor = c2;
        g.shadowBlur = liteMode ? 0 : 10 * S;
        g.fillRect(0, y, this.W * p, h);
        if (settings.pbt) {
            g.shadowColor = '#000';
            g.shadowBlur = 6 * S;
            g.fillStyle = '#fff';
            g.font = `600 ${16 * S}px system-ui,sans-serif`;
            g.textAlign = 'right';
            g.textBaseline = settings.pb === 't' ? 'top' : 'bottom';
            g.fillText(`${fmtTime(timeSec)} / ${fmtTime(durationSec)}`, this.W - this.W * 0.02, settings.pb === 't' ? h + 6 * S : y - 6 * S);
        }
        g.restore();
    }

    private drawGuides(
        timeSec: number,
        durationSec: number,
        settings: VisualizerSettings,
        layers: ImageLayer[],
        opts: RenderFrameOptions,
    ): void {
        const g = this.g;
        const k = Math.max(this.W, this.H) / 1280;
        const drawBox = (R: BoxRect, strokeColor: string, fillColor: string, txt: string, bottomText: boolean, noHandles = false) => {
            const hs = 9 * k;
            g.save();
            g.setLineDash([10 * k, 6 * k]);
            g.lineWidth = 2 * k;
            g.strokeStyle = strokeColor;
            g.fillStyle = fillColor;
            g.fillRect(R.x, R.y, R.w, R.h);
            g.strokeRect(R.x, R.y, R.w, R.h);
            g.setLineDash([]);
            g.fillStyle = strokeColor;
            if (!noHandles) {
                for (const u of [0, 0.5, 1]) {
                    for (const v of [0, 0.5, 1]) {
                        if (u !== 0.5 || v !== 0.5) {
                            g.fillRect(R.x + R.w * u - hs / 2, R.y + R.h * v - hs / 2, hs, hs);
                        }
                    }
                }
            }
            if (txt) {
                g.font = `${13 * k}px system-ui`;
                g.textAlign = 'left';
                g.textBaseline = bottomText ? 'bottom' : 'top';
                g.fillText(txt, R.x + 8 * k, bottomText ? R.y + R.h - 6 * k : R.y + 6 * k);
            }
            g.restore();
        };

        if (settings.sz9) {
            const R = this.getSafeZoneRect();
            g.save();
            g.fillStyle = 'rgba(255,60,60,.13)';
            g.fillRect(0, 0, this.W, R.y);
            g.fillRect(0, R.y + R.h, this.W, this.H - R.y - R.h);
            g.fillRect(0, R.y, R.x, R.h);
            g.fillRect(R.x + R.w, R.y, this.W - R.x - R.w, R.h);
            g.setLineDash([8 * k, 6 * k]);
            g.lineWidth = 2 * k;
            g.strokeStyle = '#ff5a5a';
            g.strokeRect(R.x, R.y, R.w, R.h);
            g.setLineDash([]);
            g.fillStyle = '#ffb0b0';
            g.font = `${13 * k}px system-ui`;
            g.textAlign = 'center';
            g.textBaseline = 'top';
            g.fillText(R.v ? 'Zona aman Shorts/Reels (perkiraan)' : 'Bingkai potong 9:16', R.x + R.w / 2, R.y + 8 * k, R.w - 16 * k);
            g.restore();
        }

        if (opts.dragTarget === 'spectrum') {
            const q = opts.selectedSpLayerIdx >= 0 ? settings.spl[opts.selectedSpLayerIdx] : null;
            const area = this.getSpectrumArea(settings, opts.selectedSpLayerIdx);
            const label = q
                ? `Spektrum layer ${opts.selectedSpLayerIdx + 2}: kiri ${q.sL} kanan ${q.sR} atas ${q.sT} bawah ${q.sB} px`
                : `Spektrum utama: kiri ${settings.sL} kanan ${settings.sR} atas ${settings.sT} bawah ${settings.sB} px`;
            drawBox(area, '#00e5ff', 'rgba(0,229,255,.08)', label, false);
        } else if (opts.dragTarget === 'lyric') {
            drawBox(
                this.getLyricArea(settings),
                '#ffe14d',
                'rgba(255,225,77,.07)',
                `Area lirik: kiri ${settings.lmL} kanan ${settings.lmR} atas ${settings.lmT} bawah ${settings.lmB} px`,
                true,
            );
        } else if (opts.dragTarget === 'title_logo') {
            if (this.titleBox) drawBox(this.titleBox, '#5cff9a', 'rgba(92,255,154,.08)', '', false, true);
            if (this.logoBox) drawBox(this.logoBox, '#5cff9a', 'rgba(92,255,154,.08)', '', false, true);
        } else if (opts.dragTarget === 'player_card' && this.playerBox) {
            drawBox(this.playerBox, '#4fc3ff', 'rgba(79,195,255,.06)', '', false);
        } else if (opts.dragTarget === 'image_layer') {
            const d = Number.isFinite(durationSec) && durationSec > 0 ? durationSec : 1e9;
            layers.forEach((l, i) => {
                if (!l.img?.naturalWidth) return;
                const visible = l.on && timeSec >= l.t0 && timeSec <= (l.t1 == null ? d : l.t1);
                if (i === opts.selectedImgLayerIdx) {
                    if (!visible) this.putImageLayer(l, 0.35, timeSec, settings);
                    if (l.cl || l.cr || l.ct || l.cb) {
                        const F = this.imageLayerFullRect(l);
                        g.save();
                        g.setLineDash([3 * k, 7 * k]);
                        g.lineWidth = k;
                        g.strokeStyle = 'rgba(255,138,216,.5)';
                        g.strokeRect(F.x, F.y, F.w, F.h);
                        g.restore();
                    }
                    drawBox(
                        this.imageLayerBoxRect(l),
                        '#ff8ad8',
                        'rgba(255,138,216,.05)',
                        `${i + 1}. ${l.n}${visible ? '' : ' (di luar waktu tampil)'}`,
                        false,
                    );
                } else if (visible) {
                    drawBox(this.imageLayerBoxRect(l), '#ff8ad8', 'rgba(0,0,0,0)', String(i + 1), false, true);
                }
            });
        }
    }
}
