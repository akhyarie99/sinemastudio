import { ArrayBufferTarget, Muxer } from 'mp4-muxer';
import { mixProjectAudio } from '@/render/audioMix';
import { getMotionRenderer } from '@/render/motion/renderers';
import { buildMotionSfxEvents, type MotionBgmMood } from '@/render/motion/audioFx';
import {
    drawKineticKeywordAccentOverlay,
    resolveSceneStyleForFusion,
    resolveStoryPalette,
} from '@/render/motion/renderers/shared';
import type {
    KineticStyleConfig,
    MotionFusionMode,
    MotionPlanData,
    StickmanStyleConfig,
} from '@/render/motion/renderers/types';
import { drawPodcastFrame, resolveActiveTurnIndex, type PodcastTurnMedia } from '@/render/podcast/renderer';
import type { PodcastState } from '@/render/podcast/types';
import {
    DEFAULT_SUBTITLE_STYLE,
    drawSubtitle,
    splitIntoSubtitleChunks,
    type SubtitleCanvasStyle,
} from '@/render/subtitles';
import {
    buildTimeline,
    resolveAspectDimensions,
    type MergerSceneInput,
} from '@/render/timeline';
import {
    drawTimelineFrame,
    type LoadedMediaMap,
    type MergerRenderSettings,
} from '@/render/timelineCompositor';

export interface RenderProgress {
    phase: 'audio' | 'video' | 'muxing' | 'done';
    percent: number;
}

const AVC_CODEC_CANDIDATES = [
    'avc1.4d002a', // Main Profile Level 4.2
    'avc1.42002a', // Baseline Profile Level 4.2
    'avc1.420028', // Baseline Profile Level 4.0
    'avc1.640028', // High Profile Level 4.0
    'avc1.42001f', // Baseline Profile Level 3.1
];

async function findSupportedVideoConfig(
    width: number,
    height: number,
    bitrate: number,
    fps: number,
    hardwareAcceleration: HardwareAcceleration = 'no-preference',
): Promise<VideoEncoderConfig | null> {
    if (typeof VideoEncoder === 'undefined') {
        return null;
    }

    const evenW = width & ~1;
    const evenH = height & ~1;

    for (const codec of AVC_CODEC_CANDIDATES) {
        const config: VideoEncoderConfig = {
            codec,
            width: evenW,
            height: evenH,
            bitrate,
            framerate: fps,
            hardwareAcceleration,
            avc: { format: 'avc' },
        };

        try {
            const check = await VideoEncoder.isConfigSupported(config);
            if (check.supported) {
                return check.config ?? config;
            }
        } catch {
            // Try next candidate.
        }
    }

    return null;
}

export async function isWebCodecsSupported(width = 720, height = 1280): Promise<boolean> {
    if (typeof VideoEncoder === 'undefined' || typeof AudioEncoder === 'undefined') {
        return false;
    }

    try {
        const videoConfig =
            (await findSupportedVideoConfig(width, height, 4_000_000, 30, 'no-preference')) ??
            (await findSupportedVideoConfig(width, height, 4_000_000, 30, 'prefer-software'));
        const aCheck = await AudioEncoder.isConfigSupported({
            codec: 'mp4a.40.2',
            numberOfChannels: 2,
            sampleRate: 44100,
            bitrate: 128_000,
        });
        return Boolean(videoConfig && aCheck.supported);
    } catch {
        return false;
    }
}

interface Mp4EncodePassOptions {
    width: number;
    height: number;
    bitrate: number;
    fps: number;
    totalFrames: number;
    audioBuffer: AudioBuffer;
    signal?: AbortSignal;
    onProgress?: (p: RenderProgress) => void;
    renderFrame: (ctx: CanvasRenderingContext2D, frameIdx: number, width: number, height: number) => Promise<void> | void;
}

async function encodeSinglePassToMp4(
    options: Mp4EncodePassOptions,
    videoConfig: VideoEncoderConfig,
): Promise<Blob> {
    const evenW = options.width & ~1;
    const evenH = options.height & ~1;
    const target = new ArrayBufferTarget();
    const muxer = new Muxer({
        target,
        video: { codec: 'avc', width: evenW, height: evenH },
        audio: { codec: 'aac', numberOfChannels: 2, sampleRate: 44100 },
        fastStart: 'in-memory',
    });

    let fatalError: Error | null = null;
    let hasVideoDecoderConfig = false;
    let videoChunksCount = 0;
    const frameDurationUs = Math.max(1, Math.round(1_000_000 / options.fps));
    const audioChunkDurationUs = Math.round((1024 / 44100) * 1_000_000);

    const videoEncoder = new VideoEncoder({
        output: (chunk, meta) => {
            try {
                const safeMeta = meta
                    ? {
                          ...meta,
                          decoderConfig: meta.decoderConfig
                              ? {
                                    ...meta.decoderConfig,
                                    colorSpace: meta.decoderConfig.colorSpace ?? undefined,
                                }
                              : undefined,
                      }
                    : undefined;

                const bytes = new Uint8Array(chunk.byteLength);
                chunk.copyTo(bytes);
                const chunkDurationUs =
                    typeof chunk.duration === 'number' && Number.isFinite(chunk.duration) && chunk.duration >= 0
                        ? chunk.duration
                        : frameDurationUs;

                muxer.addVideoChunkRaw(bytes, chunk.type, chunk.timestamp, chunkDurationUs, safeMeta);

                if (safeMeta?.decoderConfig?.description) {
                    hasVideoDecoderConfig = true;
                }
                videoChunksCount++;
            } catch (err) {
                fatalError = err instanceof Error ? err : new Error(String(err));
            }
        },
        error: (err) => {
            fatalError = err instanceof Error ? err : new Error(String(err));
        },
    });

    const audioEncoder = new AudioEncoder({
        output: (chunk, meta) => {
            try {
                const bytes = new Uint8Array(chunk.byteLength);
                chunk.copyTo(bytes);
                const chunkDurationUs =
                    typeof chunk.duration === 'number' && Number.isFinite(chunk.duration) && chunk.duration >= 0
                        ? chunk.duration
                        : audioChunkDurationUs;
                muxer.addAudioChunkRaw(bytes, chunk.type, chunk.timestamp, chunkDurationUs, meta);
            } catch (err) {
                fatalError = err instanceof Error ? err : new Error(String(err));
            }
        },
        error: (err) => {
            fatalError = err instanceof Error ? err : new Error(String(err));
        },
    });

    try {
        videoEncoder.configure(videoConfig);
        audioEncoder.configure({
            codec: 'mp4a.40.2',
            numberOfChannels: 2,
            sampleRate: 44100,
            bitrate: 128_000,
        });

        await encodeAudioBuffer(audioEncoder, options.audioBuffer, () => fatalError);

        const canvas = document.createElement('canvas');
        canvas.width = evenW;
        canvas.height = evenH;
        const ctx = canvas.getContext('2d');
        if (!ctx) {
            throw new Error('Tidak dapat menginisialisasi Canvas 2D.');
        }

        for (let frameIdx = 0; frameIdx < options.totalFrames; frameIdx++) {
            if (options.signal?.aborted) {
                throw new Error('Render dibatalkan.');
            }
            if (fatalError) {
                throw fatalError;
            }

            await options.renderFrame(ctx, frameIdx, evenW, evenH);

            // Prevent GPU/software encoder queue overflow on multi-minute renders.
            while (videoEncoder.encodeQueueSize > 6) {
                if (fatalError) {
                    throw fatalError;
                }
                await new Promise((r) => setTimeout(r, 4));
            }

            const timestampUs = Math.round((frameIdx / options.fps) * 1_000_000);
            const frame = new VideoFrame(canvas, { timestamp: timestampUs, duration: frameDurationUs });
            try {
                videoEncoder.encode(frame, { keyFrame: frameIdx % (options.fps * 2) === 0 });
            } finally {
                frame.close();
            }

            if (frameIdx % 15 === 0) {
                const pct = 10 + Math.round((frameIdx / options.totalFrames) * 85);
                options.onProgress?.({ phase: 'video', percent: pct });
                await new Promise((r) => setTimeout(r, 0));
            }
        }

        if (fatalError) {
            throw fatalError;
        }

        options.onProgress?.({ phase: 'muxing', percent: 96 });
        await videoEncoder.flush();
        await audioEncoder.flush();

        if (fatalError) {
            throw fatalError;
        }
        if (!hasVideoDecoderConfig || videoChunksCount === 0) {
            throw new Error('Encoder video tidak menghasilkan konfigurasi frame keyframe.');
        }

        muxer.finalize();
        options.onProgress?.({ phase: 'done', percent: 100 });
        return new Blob([target.buffer], { type: 'video/mp4' });
    } finally {
        try {
            if (videoEncoder.state !== 'closed') {
                videoEncoder.close();
            }
        } catch {
            // Ignore cleanup errors.
        }
        try {
            if (audioEncoder.state !== 'closed') {
                audioEncoder.close();
            }
        } catch {
            // Ignore cleanup errors.
        }
    }
}

async function encodeWithHardwareAndSoftwareFallback(options: Mp4EncodePassOptions): Promise<Blob> {
    const primaryConfig = await findSupportedVideoConfig(
        options.width,
        options.height,
        options.bitrate,
        options.fps,
        'no-preference',
    );
    const softwareConfig = await findSupportedVideoConfig(
        options.width,
        options.height,
        options.bitrate,
        options.fps,
        'prefer-software',
    );

    if (primaryConfig) {
        try {
            return await encodeSinglePassToMp4(options, primaryConfig);
        } catch (err) {
            if (options.signal?.aborted || !softwareConfig) {
                throw err;
            }
            // Retry with Chromium's software H.264 encoder when GPU/MediaFoundation drops decoderConfig.
            return await encodeSinglePassToMp4(options, softwareConfig);
        }
    }

    if (!softwareConfig) {
        throw new Error(
            'Browser Anda belum mendukung WebCodecs H.264/AAC untuk render MP4. Gunakan Chrome/Edge terbaru.',
        );
    }

    return await encodeSinglePassToMp4(options, softwareConfig);
}

export interface MotionRenderOptions {
    plan: MotionPlanData;
    audioUrl?: string | null;
    audioDurationMs?: number;
    syncOffsetMs?: number;
    showSubtitle: boolean;
    subtitleStyle?: SubtitleCanvasStyle;
    kineticConfig?: KineticStyleConfig;
    stickmanConfig?: StickmanStyleConfig;
    secondaryStyle?: string | null;
    fusionMode?: MotionFusionMode;
    bgmMood?: MotionBgmMood;
    bgmUrl?: string | null;
    enableSfx?: boolean;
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

        const bgmHint = (plan.scenes ?? [])
            .slice(0, 3)
            .map((s) => `${s.title_big ?? ''} ${s.narration ?? ''}`)
            .join(' ');
        const sfxEvents = options.enableSfx !== false ? buildMotionSfxEvents(plan) : [];

        const audioBuffer = await mixProjectAudio({
            voiceTracks: options.audioUrl
                ? [{ url: options.audioUrl, startMs: 0, durationMs: totalMs }]
                : [],
            bgmUrl: options.bgmUrl,
            bgmMood: options.bgmMood ?? 'auto',
            bgmHintText: bgmHint,
            sfxEvents,
            totalDurationMs: totalMs,
            sampleRate: 44100,
        });

        const renderPlan: MotionPlanData = {
            ...plan,
            ...(options.kineticConfig ? { kinetic: options.kineticConfig } : {}),
            ...(options.stickmanConfig ? { stickman: options.stickmanConfig } : {}),
            ...(options.secondaryStyle !== undefined ? { secondary_style: options.secondaryStyle } : {}),
            ...(options.fusionMode !== undefined ? { fusion_mode: options.fusionMode } : {}),
        };
        const subChunks = options.showSubtitle
            ? renderPlan.scenes.flatMap((scene) =>
                  splitIntoSubtitleChunks(scene.narration || scene.subtitle || '', scene.duration_ms, scene.start_ms, isPortrait ? 28 : 42, 2),
              )
            : [];
        const subStyle = options.subtitleStyle ?? DEFAULT_SUBTITLE_STYLE;

        const syncOffsetMs = options.syncOffsetMs ?? 0;
        const storyPalette = resolveStoryPalette(renderPlan);

        const motionVideos = new Map<number, HTMLVideoElement>();
        for (let i = 0; i < renderPlan.scenes.length; i++) {
            const vUrl = renderPlan.scenes[i]?.video_url;
            if (!vUrl) continue;
            const vid = await loadOffscreenVideo(vUrl);
            if (vid) motionVideos.set(i, vid);
        }

        try {
            return await encodeWithHardwareAndSoftwareFallback({
                width,
                height,
                bitrate: 4_000_000,
                fps,
                totalFrames,
                audioBuffer,
                signal: options.signal,
                onProgress: options.onProgress,
                renderFrame: async (ctx, frameIdx, w, h) => {
                    const rawTimeMs = (frameIdx / fps) * 1000;
                    const timeMs = Math.max(0, Math.min(totalMs, rawTimeMs + syncOffsetMs));
                    const sceneIndex = renderPlan.scenes.findIndex((s) => timeMs >= s.start_ms && timeMs < s.start_ms + s.duration_ms);
                    const resolvedIdx = sceneIndex >= 0 ? sceneIndex : Math.max(0, renderPlan.scenes.length - 1);
                    const scene = renderPlan.scenes[resolvedIdx];

                    const localSec = Math.max(0, (timeMs - scene.start_ms) / 1000);
                    const activeStyle = resolveSceneStyleForFusion(renderPlan, scene, resolvedIdx);
                    const vidEl = motionVideos.get(resolvedIdx);

                    if (vidEl) {
                        const dur = Number.isFinite(vidEl.duration) && vidEl.duration > 0 ? vidEl.duration : 5;
                        await seekVideoElement(vidEl, localSec % dur);
                        drawCoverVideoFrame(ctx, vidEl, w, h);
                    } else {
                        getMotionRenderer(activeStyle)(ctx, localSec, scene, renderPlan, w, h);
                    }

                    if (renderPlan.fusion_mode === 'kinetic_overlay' && activeStyle !== 'kinetic') {
                        drawKineticKeywordAccentOverlay(ctx, localSec, scene, storyPalette, w, h);
                    }

                    if (options.showSubtitle) {
                        const activeChunk = subChunks.find((c) => timeMs >= c.startMs && timeMs < c.endMs) ?? null;
                        if (activeChunk) {
                            const ratio = (timeMs - activeChunk.startMs) / Math.max(1, activeChunk.endMs - activeChunk.startMs);
                            drawSubtitle(ctx, w, h, activeChunk, subStyle, 'bottom', 'medium', ratio);
                        }
                    }
                },
            });
        } finally {
            motionVideos.forEach((v) => {
                v.removeAttribute('src');
                v.load();
            });
        }
    } finally {
        await wakeLock?.release().catch(() => {});
    }
}

export async function encodeAudioBuffer(
    encoder: AudioEncoder,
    buffer: AudioBuffer,
    getFatalError?: () => Error | null,
): Promise<void> {
    const sampleRate = buffer.sampleRate;
    const channels = buffer.numberOfChannels;
    const length = buffer.length;
    const chunkSize = 1024;

    const ch0 = buffer.getChannelData(0);
    const ch1 = channels > 1 ? buffer.getChannelData(1) : ch0;

    for (let offset = 0; offset < length; offset += chunkSize) {
        const fatal = getFatalError?.();
        if (fatal) {
            throw fatal;
        }
        while (encoder.encodeQueueSize > 16) {
            const err = getFatalError?.();
            if (err) {
                throw err;
            }
            await new Promise((r) => setTimeout(r, 2));
        }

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
        try {
            encoder.encode(audioData);
        } finally {
            audioData.close();
        }
    }
}

export interface TimelineRenderOptions {
    scenes: MergerSceneInput[];
    settings: MergerRenderSettings;
    bgmUrl?: string | null;
    bgmVolume?: number;
    logoUrl?: string | null;
    onProgress?: (p: RenderProgress) => void;
    signal?: AbortSignal;
}

export async function renderTimelineToMp4(options: TimelineRenderOptions): Promise<Blob> {
    const { width, height, bitrate } = resolveAspectDimensions(options.settings.aspect);
    const fps = 30;

    const supported = await isWebCodecsSupported(width, height);
    if (!supported) {
        throw new Error(
            'Browser Anda belum mendukung WebCodecs H.264/AAC untuk render MP4. Gunakan Chrome/Edge terbaru.',
        );
    }

    let wakeLock: WakeLockSentinel | null = null;
    try {
        if ('wakeLock' in navigator) {
            wakeLock = await navigator.wakeLock.request('screen');
        }
    } catch {
        // WakeLock best-effort.
    }

    const media: LoadedMediaMap = {
        images: new Map(),
        videos: new Map(),
        logo: null,
    };

    try {
        const built = buildTimeline(options.scenes);
        const totalMs = Math.max(2000, built.totalDurationMs);
        const totalFrames = Math.max(1, Math.ceil((totalMs / 1000) * fps));

        options.onProgress?.({ phase: 'audio', percent: 5 });

        if (options.logoUrl && options.settings.watermarkType === 'logo') {
            const resp = await fetch(options.logoUrl, { credentials: 'include' });
            if (resp.ok) {
                media.logo = await createImageBitmap(await resp.blob());
            }
        }

        const audioBuffer = await mixProjectAudio({
            voiceTracks: built.voiceWindows.map((w) => ({
                url: w.url,
                startMs: w.startMs,
                durationMs: w.durationMs,
            })),
            bgmUrl: options.bgmUrl,
            bgmVolume: options.bgmVolume ?? 0.35,
            totalDurationMs: totalMs,
            sampleRate: 44100,
        });

        const subChunks = options.settings.subtitleEnabled
            ? options.scenes.flatMap((sc) => {
                  const firstClip = built.clips.find((c) => c.sceneId === sc.id);
                  const sceneClips = built.clips.filter((c) => c.sceneId === sc.id);
                  const dur = sceneClips.reduce((acc, c) => acc + c.durationMs, 0);
                  return firstClip ? splitIntoSubtitleChunks(sc.narration, dur, firstClip.startMs) : [];
              })
            : [];

        const loadedIds = new Set<number>();
        const ensureLoaded = async (idx: number): Promise<void> => {
            const clip = built.clips[idx];
            if (!clip || loadedIds.has(clip.shotId)) {
                return;
            }
            loadedIds.add(clip.shotId);
            if (clip.videoUrl) {
                const vid = await loadOffscreenVideo(clip.videoUrl);
                if (vid) {
                    media.videos.set(clip.shotId, vid);
                    return;
                }
            }
            if (clip.imageUrl) {
                const res = await fetch(clip.imageUrl, { credentials: 'include' });
                if (res.ok) {
                    media.images.set(clip.shotId, await createImageBitmap(await res.blob()));
                }
            }
        };

        return await encodeWithHardwareAndSoftwareFallback({
            width,
            height,
            bitrate,
            fps,
            totalFrames,
            audioBuffer,
            signal: options.signal,
            onProgress: options.onProgress,
            renderFrame: async (ctx, frameIdx, w, h) => {
                const timeMs = (frameIdx / fps) * 1000;
                const clipIndex = Math.max(
                    0,
                    built.clips.findIndex((c) => timeMs >= c.startMs && timeMs < c.endMs),
                );

                await ensureLoaded(clipIndex);
                await ensureLoaded(clipIndex + 1);

                const activeClip = built.clips[clipIndex];
                if (activeClip) {
                    const vidEl = media.videos.get(activeClip.shotId);
                    if (vidEl) {
                        const dur = Number.isFinite(vidEl.duration) && vidEl.duration > 0 ? vidEl.duration : 5;
                        const targetSec = (Math.max(0, timeMs - activeClip.startMs) / 1000) % dur;
                        await seekVideoElement(vidEl, targetSec);
                    }
                }

                if (clipIndex >= 2) {
                    const oldClip = built.clips[clipIndex - 2];
                    const oldBmp = media.images.get(oldClip.shotId);
                    if (oldBmp && 'close' in oldBmp) {
                        oldBmp.close();
                        media.images.delete(oldClip.shotId);
                    }
                    const oldVid = media.videos.get(oldClip.shotId);
                    if (oldVid) {
                        oldVid.removeAttribute('src');
                        oldVid.load();
                        media.videos.delete(oldClip.shotId);
                    }
                }

                drawTimelineFrame(ctx, timeMs, built.clips, subChunks, media, options.settings, w, h);
            },
        });
    } finally {
        for (const bmp of media.images.values()) {
            if ('close' in bmp) {
                bmp.close();
            }
        }
        for (const vid of media.videos.values()) {
            vid.removeAttribute('src');
            vid.load();
        }
        if (media.logo && 'close' in media.logo) {
            media.logo.close();
        }
        await wakeLock?.release().catch(() => {});
    }
}

async function loadOffscreenVideo(url: string): Promise<HTMLVideoElement | null> {
    const vid = document.createElement('video');
    vid.src = url;
    vid.crossOrigin = 'anonymous';
    vid.muted = true;
    vid.playsInline = true;
    vid.preload = 'auto';
    await new Promise<void>((resolve) => {
        const done = () => resolve();
        vid.addEventListener('loadeddata', done, { once: true });
        vid.addEventListener('error', done, { once: true });
    });
    if (vid.videoWidth > 0 && vid.videoHeight > 0) {
        return vid;
    }
    return null;
}

async function seekVideoElement(vid: HTMLVideoElement, targetSec: number): Promise<void> {
    if (Math.abs(vid.currentTime - targetSec) <= 0.015) {
        return;
    }
    await new Promise<void>((resolve) => {
        let settled = false;
        const finish = () => {
            if (!settled) {
                settled = true;
                vid.removeEventListener('seeked', finish);
                resolve();
            }
        };
        vid.addEventListener('seeked', finish, { once: true });
        vid.currentTime = targetSec;
        setTimeout(finish, 80);
    });
}

function drawCoverVideoFrame(ctx: CanvasRenderingContext2D, vid: HTMLVideoElement, width: number, height: number): void {
    const vw = vid.videoWidth || width;
    const vh = vid.videoHeight || height;
    const scale = Math.max(width / vw, height / vh);
    const dw = vw * scale;
    const dh = vh * scale;
    ctx.fillStyle = '#020617';
    ctx.fillRect(0, 0, width, height);
    ctx.drawImage(vid, (width - dw) / 2, (height - dh) / 2, dw, dh);
}

export interface PodcastRenderOptions {
    state: PodcastState;
    title: string;
    aspectRatio: '16:9' | '9:16';
    audioUrl?: string | null;
    audioDurationMs?: number;
    onProgress?: (p: RenderProgress) => void;
    signal?: AbortSignal;
}

export async function renderPodcastToMp4(options: PodcastRenderOptions): Promise<Blob> {
    const isPortrait = options.aspectRatio === '9:16';
    const width = isPortrait ? 720 : 1280;
    const height = isPortrait ? 1280 : 720;
    const fps = 30;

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

    const turnMedia = new Map<number, PodcastTurnMedia>();
    const videoElements: HTMLVideoElement[] = [];
    const bitmaps: ImageBitmap[] = [];

    try {
        const lastTurnEnd = options.state.turns.reduce((max, t) => Math.max(max, t.end_ms || 0), 0);
        const totalMs = Math.max(2500, options.audioDurationMs || 0, lastTurnEnd);
        const totalFrames = Math.max(1, Math.ceil((totalMs / 1000) * fps));

        options.onProgress?.({ phase: 'audio', percent: 5 });

        if (options.state.visual_mode === 'storyboard') {
            for (let i = 0; i < options.state.turns.length; i++) {
                const t = options.state.turns[i];
                if (t.video_url) {
                    const vid = document.createElement('video');
                    vid.src = t.video_url;
                    vid.crossOrigin = 'anonymous';
                    vid.muted = true;
                    vid.playsInline = true;
                    vid.preload = 'auto';
                    await new Promise<void>((resolve) => {
                        const done = () => resolve();
                        vid.addEventListener('loadeddata', done, { once: true });
                        vid.addEventListener('error', done, { once: true });
                    });
                    if (vid.videoWidth > 0 && vid.videoHeight > 0) {
                        videoElements.push(vid);
                        turnMedia.set(i, { kind: 'video', source: vid, width: vid.videoWidth, height: vid.videoHeight });
                        continue;
                    }
                }
                if (t.image_url) {
                    try {
                        const resp = await fetch(t.image_url, { credentials: 'include' });
                        if (resp.ok) {
                            const bmp = await createImageBitmap(await resp.blob());
                            bitmaps.push(bmp);
                            turnMedia.set(i, { kind: 'image', source: bmp, width: bmp.width, height: bmp.height });
                        }
                    } catch {
                        // Fall back cleanly if single image fetch fails.
                    }
                }
            }
        }

        const audioBuffer = await mixProjectAudio({
            voiceUrl: options.audioUrl ?? null,
            bgmUrl: null,
            bgmVolume: 0,
            totalDurationMs: totalMs,
            sampleRate: 44100,
        });

        return await encodeWithHardwareAndSoftwareFallback({
            width,
            height,
            bitrate: isPortrait ? 3_500_000 : 4_800_000,
            fps,
            totalFrames,
            audioBuffer,
            signal: options.signal,
            onProgress: options.onProgress,
            renderFrame: async (ctx, frameIdx, w, h) => {
                const timeMs = (frameIdx / fps) * 1000;
                if (options.state.visual_mode === 'storyboard') {
                    const activeIdx = resolveActiveTurnIndex(options.state.turns, timeMs);
                    const m = activeIdx >= 0 ? turnMedia.get(activeIdx) : undefined;
                    if (m && m.kind === 'video') {
                        const vid = m.source as HTMLVideoElement;
                        const turn = options.state.turns[activeIdx];
                        const dur = Number.isFinite(vid.duration) && vid.duration > 0 ? vid.duration : 5;
                        const targetSec = (Math.max(0, timeMs - turn.start_ms) / 1000) % dur;
                        if (Math.abs(vid.currentTime - targetSec) > 0.015) {
                            await new Promise<void>((resolve) => {
                                let settled = false;
                                const finish = () => {
                                    if (!settled) {
                                        settled = true;
                                        vid.removeEventListener('seeked', finish);
                                        resolve();
                                    }
                                };
                                vid.addEventListener('seeked', finish, { once: true });
                                vid.currentTime = targetSec;
                                setTimeout(finish, 80);
                            });
                        }
                    }
                }

                drawPodcastFrame(ctx, {
                    state: options.state,
                    title: options.title,
                    timeMs,
                    width: w,
                    height: h,
                    turnMedia,
                });
            },
        });
    } finally {
        for (const bmp of bitmaps) {
            if ('close' in bmp) bmp.close();
        }
        videoElements.forEach((v) => {
            v.removeAttribute('src');
            v.load();
        });
        await wakeLock?.release().catch(() => {});
    }
}
