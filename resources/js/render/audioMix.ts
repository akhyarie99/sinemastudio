import {
    createPopAccentBuffer,
    createProceduralBgmBuffer,
    createWhooshBuffer,
    resolveBgmMood,
    type MotionBgmMood,
    type MotionSfxEvent,
} from '@/render/motion/audioFx';

export interface AudioTrackInput {
    url: string;
    startMs: number;
    durationMs: number;
}

export interface MixAudioOptions {
    voiceTracks: AudioTrackInput[];
    bgmUrl?: string | null;
    bgmVolume?: number; // 0..1, default 0.35
    bgmMood?: MotionBgmMood;
    bgmHintText?: string;
    sfxEvents?: MotionSfxEvent[];
    totalDurationMs: number;
    sampleRate?: number;
}

export async function decodeAudioUrl(ctx: BaseAudioContext, url: string): Promise<AudioBuffer> {
    const response = await fetch(url, { credentials: 'include' });
    if (!response.ok) {
        throw new Error(`Gagal memuat audio (${response.status})`);
    }
    const arrayBuffer = await response.arrayBuffer();
    return ctx.decodeAudioData(arrayBuffer);
}

/**
 * Mix sequential voice tracks + looped BGM with -12 dB ducking (200ms envelope) during voice activity.
 */
export async function mixProjectAudio(options: MixAudioOptions): Promise<AudioBuffer> {
    const sampleRate = options.sampleRate ?? 44100;
    const totalSamples = Math.max(sampleRate, Math.ceil((options.totalDurationMs / 1000) * sampleRate));
    const offline = new OfflineAudioContext(2, totalSamples, sampleRate);

    const voiceWindows: Array<{ startSec: number; endSec: number }> = [];

    for (const track of options.voiceTracks) {
        const buffer = await decodeAudioUrl(offline, track.url);
        const source = offline.createBufferSource();
        source.buffer = buffer;
        source.connect(offline.destination);
        const startSec = Math.max(0, track.startMs / 1000);
        source.start(startSec);
        voiceWindows.push({
            startSec,
            endSec: startSec + Math.min(buffer.duration, track.durationMs / 1000),
        });
    }

    const totalSec = Math.max(1, options.totalDurationMs / 1000);
    const hasCustomBgm = Boolean(options.bgmUrl);
    const hasProceduralBgm = !hasCustomBgm && options.bgmMood !== undefined && options.bgmMood !== 'none';

    if (hasCustomBgm || hasProceduralBgm) {
        const bgmBuffer = hasCustomBgm && options.bgmUrl
            ? await decodeAudioUrl(offline, options.bgmUrl)
            : createProceduralBgmBuffer(
                  offline,
                  resolveBgmMood(options.bgmMood ?? 'auto', options.bgmHintText ?? ''),
                  totalSec,
              );
        const bgmSource = offline.createBufferSource();
        bgmSource.buffer = bgmBuffer;
        bgmSource.loop = hasCustomBgm;

        const gainNode = offline.createGain();
        const baseVol = Math.max(0, Math.min(1, options.bgmVolume ?? (hasCustomBgm ? 0.35 : 0.72)));
        const duckVol = baseVol * Math.pow(10, -10 / 20); // -10 dB during voice
        const envSec = 0.2;

        gainNode.gain.setValueAtTime(baseVol, 0);
        for (const win of voiceWindows) {
            const rampDownStart = Math.max(0, win.startSec - envSec);
            gainNode.gain.linearRampToValueAtTime(baseVol, rampDownStart);
            gainNode.gain.linearRampToValueAtTime(duckVol, win.startSec);
            gainNode.gain.setValueAtTime(duckVol, win.endSec);
            gainNode.gain.linearRampToValueAtTime(baseVol, win.endSec + envSec);
        }

        bgmSource.connect(gainNode);
        gainNode.connect(offline.destination);
        bgmSource.start(0);
    }

    if (options.sfxEvents && options.sfxEvents.length > 0) {
        const whooshBuf = createWhooshBuffer(offline);
        const popBuf = createPopAccentBuffer(offline);
        for (const ev of options.sfxEvents) {
            if (ev.timeSec < 0 || ev.timeSec >= totalSec - 0.05) {
                continue;
            }
            const src = offline.createBufferSource();
            src.buffer = ev.kind === 'whoosh' ? whooshBuf : popBuf;
            const g = offline.createGain();
            g.gain.value = 0.75;
            src.connect(g);
            g.connect(offline.destination);
            src.start(ev.timeSec);
        }
    }

    return offline.startRendering();
}
