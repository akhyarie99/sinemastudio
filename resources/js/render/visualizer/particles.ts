import { clamp } from '@/render/visualizer/lyrics';
import {
    colorToRgba,
    hashRand,
    ObjectTracker,
    resolveEffectColor,
    SpriteCache,
} from '@/render/visualizer/effects';
import type { VisualizerSettings } from '@/render/visualizer/types';

const MATRIX_GLYPHS = [...'ｱｲｳｴｵｶｷｸｹｺｻｼｽｾｿﾀﾁﾂﾃﾄﾅﾆﾇﾈﾉ0123456789'];
const WH = 'rgb(255,255,255)';

interface BasicParticle {
    k: 0 | 1 | 2;
    x: number;
    y: number;
    vx: number;
    vy: number;
    l: number;
    d: number;
    sz: number;
    c: string;
    a: number;
}

interface FlareParticle {
    x: number;
    y: number;
    vx: number;
    vy: number;
    l: number;
    h: number;
}

interface StarItem {
    x: number;
    y: number;
    ph: number;
    sp: number;
    sz: number;
    t: number;
}

interface MatrixCol {
    y: number;
    sp: number;
    t: number;
    ch: string[];
}

export class VisualizerEffectsRunner {
    private fp: BasicParticle[] = [];
    private beatSparks: FlareParticle[] = [];
    private p2: Array<Record<string, unknown>> = [];
    private stars: StarItem[] = [];
    private matrixCols: MatrixCol[] = [];
    private cooldowns: Record<string, number> = {};
    private readonly sprites = new SpriteCache();

    reset(): void {
        this.fp = [];
        this.beatSparks = [];
        this.p2 = [];
        this.stars = [];
        this.matrixCols = [];
        this.cooldowns = {};
    }

    private effectColor(settings: VisualizerSettings, idx: number, t: number, hue: number, drift?: boolean): string {
        const slot = settings.fx[idx];
        if (!slot) return 'rgb(255,255,255)';
        return resolveEffectColor(slot, settings, t, hue, drift);
    }

    private buildBolt(x0: number, y0: number, x1: number, y1: number, disp: number): Array<[number, number]> {
        let pts: Array<[number, number]> = [
            [x0, y0],
            [x1, y1],
        ];
        let d = disp;
        for (let it = 0; it < 6; it++) {
            const next: Array<[number, number]> = [pts[0]];
            for (let i = 1; i < pts.length; i++) {
                const a = pts[i - 1];
                const b = pts[i];
                const dx = b[0] - a[0];
                const dy = b[1] - a[1];
                const len = Math.hypot(dx, dy) || 1;
                const off = (Math.random() - 0.5) * d;
                next.push([(a[0] + b[0]) / 2 - (dy / len) * off, (a[1] + b[1]) / 2 + (dx / len) * off], b);
            }
            pts = next;
            d *= 0.55;
        }
        return pts;
    }

    renderBasic(
        g: CanvasRenderingContext2D,
        W: number,
        H: number,
        settings: VisualizerSettings,
        bass: number,
        trebleBeat: boolean,
        K: number,
        tick: number,
        hue: number,
        isLite: boolean,
    ): void {
        const k = settings.fxi / 100;
        const S = H / 720;
        const R = Math.random;
        const on = (i: number) => Boolean(settings.fx[i]?.on);
        const cnt = [0, 0, 0];
        this.fp.forEach((p) => cnt[p.k]++);

        if (on(0) && cnt[0] < (isLite ? 14 : 34) * k && R() < (0.35 * k + bass * 0.4) * K) {
            this.fp.push({
                k: 0,
                x: R() * W,
                y: H + 60 * S,
                vx: (R() - 0.5) * S,
                vy: -(0.6 + R()) * S,
                l: 1,
                d: 0.004 + R() * 0.004,
                sz: (200 + R() * 250) * S,
                c:
                    R() < 0.5 && settings.fx[0]?.mode === 'spektrum'
                        ? 'rgb(200,200,215)'
                        : this.effectColor(settings, 0, R(), hue),
                a: 0.16,
            });
        }

        if (on(2) && cnt[1] < (isLite ? 8 : 16) * k && R() < K) {
            this.fp.push({
                k: 1,
                x: R() * W,
                y: R() * H,
                vx: (R() - 0.5) * 0.6 * S,
                vy: (R() - 0.5) * 0.6 * S,
                l: 1,
                d: 0.002 + R() * 0.003,
                sz: (50 + R() * 120) * S,
                c: this.effectColor(settings, 2, R(), hue),
                a: 0.4,
            });
        }

        if (on(3)) {
            const count = (R() < k ? 1 : 0) + (bass > 0.6 ? 2 : 0) + (trebleBeat ? 2 : 0);
            for (let i = 0; i < count; i++) {
                this.fp.push({
                    k: 2,
                    x: R() * W,
                    y: H + 10,
                    vx: (R() - 0.5) * 2 * S,
                    vy: -(2 + R() * 4) * S * (1 + bass),
                    l: 1,
                    d: 0.006 + R() * 0.006,
                    sz: (10 + R() * 18) * S,
                    c: this.effectColor(settings, 3, R(), hue),
                    a: 1,
                });
            }
        }

        this.fp = this.fp.filter((p) => p.l > 0 && p.y > -p.sz);
        g.save();
        for (const p of this.fp) {
            p.x += p.vx * K;
            p.y += p.vy * K;
            p.l -= p.d * K;
            if (p.k === 0) {
                p.sz *= Math.pow(1.002, K);
                p.vx += (R() - 0.5) * 0.05 * S * K;
            }
            if (p.k === 2) {
                p.vx += (R() - 0.5) * 0.4 * S * K;
            }
            const al = p.k === 2 ? p.l * (0.6 + 0.4 * R()) : Math.sin(Math.PI * p.l) * p.a * (p.k === 1 ? 0.6 + bass : 1);
            g.globalCompositeOperation = p.k === 0 ? 'screen' : 'lighter';
            g.globalAlpha = clamp(al, 0, 1);
            g.drawImage(this.sprites.get(p.c), p.x - p.sz / 2, p.y - p.sz / 2, p.sz, p.sz);
        }

        if (on(1)) {
            g.globalCompositeOperation = 'lighter';
            g.globalAlpha = 1;
            const rays = isLite ? 4 : 7;
            for (let j = 0; j < rays; j++) {
                const c = this.effectColor(settings, 1, j / 6, hue, true);
                const ang = Math.sin(tick * 0.012 + j * 1.1) * 0.9 + (j - 3) * 0.06;
                const w = W * (0.015 + 0.03 * bass);
                g.save();
                g.translate(W / 2 + (j - 3) * W * 0.03, H * 1.05);
                g.rotate(ang);
                const gr = g.createLinearGradient(0, 0, 0, -H * 1.4);
                gr.addColorStop(0, colorToRgba(c, Math.min(1, (0.1 + bass * 0.35) * k)));
                gr.addColorStop(1, colorToRgba(c, 0));
                g.fillStyle = gr;
                g.beginPath();
                g.moveTo(-w * 0.2, 0);
                g.lineTo(-w * 3, -H * 1.4);
                g.lineTo(w * 3, -H * 1.4);
                g.lineTo(w * 0.2, 0);
                g.fill();
                g.restore();
            }
        }
        g.restore();
    }

    renderAdvanced(
        g: CanvasRenderingContext2D,
        W: number,
        H: number,
        settings: VisualizerSettings,
        tracker: ObjectTracker,
        bands: { bass: number; mid: number; treble: number; beat: boolean; trebleBeat: boolean },
        K: number,
        tick: number,
        hue: number,
        isLite: boolean,
    ): void {
        const S = H / 720;
        const k = settings.fxi / 100;
        const R = Math.random;
        const b = bands.bass;
        const center = tracker.center(W, H, settings.fxctr);
        const cx = center.x;
        const cy = center.y;

        const enabled: boolean[] = [];
        let any = false;
        for (let i = 4; i < 25; i++) {
            enabled[i] = Boolean(settings.fx[i]?.on);
            if (enabled[i]) any = true;
        }
        if (!any) {
            this.p2.length = 0;
            return;
        }

        const k1 = Math.min(1, k + 0.3);
        const efc = (idx: number, t: number) => this.effectColor(settings, idx, t, hue);

        g.save();
        g.globalCompositeOperation = 'lighter';

        if (enabled[17]) {
            const c = efc(17, 0.5 + 0.5 * Math.sin(tick * 0.01));
            const r2 = Math.hypot(W, H) / 2;
            const gr = g.createRadialGradient(cx, cy, r2 * 0.4, cx, cy, r2);
            gr.addColorStop(0, colorToRgba(c, 0));
            gr.addColorStop(1, colorToRgba(c, (0.12 + b * 0.75) * k));
            g.fillStyle = gr;
            g.fillRect(0, 0, W, H);
        }

        if (enabled[12]) {
            const a0 = Math.min(0.7, (0.1 + b * 0.2) * k);
            const n = isLite ? 32 : 56;
            for (let r = 0; r < 3; r++) {
                const y0 = H * (0.1 + r * 0.06);
                const amp = S * (34 + r * 16) * (1 + b * 1.1);
                const c = efc(12, r / 2);
                const yb = y0 + H * 0.26;
                const gr = g.createLinearGradient(0, y0 - amp * 1.4, 0, yb);
                gr.addColorStop(0, colorToRgba(c, a0));
                gr.addColorStop(1, colorToRgba(c, 0));
                g.fillStyle = gr;
                g.beginPath();
                g.moveTo(0, yb);
                for (let i = 0; i <= n; i++) {
                    const x = (i / n) * W;
                    const y =
                        y0 +
                        Math.sin((i / n) * 6 + tick * 0.012 * (1 + r * 0.35) + r * 2) * amp +
                        Math.sin((i / n) * 13 - tick * 0.02 + r) * amp * 0.4;
                    g.lineTo(x, y);
                }
                g.lineTo(W, yb);
                g.closePath();
                g.fill();
            }
        }

        if (enabled[16]) {
            for (let j = 0; j < 4; j++) {
                const c = efc(16, j / 3);
                const ang = Math.sin(tick * 0.015 + j * 1.7) * 0.5 + (j - 1.5) * 0.16;
                const w = W * 0.045;
                const len = H * 1.35;
                g.save();
                g.translate(W * (0.2 + j * 0.2), -H * 0.03);
                g.rotate(ang);
                const gr = g.createLinearGradient(0, 0, 0, len);
                gr.addColorStop(0, colorToRgba(c, (0.2 + b * 0.4) * k));
                gr.addColorStop(1, colorToRgba(c, 0));
                g.fillStyle = gr;
                g.beginPath();
                g.moveTo(-w * 0.2, 0);
                g.lineTo(-w * 1.9, len);
                g.lineTo(w * 1.9, len);
                g.lineTo(w * 0.2, 0);
                g.fill();
                g.restore();
            }
        }

        if (enabled[14]) {
            const N = isLite ? 70 : 130;
            const mr = H * 0.42 * (1 + b * 0.15);
            const rot = tick * 0.008 * (1 + b);
            for (let i = 0; i < N; i++) {
                const t = i / N;
                const an = t * 9 + (i % 3) * 2.094 + rot;
                const r = t * mr + hashRand(i) * 8 * S;
                const x = cx + Math.cos(an) * r;
                const y = cy + Math.sin(an) * r * 0.55;
                const s = (5 + (1 - t) * 16 + b * 8) * S;
                g.globalAlpha = clamp((0.35 + 0.65 * (1 - t)) * k, 0, 1);
                g.drawImage(this.sprites.get(efc(14, t)), x - s / 2, y - s / 2, s, s);
            }
            g.globalAlpha = 1;
        }

        if (enabled[15]) {
            for (let j = 0; j < 2; j++) {
                const y = H * (0.5 + 0.42 * Math.sin(tick * (j ? 0.017 : 0.02) + j * 2));
                const c = efc(15, j);
                const a = Math.min(1, (0.35 + b * 0.5) * k);
                const hh = 34 * S;
                const gr = g.createLinearGradient(0, y - hh, 0, y + hh);
                gr.addColorStop(0, colorToRgba(c, 0));
                gr.addColorStop(0.5, colorToRgba(c, a));
                gr.addColorStop(1, colorToRgba(c, 0));
                g.fillStyle = gr;
                g.fillRect(0, y - hh, W, hh * 2);
                g.fillStyle = colorToRgba(WH, 0.85 * Math.min(1, k));
                g.fillRect(0, y - S, W, 2 * S);
                const sx = W * (0.5 + 0.45 * Math.sin(tick * 0.03 + j * 3));
                const s = 70 * S;
                g.globalAlpha = Math.min(1, 0.5 + b);
                g.drawImage(this.sprites.get(c), sx - s / 2, y - s / 2, s, s);
                g.globalAlpha = 1;
            }
        }

        if (enabled[6]) {
            const NS = isLite ? 50 : 90;
            if (this.stars.length !== NS) {
                this.stars = Array.from({ length: NS }, () => ({
                    x: R(),
                    y: R(),
                    ph: R() * 6.28,
                    sp: 0.02 + R() * 0.05,
                    sz: 0.5 + R() * 1.2,
                    t: R(),
                }));
            }
            g.lineCap = 'round';
            for (const q of this.stars) {
                let a = 0.5 + 0.5 * Math.sin(tick * q.sp + q.ph);
                a = a * a * (0.55 + b * 0.9) * k;
                if (a < 0.03) continue;
                a = Math.min(1, a);
                const c = efc(6, q.t);
                const x = q.x * W;
                const y = q.y * H;
                const z = q.sz * S;
                const ln = z * (6 + a * 18);
                g.globalAlpha = a;
                g.drawImage(this.sprites.get(c), x - z * 10, y - z * 10, z * 20, z * 20);
                g.strokeStyle = c;
                g.lineWidth = 1.4 * S;
                g.beginPath();
                g.moveTo(x - ln, y);
                g.lineTo(x + ln, y);
                g.moveTo(x, y - ln);
                g.lineTo(x, y + ln);
                g.stroke();
                g.drawImage(this.sprites.get(WH), x - z * 3, y - z * 3, z * 6, z * 6);
            }
            g.globalAlpha = 1;
        }

        if (enabled[9]) {
            const fs = 20 * S;
            const cols = Math.ceil(W / fs);
            const tr = isLite ? 8 : 14;
            if (this.matrixCols.length !== cols) {
                this.matrixCols = Array.from({ length: cols }, () => ({
                    y: -R() * H,
                    sp: (2 + R() * 5) * S,
                    t: R(),
                    ch: Array.from({ length: 16 }, () => MATRIX_GLYPHS[Math.floor(R() * MATRIX_GLYPHS.length)]),
                }));
            }
            g.font = `${fs}px monospace`;
            g.textAlign = 'center';
            g.textBaseline = 'middle';
            for (let i = 0; i < cols; i++) {
                const c = this.matrixCols[i];
                c.y += c.sp * K * (1 + b * 0.8);
                if (c.y - tr * fs > H) {
                    c.y = -R() * H * 0.4;
                    c.sp = (2 + R() * 5) * S;
                }
                const col = efc(9, c.t);
                const x = i * fs + fs / 2;
                for (let j = 0; j < tr; j++) {
                    const y = c.y - j * fs;
                    if (y < -fs || y > H + fs) continue;
                    if (R() < 0.02 * K) c.ch[j] = MATRIX_GLYPHS[Math.floor(R() * MATRIX_GLYPHS.length)];
                    g.globalAlpha = clamp((1 - j / tr) * 0.9 * k, 0, 1);
                    g.fillStyle = j === 0 ? '#fff' : col;
                    g.fillText(c.ch[j], x, y);
                }
            }
            g.globalAlpha = 1;
        }

        if (enabled[18] && tracker.ok) {
            g.imageSmoothingEnabled = true;
            g.globalAlpha = Math.min(1, (0.3 + b * 0.8 + (bands.trebleBeat ? 0.12 : 0)) * k);
            g.drawImage(tracker.gmc, 0, 0, W, H);
            const sc = 1.05 + b * 0.08;
            g.globalAlpha = Math.min(1, (0.16 + b * 0.5) * k);
            g.drawImage(tracker.gmc, cx - cx * sc, cy - cy * sc, W * sc, H * sc);
            g.globalAlpha = 1;
        }

        if (enabled[21]) {
            const c1 = efc(21, 0);
            const c2 = efc(21, 1);
            const r = H * (0.28 + tracker.sp * 0.9) * (1 + b * 0.35);
            const gr = g.createRadialGradient(cx, cy, 0, cx, cy, r);
            gr.addColorStop(0, colorToRgba(c1, (0.35 + b * 0.55) * k));
            gr.addColorStop(0.45, colorToRgba(c2, (0.12 + b * 0.25) * k));
            gr.addColorStop(1, colorToRgba(c2, 0));
            g.fillStyle = gr;
            g.fillRect(0, 0, W, H);
            const nr = isLite ? 8 : 14;
            const rot = tick * 0.004 * (1 + bands.mid);
            g.save();
            g.translate(cx, cy);
            for (let i = 0; i < nr; i++) {
                const ln = r * (1.6 + bands.mid * 1.2);
                const w = 0.12 * (1 + b * 0.5);
                g.save();
                g.rotate(rot + (i / nr) * 6.2832);
                const gg = g.createLinearGradient(0, 0, ln, 0);
                gg.addColorStop(0, colorToRgba(c1, (0.18 + bands.mid * 0.4) * k));
                gg.addColorStop(1, colorToRgba(c1, 0));
                g.fillStyle = gg;
                g.beginPath();
                g.moveTo(0, 0);
                g.lineTo(ln, -ln * w * 0.3);
                g.lineTo(ln, ln * w * 0.3);
                g.closePath();
                g.fill();
                g.restore();
            }
            g.restore();
        }

        if (enabled[22]) {
            const y = cy + Math.sin(tick * 0.01) * H * 0.02;
            const hh = (5 + b * 16 + bands.mid * 8) * S;
            const cL = efc(22, 0);
            const cR = efc(22, 1);
            const al = Math.min(1, (0.35 + b * 0.6 + (bands.trebleBeat ? 0.2 : 0)) * k);
            const p = clamp(cx / W, 0.1, 0.9);
            const gr = g.createLinearGradient(0, 0, W, 0);
            gr.addColorStop(0, colorToRgba(cL, 0));
            gr.addColorStop(p * 0.5, colorToRgba(cL, al));
            gr.addColorStop(p, colorToRgba(WH, al));
            gr.addColorStop(p + (1 - p) * 0.5, colorToRgba(cR, al));
            gr.addColorStop(1, colorToRgba(cR, 0));
            g.fillStyle = gr;
            g.fillRect(0, y - hh / 2, W, hh);
            g.globalAlpha = 0.35;
            g.fillRect(0, y - hh * 2.5, W, hh * 5);
            g.globalAlpha = 1;
            g.fillStyle = colorToRgba(WH, al * 0.9);
            g.fillRect(W * 0.1, y - S * 0.8, W * 0.8, 1.6 * S);
            const s2 = (90 + b * 140) * S;
            g.globalAlpha = Math.min(1, 0.6 + b * 0.4);
            g.drawImage(this.sprites.get(WH), cx - s2 / 2, y - s2 / 2, s2, s2);
            g.drawImage(this.sprites.get(cL), cx - s2, y - s2, s2 * 2, s2 * 2);
            g.globalAlpha = 1;
            g.fillStyle = colorToRgba(WH, al * 0.7);
            g.fillRect(cx - S * 0.8, y - hh * 5, 1.6 * S, hh * 10);
        }

        // Particle-based effects (4, 5, 7, 8, 10, 11, 13, 19, 20, 23, 24)
        const cnt = new Array<number>(25).fill(0);
        this.p2 = this.p2.filter((p) => enabled[Number(p.k)] && Number(p.l) > 0);
        for (const p of this.p2) cnt[Number(p.k)]++;

        if (enabled[4] && cnt[4] < (isLite ? 6 : 14) && R() < (0.06 * k + (bands.beat ? 0.6 : 0)) * K) {
            this.p2.push({
                k: 4,
                x: R() * W * 1.4,
                y: -30 * S,
                vx: -(5 + R() * 6) * S,
                vy: (7 + R() * 6) * S,
                len: (110 + R() * 170) * S,
                t: R(),
                l: 1,
            });
        }

        if (
            enabled[5] &&
            cnt[5] < 700 &&
            ((bands.beat && tick - (this.cooldowns.fw || 0) > 16 && R() < 0.75) || R() < 0.004 * k * K)
        ) {
            this.cooldowns.fw = tick;
            const x0 = W * (0.15 + R() * 0.7);
            const y0 = H * (0.12 + R() * 0.4);
            const bt = R();
            const n = Math.round((isLite ? 22 : 40) * Math.min(1.6, k + 0.2));
            for (let i = 0; i < n; i++) {
                const an = R() * 6.2832;
                const sp = (1.5 + (i % 2) * 2.2 + R() * 1.4) * S;
                this.p2.push({
                    k: 5,
                    x: x0,
                    y: y0,
                    vx: Math.cos(an) * sp,
                    vy: Math.sin(an) * sp,
                    l: 1,
                    d: 0.011 + R() * 0.006,
                    t: bt + (R() - 0.5) * 0.2,
                });
            }
        }

        if (enabled[7] && bands.beat && tick - (this.cooldowns.sw || 0) > 10) {
            this.cooldowns.sw = tick;
            const t = R();
            this.p2.push(
                { k: 7, x: cx, y: cy, r: H * 0.06, l: 1, t },
                { k: 7, x: cx, y: cy, r: H * 0.02, l: 0.8, t: t > 0.5 ? t - 0.5 : t + 0.5 },
            );
        }

        if (enabled[8]) {
            const tg = Math.floor((isLite ? 14 : 26) * Math.min(1.5, k + 0.2));
            for (let i = cnt[8]; i < tg; i++) {
                this.p2.push({
                    k: 8,
                    x: R() * W,
                    y: R() * H,
                    a: R() * 6.28,
                    sp: (0.4 + R() * 0.7) * S,
                    ph: R() * 6.28,
                    sz: (34 + R() * 46) * S,
                    t: R(),
                    l: 1,
                });
            }
        }

        if (
            enabled[10] &&
            cnt[10] < 2 &&
            tick - (this.cooldowns.lt || 0) > 25 &&
            ((bands.beat && b > 0.8) || R() < 0.002 * k * K * (1 + b * 4))
        ) {
            this.cooldowns.lt = tick;
            const x = W * (0.1 + R() * 0.8);
            const pts = this.buildBolt(x, -10, x + (R() - 0.5) * W * 0.25, H * (0.55 + R() * 0.35), W * 0.18);
            const q = pts[Math.floor(pts.length * (0.3 + R() * 0.3))];
            this.p2.push({
                k: 10,
                pts,
                br: this.buildBolt(q[0], q[1], q[0] + (R() - 0.5) * W * 0.3, q[1] + H * 0.3, W * 0.08),
                l: 1,
                t: R(),
            });
        }

        if (enabled[11] && cnt[11] < (isLite ? 10 : 22) * Math.min(1.5, k + 0.3) && R() < 0.1 * K) {
            this.p2.push({
                k: 11,
                x: R() * W,
                y: H + 50 * S,
                r: (8 + R() * 32) * S,
                vy: -(0.6 + R() * 1.3) * S,
                ph: R() * 6.28,
                t: R(),
                l: 1,
            });
        }

        if (enabled[13] && cnt[13] < 260) {
            const pc = () =>
                this.p2.push({
                    k: 13,
                    x: R() * W,
                    y: -20 * S,
                    vx: (R() - 0.5) * 3 * S,
                    vy: (1.5 + R() * 3) * S,
                    w: (7 + R() * 8) * S,
                    h: (4 + R() * 5) * S,
                    rot: R() * 6.28,
                    vr: (R() - 0.5) * 0.3,
                    ph: R() * 6.28,
                    t: R(),
                    l: 1,
                });
            if (bands.beat && tick - (this.cooldowns.cf || 0) > 12) {
                this.cooldowns.cf = tick;
                for (let i = 0; i < (isLite ? 14 : 28); i++) pc();
            } else if (R() < 0.06 * k * K) {
                pc();
            }
        }

        const em = (base: number) => {
            let n = base * k * K * (isLite ? 0.6 : 1);
            let c = 0;
            while (n > 0) {
                if (R() < n) c++;
                n--;
            }
            return c;
        };

        const asli19 = settings.fx[19]?.mode === 'asli';
        const asli24 = settings.fx[24]?.mode === 'asli';

        if (enabled[19] && cnt[19] < (isLite ? 120 : 260)) {
            for (let i = em(0.35 + bands.treble * 2.2 + b * 1.3); i > 0; i--) {
                const q = tracker.pickPoint(W, H);
                const an = Math.atan2(q.y - cy, q.x - cx) + (R() - 0.5) * 1.3;
                const sp = (1 + R() * 3) * S * (1 + bands.treble * 2);
                this.p2.push({
                    k: 19,
                    x: q.x,
                    y: q.y,
                    vx: Math.cos(an) * sp,
                    vy: Math.sin(an) * sp - 0.4 * S,
                    l: 1,
                    d: 0.012 + R() * 0.014,
                    c: q.c,
                    t: R(),
                });
            }
        }

        if (
            enabled[20] &&
            cnt[20] < (isLite ? 3 : 7) &&
            R() < (0.1 + bands.treble * 1.2 + (bands.trebleBeat ? 0.6 : 0) + b * 0.3) * k * K
        ) {
            const a0 = tracker.pickPoint(W, H);
            let b0: { x: number; y: number } | null = null;
            for (let t = 0; t < 8; t++) {
                const q = tracker.pickPoint(W, H);
                const dd = Math.hypot(q.x - a0.x, q.y - a0.y);
                if (dd > 30 * S && dd < 240 * S) {
                    b0 = q;
                    break;
                }
            }
            if (b0) this.p2.push({ k: 20, ax: a0.x, ay: a0.y, bx: b0.x, by: b0.y, l: 1, t: R() });
        }

        if (enabled[23]) {
            const tg = Math.floor((isLite ? 24 : 50) * Math.min(1.5, k + 0.2));
            for (let i = cnt[23]; i < tg; i++) {
                this.p2.push({ k: 23, x: R() * W, y: R() * H, z: R(), ph: R() * 6.28, t: R(), l: 1 });
            }
        }

        if (enabled[24] && cnt[24] < (isLite ? 14 : 30) && R() < (0.1 + b * 0.5) * k * K) {
            const q = tracker.pickPoint(W, H);
            this.p2.push({
                k: 24,
                x: q.x,
                y: q.y,
                vx: (R() - 0.5) * 0.6 * S,
                vy: -(0.4 + R() * 0.8) * S,
                ph: R() * 6.28,
                l: 1,
                d: 0.004 + R() * 0.004,
                sz: (120 + R() * 160) * S,
                c: q.c,
                t: R(),
            });
        }

        let cm = 'lighter';
        for (const p of this.p2) {
            const kind = Number(p.k);
            const want = kind === 13 ? 'source-over' : 'lighter';
            if (want !== cm) {
                g.globalCompositeOperation = want as GlobalCompositeOperation;
                cm = want;
            }
            if (kind === 4) {
                const vx = Number(p.vx);
                const vy = Number(p.vy);
                const len = Number(p.len);
                p.x = Number(p.x) + vx * K;
                p.y = Number(p.y) + vy * K;
                const x = Number(p.x);
                const y = Number(p.y);
                if (y > H + len || x < -len) {
                    p.l = 0;
                    continue;
                }
                const sp = Math.hypot(vx, vy) || 1;
                const tx = x - (vx / sp) * len;
                const ty = y - (vy / sp) * len;
                const c = efc(4, Number(p.t));
                const gr = g.createLinearGradient(x, y, tx, ty);
                gr.addColorStop(0, colorToRgba(c, k1));
                gr.addColorStop(1, colorToRgba(c, 0));
                g.globalAlpha = 1;
                g.strokeStyle = gr;
                g.lineWidth = 2.6 * S;
                g.lineCap = 'round';
                g.beginPath();
                g.moveTo(x, y);
                g.lineTo(tx, ty);
                g.stroke();
                const hs = 26 * S;
                g.drawImage(this.sprites.get(WH), x - hs / 2, y - hs / 2, hs, hs);
            } else if (kind === 5) {
                const f = Math.pow(0.985, K);
                p.vx = Number(p.vx) * f;
                p.vy = Number(p.vy) * f + 0.05 * S * K;
                p.x = Number(p.x) + Number(p.vx) * K;
                p.y = Number(p.y) + Number(p.vy) * K;
                p.l = Number(p.l) - Number(p.d) * K;
                const c = efc(5, clamp(Number(p.t), 0, 1));
                const l = Math.max(0, Number(p.l));
                const s = (8 + 10 * l) * S;
                g.globalAlpha = clamp(l * (0.65 + 0.35 * R()) * k1, 0, 1);
                g.drawImage(this.sprites.get(c), Number(p.x) - s / 2, Number(p.y) - s / 2, s, s);
            } else if (kind === 7) {
                p.r = Number(p.r) + (6 + b * 8) * S * K;
                p.l = Number(p.l) - 0.016 * K;
                const l = Math.max(0, Number(p.l));
                const c = efc(7, Number(p.t));
                g.globalAlpha = 1;
                g.lineWidth = (2 + 10 * l) * S;
                g.strokeStyle = colorToRgba(c, l * 0.85 * k1);
                g.beginPath();
                g.arc(Number(p.x), Number(p.y), Number(p.r), 0, 6.2832);
                g.stroke();
            } else if (kind === 8) {
                const a = Number(p.a) + (R() - 0.5) * 0.25 * K;
                p.a = a;
                let x = Number(p.x) + Math.cos(a) * Number(p.sp) * K;
                let y = Number(p.y) + Math.sin(a) * Number(p.sp) * K;
                if (x < -60) x = W + 60;
                if (x > W + 60) x = -60;
                if (y < -60) y = H + 60;
                if (y > H + 60) y = -60;
                p.x = x;
                p.y = y;
                const al = (0.3 + 0.7 * (0.5 + 0.5 * Math.sin(tick * 0.06 + Number(p.ph)))) * (0.6 + b * 0.7) * k1;
                const c = efc(8, Number(p.t));
                const sz = Number(p.sz);
                const s2 = sz * 0.22;
                g.globalAlpha = clamp(al, 0, 1);
                g.drawImage(this.sprites.get(c), x - sz / 2, y - sz / 2, sz, sz);
                g.drawImage(this.sprites.get(WH), x - s2 / 2, y - s2 / 2, s2, s2);
            } else if (kind === 10) {
                p.l = Number(p.l) - 0.06 * K;
                const fl = R() < 0.3 ? 0.45 : 1;
                const c = efc(10, Number(p.t));
                const al = Math.max(0, Number(p.l)) * fl;
                g.globalAlpha = 1;
                g.lineJoin = 'round';
                g.lineCap = 'round';
                const sets = [p.pts as Array<[number, number]>, p.br as Array<[number, number]>];
                for (const pts of sets) {
                    g.beginPath();
                    pts.forEach((q, idx) => (idx ? g.lineTo(q[0], q[1]) : g.moveTo(q[0], q[1])));
                    g.strokeStyle = colorToRgba(c, 0.4 * al * k1);
                    g.lineWidth = 9 * S;
                    g.stroke();
                    g.strokeStyle = colorToRgba(WH, al);
                    g.lineWidth = 2.4 * S;
                    g.stroke();
                }
                g.fillStyle = colorToRgba(WH, 0.1 * al * k1);
                g.fillRect(0, 0, W, H);
            } else if (kind === 11) {
                const rVal = Number(p.r);
                const y = Number(p.y) + Number(p.vy) * K * (1 + b * 0.6);
                const x = Number(p.x) + Math.sin(tick * 0.03 + Number(p.ph)) * 0.6 * S * K;
                p.y = y;
                p.x = x;
                if (y < -rVal * 2) {
                    p.l = 0;
                    continue;
                }
                const c = efc(11, Number(p.t));
                const r = rVal * (1 + b * 0.08);
                g.globalAlpha = 1;
                g.lineWidth = 2 * S;
                g.fillStyle = colorToRgba(c, 0.1 * k1);
                g.strokeStyle = colorToRgba(c, 0.75 * k1);
                g.beginPath();
                g.arc(x, y, r, 0, 6.2832);
                g.fill();
                g.stroke();
                g.strokeStyle = 'rgba(255,255,255,.7)';
                g.beginPath();
                g.arc(x, y, r * 0.68, 3.6, 4.8);
                g.stroke();
            } else if (kind === 19) {
                const f = Math.pow(0.98, K);
                p.vx = Number(p.vx) * f;
                p.vy = Number(p.vy) * f - 0.03 * S * K;
                p.x = Number(p.x) + Number(p.vx) * K;
                p.y = Number(p.y) + Number(p.vy) * K;
                p.l = Number(p.l) - Number(p.d) * K;
                const l = Math.max(0, Number(p.l));
                const c = asli19 && p.c ? String(p.c) : efc(19, Number(p.t));
                const s = (6 + 12 * l) * S;
                g.globalAlpha = clamp(l * k1, 0, 1);
                g.drawImage(this.sprites.get(c), Number(p.x) - s, Number(p.y) - s, s * 2, s * 2);
                g.strokeStyle = c;
                g.lineWidth = 1.6 * S;
                g.lineCap = 'round';
                g.beginPath();
                g.moveTo(Number(p.x), Number(p.y));
                g.lineTo(Number(p.x) - Number(p.vx) * 3, Number(p.y) - Number(p.vy) * 3);
                g.stroke();
            } else if (kind === 20) {
                p.l = Number(p.l) - 0.12 * K;
                const ax = Number(p.ax);
                const ay = Number(p.ay);
                const bx = Number(p.bx);
                const by = Number(p.by);
                const dd = Math.hypot(bx - ax, by - ay);
                const pts = this.buildBolt(ax, ay, bx, by, dd * 0.35);
                const c = efc(20, Number(p.t));
                const al = Math.max(0, Number(p.l));
                g.globalAlpha = 1;
                g.lineJoin = 'round';
                g.lineCap = 'round';
                g.beginPath();
                pts.forEach((q, idx) => (idx ? g.lineTo(q[0], q[1]) : g.moveTo(q[0], q[1])));
                g.strokeStyle = colorToRgba(c, 0.45 * al * k1);
                g.lineWidth = 7 * S;
                g.stroke();
                g.strokeStyle = colorToRgba(WH, al * 0.95);
                g.lineWidth = 1.8 * S;
                g.stroke();
            } else if (kind === 23) {
                const z = Number(p.z);
                let y = Number(p.y) - (0.15 + z * 0.9) * S * K;
                let x = Number(p.x) + (Math.sin(tick * 0.01 + Number(p.ph)) * (0.1 + z * 0.5) + (0.1 + z * 0.4) * 0.3) * S * K;
                if (y < -20) y = H + 20;
                if (x > W + 20) x = -20;
                if (x < -20) x = W + 20;
                p.x = x;
                p.y = y;
                let a = 0.5 + 0.5 * Math.sin(tick * 0.04 + Number(p.ph));
                a = (0.3 + 0.7 * a * a) * (0.55 + bands.treble * 0.9) * k1;
                const s = (5 + z * 13) * S * (1 + bands.treble * 0.8 + b * 0.3);
                const c = efc(23, Number(p.t));
                g.globalAlpha = clamp(a, 0, 1);
                g.drawImage(this.sprites.get(c), x - s, y - s, s * 2, s * 2);
                if (z > 0.65) {
                    g.strokeStyle = c;
                    g.lineWidth = 1.3 * S;
                    g.lineCap = 'round';
                    const ln = (6 + z * 16) * S * (1 + b * 2);
                    g.beginPath();
                    g.moveTo(x, y);
                    g.lineTo(x - 0.2 * ln, y + ln);
                    g.stroke();
                }
                g.drawImage(this.sprites.get(WH), x - s * 0.3, y - s * 0.3, s * 0.6, s * 0.6);
            } else if (kind === 24) {
                p.x = Number(p.x) + Number(p.vx) * K + Math.sin(tick * 0.02 + Number(p.ph)) * 0.3 * S * K;
                p.y = Number(p.y) + Number(p.vy) * K;
                const sz = Number(p.sz) * Math.pow(1.002, K);
                p.sz = sz;
                p.l = Number(p.l) - Number(p.d) * K;
                const l = Math.max(0, Number(p.l));
                const c = asli24 && p.c ? String(p.c) : efc(24, Number(p.t));
                g.globalAlpha = clamp(Math.sin(Math.PI * l) * 0.16 * k1 * (1 + b), 0, 1);
                g.drawImage(this.sprites.get(c), Number(p.x) - sz / 2, Number(p.y) - sz / 2, sz, sz);
            } else if (kind === 13) {
                const y = Number(p.y) + Number(p.vy) * K;
                const x = Number(p.x) + (Number(p.vx) + Math.sin(tick * 0.05 + Number(p.ph)) * S) * K;
                const rot = Number(p.rot) + Number(p.vr) * K;
                p.y = y;
                p.x = x;
                p.rot = rot;
                if (y > H + 30 * S) {
                    p.l = 0;
                    continue;
                }
                g.globalAlpha = Math.min(1, 0.4 + k * 0.5);
                g.save();
                g.translate(x, y);
                g.rotate(rot);
                g.scale(1, Math.cos(tick * 0.1 + Number(p.ph)));
                g.fillStyle = efc(13, Number(p.t));
                g.fillRect(-Number(p.w) / 2, -Number(p.h) / 2, Number(p.w), Number(p.h));
                g.restore();
            }
        }
        g.restore();
    }

    renderBeatParticles(
        g: CanvasRenderingContext2D,
        center: { x: number; y: number },
        settings: VisualizerSettings,
        beat: boolean,
        K: number,
    ): void {
        if (beat) {
            for (let i = 0; i < 8; i++) {
                this.beatSparks.push({
                    x: center.x,
                    y: center.y,
                    vx: (Math.random() - 0.5) * 14,
                    vy: (Math.random() - 0.5) * 14,
                    l: 1,
                    h: Math.random() * 360,
                });
            }
        }
        this.beatSparks = this.beatSparks.filter((p) => p.l > 0);
        g.save();
        for (const p of this.beatSparks) {
            p.x += p.vx * K;
            p.y += p.vy * K;
            p.l -= 0.02 * K;
            g.fillStyle = settings.mode === 'solid' ? settings.c1 : `hsla(${p.h},90%,65%,${Math.max(0, p.l)})`;
            g.globalAlpha = Math.max(0, p.l);
            g.beginPath();
            g.arc(p.x, p.y, 3, 0, Math.PI * 2);
            g.fill();
        }
        g.restore();
    }
}
