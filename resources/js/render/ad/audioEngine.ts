import type { AdSfxKind, AdState } from '@/render/ad/types';

const SAMPLE_RATE = 44100;

function midiToFreq(midi: number): number {
    return 440 * Math.pow(2, (midi - 69) / 12);
}

function createNoiseBuffer(ctx: BaseAudioContext, durationSec: number): AudioBuffer {
    const length = Math.max(1, Math.floor(ctx.sampleRate * durationSec));
    const buf = ctx.createBuffer(1, length, ctx.sampleRate);
    const data = buf.getChannelData(0);
    for (let i = 0; i < length; i++) {
        data[i] = Math.random() * 2 - 1;
    }
    return buf;
}

function triggerTone(
    ctx: OfflineAudioContext,
    dest: AudioNode,
    time: number,
    dur: number,
    freq: number,
    type: OscillatorType,
    gainPeak: number,
    attack = 0.015,
): void {
    if (time >= ctx.length / ctx.sampleRate) return;
    const osc = ctx.createOscillator();
    const g = ctx.createGain();
    osc.type = type;
    osc.frequency.setValueAtTime(freq, time);
    g.gain.setValueAtTime(0.0001, time);
    g.gain.linearRampToValueAtTime(gainPeak, time + attack);
    g.gain.exponentialRampToValueAtTime(0.0001, time + Math.max(attack + 0.02, dur));
    osc.connect(g);
    g.connect(dest);
    osc.start(time);
    osc.stop(time + dur + 0.04);
}

function triggerKick(ctx: OfflineAudioContext, dest: AudioNode, time: number, gainPeak = 0.42): void {
    const osc = ctx.createOscillator();
    const g = ctx.createGain();
    osc.type = 'sine';
    osc.frequency.setValueAtTime(140, time);
    osc.frequency.exponentialRampToValueAtTime(42, time + 0.14);
    g.gain.setValueAtTime(gainPeak, time);
    g.gain.exponentialRampToValueAtTime(0.0001, time + 0.24);
    osc.connect(g);
    g.connect(dest);
    osc.start(time);
    osc.stop(time + 0.26);
}

function triggerHiHat(ctx: OfflineAudioContext, dest: AudioNode, noise: AudioBuffer, time: number, open = false): void {
    const src = ctx.createBufferSource();
    src.buffer = noise;
    const hp = ctx.createBiquadFilter();
    hp.type = 'highpass';
    hp.frequency.setValueAtTime(6500, time);
    const g = ctx.createGain();
    g.gain.setValueAtTime(open ? 0.11 : 0.075, time);
    g.gain.exponentialRampToValueAtTime(0.0001, time + (open ? 0.14 : 0.045));
    src.connect(hp);
    hp.connect(g);
    g.connect(dest);
    src.start(time);
    src.stop(time + (open ? 0.16 : 0.06));
}

function triggerSfx(ctx: OfflineAudioContext, dest: AudioNode, noise: AudioBuffer, kind: AdSfxKind, time: number): void {
    if (kind === 'none') return;
    if (kind === 'tap') {
        triggerTone(ctx, dest, time, 0.07, 920, 'sine', 0.24, 0.002);
        triggerKick(ctx, dest, time, 0.18);
        return;
    }
    if (kind === 'type') {
        for (let k = 0; k < 5; k++) {
            triggerTone(ctx, dest, time + k * 0.08, 0.035, 1300 + (k % 3) * 180, 'triangle', 0.11, 0.002);
        }
        return;
    }
    if (kind === 'whoosh') {
        const src = ctx.createBufferSource();
        src.buffer = noise;
        const bp = ctx.createBiquadFilter();
        bp.type = 'bandpass';
        bp.Q.setValueAtTime(1.8, time);
        bp.frequency.setValueAtTime(300, time);
        bp.frequency.exponentialRampToValueAtTime(2400, time + 0.22);
        bp.frequency.exponentialRampToValueAtTime(420, time + 0.45);
        const g = ctx.createGain();
        g.gain.setValueAtTime(0.0001, time);
        g.gain.linearRampToValueAtTime(0.24, time + 0.16);
        g.gain.exponentialRampToValueAtTime(0.0001, time + 0.46);
        src.connect(bp);
        bp.connect(g);
        g.connect(dest);
        src.start(time);
        src.stop(time + 0.5);
        return;
    }
    if (kind === 'radar') {
        triggerTone(ctx, dest, time, 0.35, 1046.5, 'sine', 0.18, 0.01);
        triggerTone(ctx, dest, time + 0.32, 0.35, 1318.5, 'sine', 0.14, 0.01);
        return;
    }
    if (kind === 'chime') {
        [67, 71, 74, 79].forEach((m, idx) => {
            triggerTone(ctx, dest, time + idx * 0.065, 0.75, midiToFreq(m), 'sine', 0.16, 0.01);
        });
        return;
    }
    if (kind === 'bass_drop') {
        triggerKick(ctx, dest, time, 0.52);
        triggerTone(ctx, dest, time, 0.65, 55, 'triangle', 0.28, 0.01);
    }
}

/**
 * Synthesize beat-synced procedural background chord music + per-beat SFX
 * directly in the browser via OfflineAudioContext (zero server CPU or Python needed).
 */
export async function synthesizeAdAudioBuffer(state: AdState): Promise<AudioBuffer> {
    const duration = Math.max(8, Number(state.duration_sec) || 20);
    const totalSamples = Math.ceil(duration * SAMPLE_RATE);
    const ctx = new OfflineAudioContext(2, totalSamples, SAMPLE_RATE);

    const masterComp = ctx.createDynamicsCompressor();
    masterComp.threshold.setValueAtTime(-14, 0);
    masterComp.knee.setValueAtTime(10, 0);
    masterComp.ratio.setValueAtTime(4, 0);
    masterComp.attack.setValueAtTime(0.005, 0);
    masterComp.release.setValueAtTime(0.18, 0);

    const masterGain = ctx.createGain();
    masterGain.gain.setValueAtTime(0.86, 0);
    masterGain.gain.setValueAtTime(0.86, Math.max(0.2, duration - 1.0));
    masterGain.gain.linearRampToValueAtTime(0.001, duration);

    masterComp.connect(masterGain);
    masterGain.connect(ctx.destination);

    const noise = createNoiseBuffer(ctx, 1.0);

    if (state.music_mood !== 'none') {
        const bpm = Math.max(70, Math.min(140, Number(state.bpm) || 96));
        const beatSec = 60 / bpm;
        const barSec = beatSec * 4;
        const totalBars = Math.ceil(duration / barSec);

        // Chords in G major (I - vi - IV - V) or warmer F/C variations by category mood
        const progressions: Record<string, number[][]> = {
            tech_pluck: [
                [55, 59, 62, 67], // G
                [52, 55, 59, 64], // Em
                [48, 52, 55, 60], // C
                [50, 54, 57, 62], // D
            ],
            fashion_piano: [
                [53, 57, 60, 64], // Fmaj7
                [50, 53, 57, 60], // Dm7
                [46, 50, 53, 57], // Bbmaj7
                [48, 52, 55, 58], // C7
            ],
            food_groove: [
                [48, 52, 55, 59], // Cmaj7
                [57, 60, 64, 67], // Am7
                [53, 57, 60, 64], // Fmaj7
                [55, 59, 62, 65], // G7
            ],
            unboxing_pulse: [
                [52, 55, 59, 62], // Em7
                [48, 52, 55, 59], // Cmaj7
                [55, 59, 62, 66], // Gmaj7
                [50, 54, 57, 62], // D
            ],
        };

        const chords = progressions[state.music_mood] || progressions.tech_pluck;
        const drumEntryTime = duration * 0.45; // Drums enter around midpoint for energy lift

        for (let bar = 0; bar < totalBars; bar++) {
            const barStart = bar * barSec;
            if (barStart >= duration - 0.1) break;
            const chord = chords[bar % chords.length];

            // Warm pad + bass root per bar
            triggerTone(ctx, masterComp, barStart, barSec * 0.96, midiToFreq(chord[0] - 12), 'sine', 0.22, 0.04);
            chord.slice(1).forEach((note) => {
                triggerTone(ctx, masterComp, barStart, barSec * 0.92, midiToFreq(note), 'triangle', 0.065, 0.08);
            });

            // Plucks / arpeggios every eighth or quarter beat
            const subdiv = state.music_mood === 'fashion_piano' ? 4 : 8;
            for (let step = 0; step < subdiv; step++) {
                const t = barStart + step * (barSec / subdiv);
                if (t >= duration - 0.1) break;
                const n = chord[step % chord.length] + 12;
                triggerTone(ctx, masterComp, t, beatSec * 0.45, midiToFreq(n), 'sine', 0.08, 0.008);
            }

            // Percussion after midpoint (or light hats before)
            for (let q = 0; q < 4; q++) {
                const qt = barStart + q * beatSec;
                if (qt >= duration - 0.1) break;
                if (qt >= drumEntryTime) {
                    if (q === 0 || q === 2) triggerKick(ctx, masterComp, qt, 0.28);
                    triggerHiHat(ctx, masterComp, noise, qt + beatSec * 0.5, q === 3);
                } else if (q % 2 === 1) {
                    triggerHiHat(ctx, masterComp, noise, qt, false);
                }
            }
        }
    }

    // Trigger per-beat SFX at exact beat timestamps
    if (state.sfx_enabled && Array.isArray(state.beats)) {
        state.beats.forEach((b, idx) => {
            const t = Math.max(0.02, Number(b.start_sec) || 0);
            if (idx === 0 && b.sfx === 'none') return;
            triggerSfx(ctx, masterComp, noise, b.sfx || 'whoosh', t);
        });
    }

    return ctx.startRendering();
}

export function audioBufferToWavBlob(buffer: AudioBuffer): Blob {
    const numCh = buffer.numberOfChannels;
    const len = buffer.length;
    const sampleRate = buffer.sampleRate;
    const dataSize = len * numCh * 2;
    const ab = new ArrayBuffer(44 + dataSize);
    const view = new DataView(ab);

    const writeStr = (offset: number, s: string) => {
        for (let i = 0; i < s.length; i++) view.setUint8(offset + i, s.charCodeAt(i));
    };

    writeStr(0, 'RIFF');
    view.setUint32(4, 36 + dataSize, true);
    writeStr(8, 'WAVE');
    writeStr(12, 'fmt ');
    view.setUint32(16, 16, true);
    view.setUint16(20, 1, true);
    view.setUint16(22, numCh, true);
    view.setUint32(24, sampleRate, true);
    view.setUint32(28, sampleRate * numCh * 2, true);
    view.setUint16(32, numCh * 2, true);
    view.setUint16(34, 16, true);
    writeStr(36, 'data');
    view.setUint32(40, dataSize, true);

    const channels = Array.from({ length: numCh }, (_, c) => buffer.getChannelData(c));
    let pos = 44;
    for (let i = 0; i < len; i++) {
        for (let c = 0; c < numCh; c++) {
            const s = Math.max(-1, Math.min(1, channels[c][i]));
            view.setInt16(pos, s < 0 ? s * 0x8000 : s * 0x7fff, true);
            pos += 2;
        }
    }

    return new Blob([ab], { type: 'audio/wav' });
}
