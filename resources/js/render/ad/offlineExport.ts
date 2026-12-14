import { ArrayBufferTarget, FileSystemWritableFileStreamTarget, Muxer } from 'mp4-muxer';
import { synthesizeAdAudioBuffer } from '@/render/ad/audioEngine';
import { renderAdFrame } from '@/render/ad/canvasRenderer';
import type { AdMediaCache, AdState } from '@/render/ad/types';

export interface AdOfflineExportOptions {
    state: AdState;
    cache: AdMediaCache;
    aspectRatio: string;
    quality: '720p' | '1080p';
    signal?: AbortSignal;
    writableStream?: FileSystemWritableFileStream | null;
    onProgress?: (info: { frame: number; total: number; percent: number }) => void;
}

async function seekBeatVideosForTime(t: number, state: AdState, cache: AdMediaCache): Promise<void> {
    const activeBeat = state.beats.find((b) => t >= b.start_sec && t <= b.end_sec);
    if (!activeBeat || !activeBeat.media_is_video || !activeBeat.media_asset_uuid) return;
    const vid = cache.videos.get(activeBeat.media_asset_uuid);
    if (!vid || !vid.duration || Number.isNaN(vid.duration)) return;

    const localT = (t - activeBeat.start_sec) % Math.max(0.5, vid.duration);
    if (Math.abs(vid.currentTime - localT) > 0.03) {
        await new Promise<void>((resolve) => {
            const onSeeked = () => {
                vid.removeEventListener('seeked', onSeeked);
                resolve();
            };
            vid.addEventListener('seeked', onSeeked);
            vid.currentTime = localT;
            setTimeout(() => {
                vid.removeEventListener('seeked', onSeeked);
                resolve();
            }, 120);
        });
    }
}

export async function exportAdOfflineMp4(opts: AdOfflineExportOptions): Promise<{ blob: Blob | null; totalFrames: number }> {
    const { state, cache, aspectRatio, quality } = opts;
    const isPortrait = aspectRatio === '9:16';
    const w = isPortrait ? (quality === '1080p' ? 1080 : 720) : quality === '1080p' ? 1920 : 1280;
    const h = isPortrait ? (quality === '1080p' ? 1920 : 1280) : quality === '1080p' ? 1080 : 720;
    const fps = 30;
    const duration = Math.max(8, Number(state.duration_sec) || 20);
    const totalFrames = Math.ceil(duration * fps);

    const audioBuffer = await synthesizeAdAudioBuffer(state);
    const sr = audioBuffer.sampleRate;
    const nch = audioBuffer.numberOfChannels;
    const chData = Array.from({ length: nch }, (_, c) => audioBuffer.getChannelData(c));

    const target = opts.writableStream
        ? new FileSystemWritableFileStreamTarget(opts.writableStream)
        : new ArrayBufferTarget();

    const mux = new Muxer({
        target,
        video: { codec: 'avc', width: w, height: h },
        audio: { codec: 'aac', sampleRate: sr, numberOfChannels: nch },
        fastStart: opts.writableStream ? false : 'in-memory',
    });

    let encodeError: Error | null = null;
    const venc = new VideoEncoder({
        output: (chunk, meta) => mux.addVideoChunk(chunk, meta),
        error: (e) => {
            encodeError = e instanceof Error ? e : new Error(String(e));
        },
    });

    const bitrate = quality === '1080p' ? 10_000_000 : 6_000_000;
    let codecStr = w * h > 1920 * 1080 ? 'avc1.640033' : 'avc1.640028';
    const sup = await VideoEncoder.isConfigSupported({ codec: codecStr, width: w, height: h, bitrate, framerate: fps });
    if (!sup.supported) {
        codecStr = 'avc1.42001f';
    }
    venc.configure({ codec: codecStr, width: w, height: h, bitrate, framerate: fps });

    const aenc = new AudioEncoder({
        output: (chunk, meta) => mux.addAudioChunk(chunk, meta),
        error: (e) => {
            encodeError = e instanceof Error ? e : new Error(String(e));
        },
    });
    aenc.configure({ codec: 'mp4a.40.2', sampleRate: sr, numberOfChannels: nch, bitrate: 192_000 });

    const mainCanvas = document.createElement('canvas');
    mainCanvas.width = w;
    mainCanvas.height = h;
    const mainCtx = mainCanvas.getContext('2d')!;

    // Optional 3-subframe averaging buffer for crisp authentic motion blur (zero CSS filter artifacts)
    const subCanvas = state.motion_blur ? document.createElement('canvas') : null;
    if (subCanvas) {
        subCanvas.width = w;
        subCanvas.height = h;
    }
    const subCtx = subCanvas ? subCanvas.getContext('2d') : null;

    let audioPos = 0;
    const feedAudioUntil = (sec: number) => {
        const end = Math.min(audioBuffer.length, Math.floor(sec * sr));
        while (audioPos < end) {
            const n = Math.min(4096, audioBuffer.length - audioPos);
            const interleaved = new Float32Array(n * nch);
            for (let c = 0; c < nch; c++) {
                interleaved.set(chData[c].subarray(audioPos, audioPos + n), c * n);
            }
            const ad = new AudioData({
                format: 'f32-planar',
                sampleRate: sr,
                numberOfFrames: n,
                numberOfChannels: nch,
                timestamp: Math.round((audioPos / sr) * 1e6),
                data: interleaved,
            });
            aenc.encode(ad);
            ad.close();
            audioPos += n;
        }
    };

    try {
        for (let f = 0; f < totalFrames && !encodeError; f++) {
            if (opts.signal?.aborted) {
                throw new DOMException('Render iklan dibatalkan.', 'AbortError');
            }
            const t = f / fps;
            await seekBeatVideosForTime(t, state, cache);

            if (state.motion_blur && subCanvas && subCtx) {
                const subCount = 3;
                const subDt = 1 / (fps * subCount);
                mainCtx.clearRect(0, 0, w, h);
                for (let s = 0; s < subCount; s++) {
                    renderAdFrame(subCtx, t + s * subDt, w, h, state, cache, { showGuides: false });
                    mainCtx.save();
                    mainCtx.globalAlpha = 1 / (s + 1);
                    mainCtx.drawImage(subCanvas, 0, 0);
                    mainCtx.restore();
                }
            } else {
                renderAdFrame(mainCtx, t, w, h, state, cache, { showGuides: false });
            }

            const vf = new VideoFrame(mainCanvas, {
                timestamp: Math.round((f * 1e6) / fps),
                duration: Math.round(1e6 / fps),
            });
            venc.encode(vf, { keyFrame: f % (fps * 2) === 0 });
            vf.close();

            feedAudioUntil(t + 1);
            while (venc.encodeQueueSize > 8 && !encodeError) {
                await new Promise((r) => setTimeout(r, 4));
            }

            if (f % 8 === 0 || f === totalFrames - 1) {
                opts.onProgress?.({
                    frame: f + 1,
                    total: totalFrames,
                    percent: Math.round(((f + 1) / totalFrames) * 100),
                });
                await new Promise((r) => setTimeout(r, 0));
            }
        }

        if (encodeError) throw encodeError;
        feedAudioUntil(duration + 1);
        await Promise.all([venc.flush(), aenc.flush()]);
        venc.close();
        aenc.close();
        mux.finalize();

        if (opts.writableStream) {
            await opts.writableStream.close();
            return { blob: null, totalFrames };
        }
        const buf = (target as ArrayBufferTarget).buffer;
        return { blob: new Blob([buf], { type: 'video/mp4' }), totalFrames };
    } catch (err) {
        try {
            venc.close();
            aenc.close();
        } catch {
            // ignore
        }
        throw err;
    }
}
