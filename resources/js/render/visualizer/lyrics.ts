import type { LyricLine, RawLyricLine } from '@/render/visualizer/types';

const TIME_PREFIX_RX = /^\[(\d+):(\d+(?:[.,]\d+)?)\]\s*/;
const INLINE_TAG_RX = /^\{([^}]*)\}\s*/;
const VALID_POSITIONS = new Set(['c', 't', 'b', 'tl', 'tr', 'bl', 'br']);

export function clamp(value: number, min: number, max: number): number {
    return Math.min(max, Math.max(min, value));
}

export function isRtlText(text: string): boolean {
    return /[\u0590-\u08FF\uFB1D-\uFDFF\uFE70-\uFEFF]/.test(text);
}

export function parseLyricTag(line: string): { x: string; tr: string; p?: string; z?: number } {
    let text = line;
    const out: { x: string; tr: string; p?: string; z?: number } = { x: '', tr: '' };
    const match = text.match(INLINE_TAG_RX);
    if (match) {
        text = text.slice(match[0].length);
        for (const rawPart of match[1].split(',')) {
            const v = rawPart.trim();
            if (/^\d+$/.test(v)) {
                out.z = Number(v);
            } else if (VALID_POSITIONS.has(v)) {
                out.p = v;
            }
        }
    }
    const sep = text.indexOf('|');
    out.x = (sep < 0 ? text : text.slice(0, sep)).trim();
    out.tr = sep < 0 ? '' : text.slice(sep + 1).trim();
    return out;
}

export function buildLyricTag(item: { x: string; tr?: string; p?: string | null; z?: number }): string {
    const zTag = item.z && item.z !== 100 ? String(item.z) : '';
    const tags = [item.p || '', zTag].filter(Boolean).join(',');
    return (tags ? `{${tags}} ` : '') + item.x + (item.tr ? ` | ${item.tr}` : '');
}

export function formatLrcTime(sec: number): string {
    const s = Math.max(0, sec || 0);
    const m = Math.floor(s / 60);
    return `[${String(m).padStart(2, '0')}:${(s - m * 60).toFixed(2).padStart(5, '0')}]`;
}

export function formatClockTime(sec: number): string {
    const s = Math.max(0, sec || 0);
    const m = Math.floor(s / 60);
    return `${String(m).padStart(2, '0')}:${(s - m * 60).toFixed(2).padStart(5, '0')}`;
}

export function parseTimeInput(raw: string): number | null {
    const clean = String(raw).trim().replace(/^\[|\]$/g, '');
    const m = clean.match(/^(\d+):(\d+(?:[.,]\d+)?)$/);
    if (m) {
        return Number(m[1]) * 60 + parseFloat(m[2].replace(',', '.'));
    }
    const v = parseFloat(clean.replace(',', '.'));
    return Number.isFinite(v) ? v : null;
}

export function parseGeminiTimestamp(value: unknown): number {
    if (typeof value === 'number') {
        return value;
    }
    if (value == null) {
        return Number.NaN;
    }
    const q = String(value).trim();
    const m = q.match(/^(?:(\d+):)?(\d+):(\d+(?:[.,]\d+)?)$/);
    if (m) {
        return Number(m[1] || 0) * 3600 + Number(m[2]) * 60 + parseFloat(m[3].replace(',', '.'));
    }
    return parseFloat(q.replace(',', '.'));
}

export function parseRawLyrics(text: string): RawLyricLine[] {
    return text
        .split('\n')
        .map((s) => s.trim())
        .filter(Boolean)
        .map((line) => {
            const match = line.match(TIME_PREFIX_RX);
            const t = match ? Number(match[1]) * 60 + parseFloat(match[2].replace(',', '.')) : null;
            const stripped = line.replace(TIME_PREFIX_RX, '');
            const parsed = parseLyricTag(stripped);
            return { t, raw: stripped, ...parsed };
        })
        .filter((item) => item.x.length > 0);
}

export function parseLyricsForRender(text: string, audioDurationSec: number): LyricLine[] {
    const dur = Number.isFinite(audioDurationSec) && audioDurationSec > 0 ? audioDurationSec : 180;
    const rawItems = parseRawLyrics(text).map((item) => ({ ...item }));
    const n = rawItems.length;
    let i = 0;

    while (i < n) {
        if (rawItems[i].t !== null) {
            i++;
            continue;
        }
        let j = i;
        while (j < n && rawItems[j].t === null) {
            j++;
        }
        const b = i ? 1 : 0;
        const t0 = i ? (rawItems[i - 1].t ?? 0) : 0;
        const t1 = j < n ? (rawItems[j].t ?? dur) : dur;
        const sl = j - i + b;
        for (let k = i; k < j; k++) {
            rawItems[k].t = t0 + ((t1 - t0) * (k - i + b)) / sl;
        }
        i = j;
    }

    for (let k = 1; k < n; k++) {
        if ((rawItems[k].t ?? 0) < (rawItems[k - 1].t ?? 0)) {
            rawItems[k].t = rawItems[k - 1].t;
        }
    }

    return rawItems.map((item) => ({
        t: item.t ?? 0,
        x: item.x,
        tr: item.tr,
        p: item.p,
        z: item.z,
    }));
}

export function writeLrcLines(linesWithoutTime: string[], timestamps: number[]): string {
    return linesWithoutTime.map((text, idx) => `${formatLrcTime(timestamps[idx] ?? 0)} ${text}`).join('\n');
}

export function shiftLyricsTimestamps(rawText: string, deltaSec: number): string {
    return rawText
        .split('\n')
        .map((line) => {
            const trimmed = line.trim();
            const match = trimmed.match(TIME_PREFIX_RX);
            if (!match) {
                return line;
            }
            const nextSec = Math.max(0, Number(match[1]) * 60 + parseFloat(match[2].replace(',', '.')) + deltaSec);
            return `${formatLrcTime(nextSec)} ${trimmed.replace(TIME_PREFIX_RX, '')}`;
        })
        .join('\n');
}

export function stripLyricsTimestamps(rawText: string): string {
    return rawText
        .split('\n')
        .map((line) => line.trim().replace(TIME_PREFIX_RX, ''))
        .join('\n');
}

export function exportLrcText(lines: LyricLine[]): string {
    return lines.map((line) => `${formatLrcTime(line.t)}${line.x}${line.tr ? ` | ${line.tr}` : ''}`).join('\n');
}

export function formatSrtTime(sec: number): string {
    const ms = Math.round(Math.max(0, sec) * 1000);
    const p = (v: number, digits: number) => String(v).padStart(digits, '0');
    const hh = p(Math.floor(ms / 3_600_000), 2);
    const mm = p(Math.floor(ms / 60_000) % 60, 2);
    const ss = p(Math.floor(ms / 1000) % 60, 2);
    const mmm = p(ms % 1000, 3);
    return `${hh}:${mm}:${ss},${mmm}`;
}

export function exportSrtText(lines: LyricLine[], audioDurationSec: number): string {
    return lines
        .map((line, idx) => {
            const fallbackEnd = line.t + Math.max(0.5, Math.min(5, (Number.isFinite(audioDurationSec) ? audioDurationSec : line.t + 5) - line.t));
            const end = lines[idx + 1] ? Math.max(line.t + 0.2, lines[idx + 1].t - 0.05) : fallbackEnd;
            return `${idx + 1}\n${formatSrtTime(line.t)} --> ${formatSrtTime(end)}\n${line.x}${line.tr ? `\n${line.tr}` : ''}\n`;
        })
        .join('\n');
}

export function importSubtitleFileText(raw: string): string {
    const clean = raw.replace(/^\uFEFF/, '').replace(/\r/g, '');
    const items: Array<{ t: number | null; x: string }> = [];

    if (/-->/.test(clean)) {
        for (const block of clean.split(/\n\s*\n/)) {
            const lines = block
                .split('\n')
                .map((q) => q.trim())
                .filter(Boolean);
            const arrowIdx = lines.findIndex((q) => q.includes('-->'));
            if (arrowIdx < 0) {
                continue;
            }
            const m = lines[arrowIdx].match(/(?:(\d+):)?(\d+):(\d+)[,.](\d+)/);
            if (!m) {
                continue;
            }
            const body = lines
                .slice(arrowIdx + 1)
                .map((q) => q.replace(/<[^>]+>/g, '').trim())
                .filter(Boolean);
            if (!body.length) {
                continue;
            }
            const t = Number(m[1] || 0) * 3600 + Number(m[2]) * 60 + Number(m[3]) + Number(`0.${m[4]}`);
            items.push({ t, x: body.length === 2 ? `${body[0]} | ${body[1]}` : body.join(' ') });
        }
    } else {
        for (const lineRaw of clean.split('\n')) {
            let line = lineRaw.trim();
            if (!line || /^\[[a-z#]+:.*\]$/i.test(line)) {
                continue;
            }
            const timestamps: number[] = [];
            let m: RegExpExecArray | null;
            while ((m = TIME_PREFIX_RX.exec(line)) !== null) {
                timestamps.push(Number(m[1]) * 60 + parseFloat(m[2].replace(',', '.')));
                line = line.slice(m[0].length);
            }
            line = line.replace(/<\d+:\d+(?:\.\d+)?>/g, '').trim();
            if (!line) {
                continue;
            }
            if (timestamps.length) {
                for (const ts of timestamps) {
                    items.push({ t: ts, x: line });
                }
            } else {
                items.push({ t: null, x: line });
            }
        }
        if (items.every((o) => o.t !== null)) {
            items.sort((a, b) => (a.t ?? 0) - (b.t ?? 0));
        }
    }

    return items.map((o) => (o.t !== null ? `${formatLrcTime(o.t)} ` : '') + o.x).join('\n');
}

export function analyzeAudioEnvelopeSync(channelData: Float32Array, sampleRate: number, plainLines: string[]): number[] {
    const win = Math.max(1, Math.floor(sampleRate * 0.05));
    const n = Math.max(1, Math.floor(channelData.length / win));
    const env = new Float32Array(n);

    for (let i = 0; i < n; i++) {
        let sum = 0;
        let cnt = 0;
        for (let j = 0; j < win; j += 4) {
            const v = channelData[i * win + j] ?? 0;
            sum += v * v;
            cnt++;
        }
        env[i] = Math.sqrt(sum / Math.max(1, cnt));
    }

    const smoothed = new Float32Array(n);
    let maxVal = 0;
    for (let i = 0; i < n; i++) {
        let sum = 0;
        let cnt = 0;
        for (let k = -3; k <= 3; k++) {
            if (env[i + k] !== undefined) {
                sum += env[i + k];
                cnt++;
            }
        }
        smoothed[i] = sum / Math.max(1, cnt);
        if (smoothed[i] > maxVal) {
            maxVal = smoothed[i];
        }
    }

    const th = maxVal * 0.08;
    let s0 = 0;
    let e0 = n - 1;
    while (s0 < n && smoothed[s0] < th) {
        s0++;
    }
    while (e0 > s0 && smoothed[e0] < th) {
        e0--;
    }

    const weights = plainLines.map((x) => parseLyricTag(x).x.length + 4);
    const totalW = Math.max(1, weights.reduce((p, c) => p + c, 0));
    const m = plainLines.length;
    const avg = (e0 - s0) / Math.max(1, m);
    const range = Math.min(50, Math.round(avg * 0.35));
    const timestamps = [Math.max(0, s0 * 0.05 - 0.1)];

    let cum = 0;
    let prev = s0;
    for (let k = 1; k < m; k++) {
        cum += weights[k - 1];
        const ideal = Math.round(s0 + ((e0 - s0) * cum) / totalW);
        const lo = Math.max(ideal - range, prev + 8);
        const hi = Math.max(lo, Math.min(ideal + range, e0));
        let best = lo;
        for (let i = lo; i <= hi; i++) {
            if (smoothed[i] < smoothed[best]) {
                best = i;
            }
        }
        timestamps.push(best * 0.05);
        prev = best;
    }

    return timestamps;
}

export function detectVocalOnsets(samples: Float32Array, sampleRate: number): Array<{ t: number; s: number }> {
    const hop = Math.max(1, Math.round(sampleRate * 0.02));
    const n = Math.floor(samples.length / hop);
    const aL = 1 - Math.exp((-2 * Math.PI * 3400) / sampleRate);
    const aH = 1 - Math.exp((-2 * Math.PI * 300) / sampleRate);
    const env = new Float32Array(n);

    let lp = 0;
    let lp2 = 0;
    let mx = -1e9;

    for (let i = 0; i < n; i++) {
        let q = 0;
        for (let j = 0; j < hop; j++) {
            const v = samples[i * hop + j] ?? 0;
            lp += aL * (v - lp);
            lp2 += aH * (lp - lp2);
            const y = lp - lp2;
            q += y * y;
        }
        env[i] = 10 * Math.log10(q / hop + 1e-9);
        if (env[i] > mx) {
            mx = env[i];
        }
    }

    for (let i = 0; i < n; i++) {
        if (env[i] < mx - 60) {
            env[i] = mx - 60;
        }
    }

    const score = new Float32Array(n);
    const peaks: Array<{ t: number; s: number }> = [];
    for (let i = 12; i < n - 6; i++) {
        let pre = 0;
        let post = 0;
        for (let k = i - 12; k < i - 1; k++) {
            pre += env[k];
        }
        for (let k = i + 1; k <= i + 5; k++) {
            post += env[k];
        }
        score[i] = post / 5 - pre / 11;
    }

    for (let i = 14; i < n - 8; i++) {
        if (
            score[i] >= 4 &&
            score[i] >= score[i - 1] &&
            score[i] > score[i + 1] &&
            score[i] >= score[i - 2] &&
            score[i] >= score[i + 2]
        ) {
            peaks.push({ t: (i * hop) / sampleRate, s: score[i] });
        }
    }

    return peaks;
}

export function snapTimestampsToOnsets(
    timestamps: number[],
    peaks: Array<{ t: number; s: number }>,
): { out: number[]; snapped: number } {
    let snapped = 0;
    const out = timestamps.map((t) => {
        let best: { t: number; s: number } | null = null;
        let bestScore = -1e9;
        for (const p of peaks) {
            const dt = Math.abs(p.t - t);
            if (dt > 1.2) {
                continue;
            }
            const score = p.s - 4 * dt;
            if (score > bestScore) {
                bestScore = score;
                best = p;
            }
        }
        if (best && best.s >= 6) {
            snapped++;
            return best.t;
        }
        return t;
    });

    for (let k = 1; k < out.length; k++) {
        if (out[k] < out[k - 1] + 0.1) {
            out[k] = out[k - 1] + 0.1;
        }
    }

    return { out, snapped };
}

export async function audioBufferToCompactWavBase64(
    buffer: AudioBuffer,
    maxBytes = 14_400_000,
): Promise<{ b64: string; mono: Float32Array; sr: number; dur: number }> {
    let sr = 16000;
    if (buffer.duration * sr * 2 + 44 > maxBytes) {
        sr = 11025;
    }
    if (buffer.duration * sr * 2 + 44 > maxBytes) {
        throw new Error('Audio terlalu panjang untuk sinkronisasi langsung (maksimal sekitar 10 menit).');
    }

    const offline = new OfflineAudioContext(1, Math.max(1, Math.ceil(buffer.duration * sr)), sr);
    const src = offline.createBufferSource();
    src.buffer = buffer;
    src.connect(offline.destination);
    src.start();
    const rendered = await offline.startRendering();
    const mono = rendered.getChannelData(0);
    const n = mono.length;
    const ab = new ArrayBuffer(44 + n * 2);
    const view = new DataView(ab);
    const writeStr = (offset: number, s: string) => {
        for (let i = 0; i < s.length; i++) {
            view.setUint8(offset + i, s.charCodeAt(i));
        }
    };

    writeStr(0, 'RIFF');
    view.setUint32(4, 36 + n * 2, true);
    writeStr(8, 'WAVE');
    writeStr(12, 'fmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, 1, true);
    view.setUint16(22, 1, true);
    view.setUint32(24, sr, true);
    view.setUint32(28, sr * 2, true);
    view.setUint16(32, 2, true);
    view.setUint16(34, 16, true);
    writeStr(36, 'data');
    view.setUint32(40, n * 2, true);

    for (let i = 0; i < n; i++) {
        const q = Math.max(-1, Math.min(1, mono[i] ?? 0));
        view.setInt16(44 + i * 2, q < 0 ? q * 32768 : q * 32767, true);
    }

    const u8 = new Uint8Array(ab);
    let bin = '';
    for (let i = 0; i < u8.length; i += 0x8000) {
        bin += String.fromCharCode(...Array.from(u8.subarray(i, i + 0x8000)));
    }

    return { b64: btoa(bin), mono, sr, dur: buffer.duration };
}
