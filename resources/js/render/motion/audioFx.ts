import type { MotionPlanData } from '@/render/motion/renderers/types';

export type MotionBgmMood = 'none' | 'auto' | 'mystery' | 'warm' | 'upbeat';

export interface MotionSfxEvent {
    timeSec: number;
    kind: 'whoosh' | 'pop';
}

export function resolveBgmMood(mood: MotionBgmMood, planText = ''): Exclude<MotionBgmMood, 'none' | 'auto'> {
    if (mood !== 'auto' && mood !== 'none') {
        return mood;
    }
    const lower = planText.toLowerCase();
    if (/misteri|hilang|hantu|seram|gelap|takut|horor|kutukan|tragedi|malam/.test(lower)) {
        return 'mystery';
    }
    if (/islam|doa|kisah|inspirasi|pelajaran|hangat|keluarga|ibu|ayah|sahabat/.test(lower)) {
        return 'warm';
    }
    return 'upbeat';
}

export function buildMotionSfxEvents(plan: MotionPlanData): MotionSfxEvent[] {
    const events: MotionSfxEvent[] = [];
    const scenes = plan.scenes ?? [];
    for (let i = 0; i < scenes.length; i++) {
        const sc = scenes[i];
        const sec = Math.max(0, (sc.start_ms ?? 0) / 1000);
        if (i > 0) {
            const kind = sc.transition_in === 'slide' || i % 2 === 1 ? 'whoosh' : 'pop';
            events.push({ timeSec: sec, kind });
        } else if (sc.title_big) {
            events.push({ timeSec: 0.06, kind: 'pop' });
        }
        if (i > 0 && sc.title_big) {
            events.push({ timeSec: sec + 0.14, kind: 'pop' });
        }
    }
    return events;
}

export function createWhooshBuffer(ctx: BaseAudioContext): AudioBuffer {
    const sr = ctx.sampleRate;
    const dur = 0.22;
    const len = Math.max(1, Math.floor(sr * dur));
    const buf = ctx.createBuffer(2, len, sr);

    // Filtered pink-ish noise sweep from low to airy mid for smooth scene transition
    for (let ch = 0; ch < 2; ch++) {
        const data = buf.getChannelData(ch);
        let lp = 0;
        let hpPrev = 0;
        let hpOut = 0;
        for (let i = 0; i < len; i++) {
            const p = i / len;
            const env = Math.sin(Math.PI * p) ** 1.4;
            const white = Math.random() * 2 - 1;
            const alpha = 0.04 + 0.22 * p;
            lp = lp + alpha * (white - lp);
            hpOut = 0.92 * (hpOut + lp - hpPrev);
            hpPrev = lp;
            data[i] = hpOut * env * 0.22;
        }
    }
    return buf;
}

export function createPopAccentBuffer(ctx: BaseAudioContext): AudioBuffer {
    const sr = ctx.sampleRate;
    const dur = 0.095;
    const len = Math.max(1, Math.floor(sr * dur));
    const buf = ctx.createBuffer(2, len, sr);

    let phase = 0;
    for (let i = 0; i < len; i++) {
        const t = i / sr;
        const p = i / len;
        const freq = 520 + 360 * p;
        phase += (2 * Math.PI * freq) / sr;
        const env = Math.exp(-t * 36) * Math.min(1, i / (sr * 0.004));
        const val = Math.sin(phase) * env * 0.16;
        buf.getChannelData(0)[i] = val;
        buf.getChannelData(1)[i] = val;
    }
    return buf;
}

export function createProceduralBgmBuffer(
    ctx: BaseAudioContext,
    mood: Exclude<MotionBgmMood, 'none' | 'auto'>,
    durationSec: number,
): AudioBuffer {
    const sr = ctx.sampleRate;
    const safeDur = Math.max(2, durationSec);
    const len = Math.max(sr, Math.floor(sr * safeDur));
    const buf = ctx.createBuffer(2, len, sr);
    const left = buf.getChannelData(0);
    const right = buf.getChannelData(1);

    // Subtle soft ambient chord progressions (no harsh highs so VO stays crisp)
    const progressions: Record<typeof mood, number[][]> = {
        mystery: [
            [110.0, 130.81, 164.81], // Am
            [98.0, 116.54, 146.83], // Gm
            [87.31, 103.83, 130.81], // Fm
            [82.41, 103.83, 123.47], // E
        ],
        warm: [
            [130.81, 164.81, 196.0], // C
            [110.0, 130.81, 164.81], // Am
            [87.31, 110.0, 130.81], // F
            [98.0, 123.47, 146.83], // G
        ],
        upbeat: [
            [146.83, 185.0, 220.0], // D
            [110.0, 138.59, 164.81], // A
            [123.47, 146.83, 185.0], // Bm
            [98.0, 123.47, 146.83], // G
        ],
    };

    const chords = progressions[mood];
    const barSec = mood === 'mystery' ? 3.2 : mood === 'warm' ? 2.6 : 1.8;
    const pulseHz = mood === 'mystery' ? 0.65 : mood === 'warm' ? 1.1 : 2.1;

    for (let i = 0; i < len; i++) {
        const t = i / sr;
        const barIdx = Math.floor(t / barSec) % chords.length;
        const chord = chords[barIdx];
        const barFrac = (t % barSec) / barSec;
        const barEnv = Math.sin(Math.PI * Math.min(1, barFrac * 5)) * Math.sin(Math.PI * Math.min(1, (1 - barFrac) * 6));
        const globalEnv = Math.min(1, t / 0.5) * Math.min(1, (safeDur - t) / 0.6);

        let sumL = 0;
        let sumR = 0;
        for (let c = 0; c < chord.length; c++) {
            const f = chord[c];
            const detune = c === 1 ? 0.997 : 1.003;
            sumL += Math.sin(2 * Math.PI * f * t) * 0.4;
            sumR += Math.sin(2 * Math.PI * f * detune * t) * 0.4;
        }

        // Gentle rhythmic pulse
        const pulse = 0.72 + 0.28 * Math.sin(2 * Math.PI * pulseHz * t);
        const master = 0.085 * globalEnv * (0.65 + 0.35 * barEnv) * pulse;
        left[i] = sumL * master;
        right[i] = sumR * master;
    }

    return buf;
}
