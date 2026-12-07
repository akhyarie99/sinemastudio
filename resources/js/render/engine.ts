import { ArrayBufferTarget, Muxer } from 'mp4-muxer';
import { mixProjectAudio } from '@/render/audioMix';
import { getMotionRenderer } from '@/render/motion/renderers';
import type { MotionPlanData } from '@/render/motion/renderers/types';
import {
    DEFAULT_SUBTITLE_STYLE,
    drawSubtitle,
    splitIntoSubtitleChunks,
    type SubtitleCanvasStyle,
} from '@/render/subtitles';

export interface RenderProgress {
    phase: 'audio' | 'video' | 'muxing' | 'done';
    percent: number;
}

export async function isWebCodecsSupported(width = 720, height = 1280): Promise<boolean> {
    if (typeof VideoEncoder === 'undefined' || typeof AudioEncoder === 'undefined') {
        return false;
    }

    try {
        const vCheck = await VideoEncoder.isConfigSupported({
            codec: 'avc1.42001f',
            width,
            height,
            bitrate: 4_000_000,
            framerate: 30,
        });
        const aCheck = await AudioEncoder.isConfigSupported({
            codec: 'mp4a.40.2',
            numberOfChannels: 2,
            sampleRate: 44100,
            bitrate: 128_000,
        });
        return Boolean(vCheck.supported && aCheck.supported);
    } catch {
        return false;
    }
}

export interface MotionRenderOptions {
    plan: MotionPlanData;
    audioUrl?: string | null;
    audioDurationMs?: number;
    showSubtitle: boolean;
    subtitleStyle?: SubtitleCanvasStyle;
    onProgress?: (p: RenderProgress) => void;
    signal?: AbortSignal;
}

export async function renderMotionToMp4(options: MotionRenderOptions): Promise<Blob> {
    const { plan } = options;
    const isPortrait = plan.orientation === '9:16';
    const width = isPortrait ? 720 : 1280;
    const height = isPortrait ? 1280 : 720;
    const fps = plan.fps || 30;

    const supported = await isWebCodecsSupported(width, height);
    if (!supported) {
        throw new Error(
            'Browser Anda belum mendukung WebCodecs H.264/AAC untuk render MP4 langsung. Gunakan Chrome/Edge terbaru.',
        );
    }

    let wakeLock: WakeLockSentinel | null = null;
    try {
        if ('wakeLock' in navigator) {
            wakeLock = await navigator.wakeLock.request('screen');
        }
    } catch {
        // WakeLock is best-effort.
    }

    try {
        const planTotalMs = plan.scenes.reduce((sum, s) => sum + s.duration_ms, 0) || 5000;
        const totalMs = Math.max(planTotalMs, options.audioDurationMs ?? 0);
        const totalFrames = Math.max(1, Math.ceil((totalMs / 1000) * fps));

        options.onProgress?.({ phase: 'audio', percent: 5 });

        const audioBuffer = await mixProjectAudio({
            voiceTracks: options.audioUrl
                ? [{ url: options.audioUrl, startMs: 0, durationMs: totalMs }]
                : [],
            totalDurationMs: totalMs,
            sampleRate: 44100,
        });

        const target = new ArrayBufferTarget();
        const muxer = new Muxer({
            target,
            video: { codec: 'avc', width, height },
            audio: { codec: 'aac', numberOfChannels: 2, sampleRate: 44100 },
            fastStart: 'in-memory',
        });

        const videoEncoder = new VideoEncoder({
            output: (chunk, meta) => muxer.addVideoChunk(chunk, meta),
            error: (err) => {
                throw err;
            },
        });

        videoEncoder.configure({
            codec: 'avc1.42001f',
            width,
            height,
            bitrate: 4_000_000,
            framerate: fps,
        });

        const audioEncoder = new AudioEncoder({
            output: (chunk, meta) => muxer.addAudioChunk(chunk, meta),
            error: (err) => {
                throw err;
            },
        });

        audioEncoder.configure({
            codec: 'mp4a.40.2',
            numberOfChannels: 2,
            sampleRate: 44100,
            bitrate: 128_000,
        });

        // Encode audio in 1024-sample frames
        await encodeAudioBuffer(audioEncoder, audioBuffer);

        const canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;
        const ctx = canvas.getContext('2d');
        if (!ctx) {
            throw new Error('Tidak dapat menginisialisasi Canvas 2D.');
        }

        const renderer = getMotionRenderer(plan.style);
        const subChunks = options.showSubtitle
            ? plan.scenes.flatMap((scene) =>
                  splitIntoSubtitleChunks(scene.subtitle || scene.narration, scene.duration_ms, scene.start_ms),
              )
            : [];
        const subStyle = options.subtitleStyle ?? DEFAULT_SUBTITLE_STYLE;

        for (let frameIdx = 0; frameIdx < totalFrames; frameIdx++) {
            if (options.signal?.aborted) {
                throw new Error('Render dibatalkan.');
            }

            const timeMs = (frameIdx / fps) * 1000;
            const scene =
                plan.scenes.find((s) => timeMs >= s.start_ms && timeMs < s.start_ms + s.duration_ms) ??
                plan.scenes[plan.scenes.length - 1];

            const localSec = Math.max(0, (timeMs - scene.start_ms) / 1000);
            renderer(ctx, localSec, scene, plan, width, height);

            if (options.showSubtitle) {
                const activeChunk = subChunks.find((c) => timeMs >= c.startMs && timeMs < c.endMs) ?? null;
                if (activeChunk) {
                    const ratio = (timeMs - activeChunk.startMs) / Math.max(1, activeChunk.endMs - activeChunk.startMs);
                    drawSubtitle(ctx, width, height, activeChunk, subStyle, 'bottom', 'medium', ratio);
                }
            }

            const timestampUs = Math.round((frameIdx / fps) * 1_000_000);
            const frame = new VideoFrame(canvas, { timestamp: timestampUs });
            videoEncoder.encode(frame, { keyFrame: frameIdx % (fps * 2) === 0 });
            frame.close();

            if (frameIdx % 15 === 0) {
                const pct = 10 + Math.round((frameIdx / totalFrames) * 85);
                options.onProgress?.({ phase: 'video', percent: pct });
                await new Promise((r) => setTimeout(r, 0));
            }
        }

        options.onProgress?.({ phase: 'muxing', percent: 96 });
        await videoEncoder.flush();
        await audioEncoder.flush();
        muxer.finalize();

        options.onProgress?.({ phase: 'done', percent: 100 });
        return new Blob([target.buffer], { type: 'video/mp4' });
    } finally {
        await wakeLock?.release().catch(() => {});
    }
}

export async function encodeAudioBuffer(encoder: AudioEncoder, buffer: AudioBuffer): Promise<void> {
    const sampleRate = buffer.sampleRate;
    const channels = buffer.numberOfChannels;
    const length = buffer.length;
    const chunkSize = 1024;

    const ch0 = buffer.getChannelData(0);
    const ch1 = channels > 1 ? buffer.getChannelData(1) : ch0;

    for (let offset = 0; offset < length; offset += chunkSize) {
        const frames = Math.min(chunkSize, length - offset);
        const planar = new Float32Array(frames * 2);
        planar.set(ch0.subarray(offset, offset + frames), 0);
        planar.set(ch1.subarray(offset, offset + frames), frames);

        const audioData = new AudioData({
            format: 'f32-planar',
            sampleRate,
            numberOfFrames: frames,
            numberOfChannels: 2,
            timestamp: Math.round((offset / sampleRate) * 1_000_000),
            data: planar,
        });
        encoder.encode(audioData);
        audioData.close();
    }
}
