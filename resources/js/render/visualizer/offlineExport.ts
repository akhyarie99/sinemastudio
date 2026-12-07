import { ArrayBufferTarget, FileSystemWritableFileStreamTarget, Muxer } from 'mp4-muxer';
import { clamp } from '@/render/visualizer/lyrics';
import { VisualizerCanvasEngine } from '@/render/visualizer/renderer';
import type { BgMediaRuntime, ImageLayer, LyricLine, VisualizerSettings } from '@/render/visualizer/types';

export interface OfflineExportOptions {
    audioBuffer: AudioBuffer;
    settings: VisualizerSettings;
    bgMedia: BgMediaRuntime[];
    logoImg: HTMLImageElement | null;
    imgLayers: ImageLayer[];
    lyrics: LyricLine[];
    signal?: AbortSignal;
    writableStream?: FileSystemWritableFileStream | null;
    onProgress?: (info: { frame: number; total: number; percent: number; etaMinutes: number }) => void;
}

export function createFftAnalyzer(N: number): (mono: Float32Array, pos: number, out: Uint8Array, prev: Float32Array, tau: number) => void {
    const rev = new Uint32Array(N);
    const cs = new Float32Array(N / 2);
    const sn = new Float32Array(N / 2);
    const win = new Float32Array(N);
    const re = new Float32Array(N);
    const im = new Float32Array(N);
    const bits = Math.log2(N);

    for (let i = 0; i < N; i++) {
        let r = 0;
        for (let b = 0; b < bits; b++) {
            if (i & (1 << b)) r |= 1 << (bits - 1 - b);
        }
        rev[i] = r;
        win[i] = 0.42 - 0.5 * Math.cos((2 * Math.PI * i) / N) + 0.08 * Math.cos((4 * Math.PI * i) / N);
    }

    for (let i = 0; i < N / 2; i++) {
        cs[i] = Math.cos((2 * Math.PI * i) / N);
        sn[i] = -Math.sin((2 * Math.PI * i) / N);
    }

    return (mono, pos, out, prev, tau) => {
        im.fill(0);
        for (let i = 0; i < N; i++) {
            const j = pos - N + i;
            re[rev[i]] = (j >= 0 && j < mono.length ? mono[j] : 0) * win[i];
        }
        for (let size = 2; size <= N; size <<= 1) {
            const h = size >> 1;
            const stp = N / size;
            for (let b0 = 0; b0 < N; b0 += size) {
                for (let k = 0; k < h; k++) {
                    const wr = cs[k * stp];
                    const wi = sn[k * stp];
                    const x = b0 + k;
                    const y = x + h;
                    const tr = re[y] * wr - im[y] * wi;
                    const ti = re[y] * wi + im[y] * wr;
                    re[y] = re[x] - tr;
                    im[y] = im[x] - ti;
                    re[x] += tr;
                    im[x] += ti;
                }
            }
        }
        for (let k = 0; k < N / 2; k++) {
            const m = Math.hypot(re[k], im[k]) / N;
            prev[k] = tau * prev[k] + (1 - tau) * m;
            out[k] = clamp(Math.floor((255 * (20 * Math.log10(prev[k] + 1e-12) + 100)) / 70), 0, 255);
        }
    };
}

async function seekBgVideos(ct: number, totalDur: number, settings: VisualizerSettings, bg: BgMediaRuntime[]): Promise<void> {
    if (!bg.length) return;
    const N = bg.length;
    const fit = settings.bgm === 'fit';
    const D = Math.max(2, fit ? (totalDur || N * 10) / N : settings.bgd);
    const Tg = Math.min(settings.bgt, D / 2);
    let idx = Math.floor(ct / D);
    idx = fit ? Math.min(idx, N - 1) : idx % N;
    const T = Math.min(bg[idx].td || Tg, D / 2);
    const loc = ct - Math.floor(ct / D) * D;
    const nx = fit ? (idx < N - 1 ? idx + 1 : -1) : (idx + 1) % N;
    const p = nx >= 0 && N > 1 ? clamp((loc - (D - T)) / T, 0, 1) : 0;
    const sl = fit ? idx : Math.floor(ct / D);
    const jobs: Array<Promise<void>> = [];

    const seekOne = (b: BgMediaRuntime, start: number) => {
        if (!b.v || !b.el) return;
        const vid = b.el as HTMLVideoElement;
        const vd = vid.duration || 1;
        const target = (((ct - start) % vd) + vd) % vd;
        if (Math.abs(vid.currentTime - target) < 0.001) return;
        jobs.push(
            new Promise((resolve) => {
                let done = false;
                const finish = () => {
                    if (!done) {
                        done = true;
                        vid.removeEventListener('seeked', finish);
                        resolve();
                    }
                };
                vid.addEventListener('seeked', finish);
                setTimeout(finish, 800);
                vid.currentTime = target;
            }),
        );
    };

    seekOne(bg[idx], sl * D - (bg[idx].kt || 0));
    if (p > 0 && nx >= 0) seekOne(bg[nx], (sl + 1) * D - T);
    await Promise.all(jobs);
}

export async function renderVisualizerOfflineMp4(opts: OfflineExportOptions): Promise<{ blob: Blob | null; totalFrames: number; fps: number }> {
    if (typeof VideoEncoder === 'undefined' || typeof AudioEncoder === 'undefined' || typeof VideoFrame === 'undefined') {
        throw new Error('Browser belum mendukung WebCodecs. Gunakan Chrome atau Edge terbaru, atau pakai Rekam Video.');
    }

    const { audioBuffer, settings, bgMedia, logoImg, imgLayers, lyrics } = opts;
    const [wRaw, hRaw] = settings.rs.split('x').map(Number);
    const Wd = (wRaw || 1280) & ~1;
    const Hd = (hRaw || 720) & ~1;
    const fps = settings.ofps || 30;
    const sr = audioBuffer.sampleRate;
    const nch = Math.min(2, audioBuffer.numberOfChannels);
    const totalFrames = Math.max(1, Math.ceil(audioBuffer.duration * fps));

    const px = Wd * Hd;
    const lv = px > 2.2e6 ? '640033' : fps > 30 ? '64002A' : '640028';
    const bitrate = Math.max(2, settings.rb || 10) * 1_000_000;
    let vcfg: VideoEncoderConfig = { codec: `avc1.${lv}`, width: Wd, height: Hd, bitrate, framerate: fps };
    const vCheck = await VideoEncoder.isConfigSupported(vcfg);
    if (!vCheck.supported) {
        vcfg = { codec: 'avc1.4d002a', width: Wd, height: Hd, bitrate: Math.min(bitrate, 8_000_000), framerate: fps };
        const fallbackCheck = await VideoEncoder.isConfigSupported(vcfg);
        if (!fallbackCheck.supported) {
            throw new Error('Encoder H.264 untuk resolusi ini tidak didukung browser. Coba resolusi lebih kecil.');
        }
    }

    let acfg: AudioEncoderConfig = { codec: 'mp4a.40.2', sampleRate: sr, numberOfChannels: nch, bitrate: 192000 };
    let acodec: 'aac' | 'opus' = 'aac';
    if (!(await AudioEncoder.isConfigSupported(acfg)).supported) {
        acfg = { codec: 'opus', sampleRate: sr, numberOfChannels: nch, bitrate: 192000 };
        acodec = 'opus';
        if (!(await AudioEncoder.isConfigSupported(acfg)).supported) {
            throw new Error('Encoder audio tidak didukung browser ini.');
        }
    }

    const offscreen = document.createElement('canvas');
    offscreen.width = Wd;
    offscreen.height = Hd;
    const engine = new VisualizerCanvasEngine(offscreen);
    engine.resetForOffline();

    const ch: Float32Array[] = [];
    for (let c = 0; c < nch; c++) ch.push(audioBuffer.getChannelData(c));
    const mono = new Float32Array(audioBuffer.length);
    for (let i = 0; i < audioBuffer.length; i++) {
        let v = 0;
        for (let c = 0; c < nch; c++) v += ch[c][i];
        mono[i] = v / nch;
    }

    const target = opts.writableStream ? new FileSystemWritableFileStreamTarget(opts.writableStream) : new ArrayBufferTarget();
    const mux = new Muxer({
        target,
        video: { codec: 'avc', width: Wd, height: Hd, frameRate: fps },
        audio: { codec: acodec, numberOfChannels: nch, sampleRate: sr },
        fastStart: opts.writableStream ? false : 'in-memory',
    });

    let encodeError: Error | null = null;
    const venc = new VideoEncoder({
        output: (chunk, meta) => mux.addVideoChunk(chunk, meta),
        error: (e) => {
            encodeError = e instanceof Error ? e : new Error(String(e));
        },
    });
    venc.configure(vcfg);

    const aenc = new AudioEncoder({
        output: (chunk, meta) => mux.addAudioChunk(chunk, meta),
        error: (e) => {
            encodeError = e instanceof Error ? e : new Error(String(e));
        },
    });
    aenc.configure(acfg);

    let ap = 0;
    const feedAudio = (untilSec: number) => {
        const end = Math.min(audioBuffer.length, Math.floor(untilSec * sr));
        while (ap < end) {
            const n = Math.min(4096, audioBuffer.length - ap);
            const interleaved = new Float32Array(n * nch);
            for (let c = 0; c < nch; c++) interleaved.set(ch[c].subarray(ap, ap + n), c * n);
            const ad = new AudioData({
                format: 'f32-planar',
                sampleRate: sr,
                numberOfFrames: n,
                numberOfChannels: nch,
                timestamp: Math.round((ap / sr) * 1e6),
                data: interleaved,
            });
            aenc.encode(ad);
            ad.close();
            ap += n;
        }
    };

    const fd = new Uint8Array(1024);
    const wd = new Uint8Array(2048);
    const prev = new Float32Array(1024);
    const fft = createFftAnalyzer(2048);
    const tau = Math.pow(0.8, 60 / fps);

    bgMedia.forEach((b) => {
        if (b.v && b.el) {
            (b.el as HTMLVideoElement).pause();
            b.act = false;
        }
    });

    const t0 = performance.now();
    try {
        for (let f = 0; f < totalFrames && !encodeError; f++) {
            if (opts.signal?.aborted) {
                throw new DOMException('Render dibatalkan.', 'AbortError');
            }
            const ot = f / fps;
            const pos = Math.floor(ot * sr) + 1024;
            fft(mono, pos, fd, prev, tau);
            for (let i = 0; i < 2048; i++) {
                const j = pos - 2048 + i;
                wd[i] = clamp(Math.round(128 + 128 * (j >= 0 && j < mono.length ? mono[j] : 0)), 0, 255);
            }

            await seekBgVideos(ot, audioBuffer.duration, settings, bgMedia);

            engine.renderFrame(
                ot,
                audioBuffer.duration,
                1000 / fps,
                { active: true, freq: fd, wave: wd },
                settings,
                bgMedia,
                logoImg,
                imgLayers,
                lyrics,
                {
                    isPlaying: true,
                    isOffline: true,
                    showGuides: false,
                    dragTarget: 'none',
                    selectedSpLayerIdx: -1,
                    selectedImgLayerIdx: -1,
                },
            );

            const vf = new VideoFrame(offscreen, { timestamp: Math.round((f * 1e6) / fps), duration: Math.round(1e6 / fps) });
            venc.encode(vf, { keyFrame: f % (fps * 2) === 0 });
            vf.close();

            feedAudio(ot + 1);
            while (venc.encodeQueueSize > 8 && !encodeError) {
                await new Promise((r) => setTimeout(r, 4));
            }

            if (f % 10 === 0 || f === totalFrames - 1) {
                const elapsedSec = (performance.now() - t0) / 1000;
                const etaSec = f > 0 ? (elapsedSec / f) * (totalFrames - f) : 0;
                opts.onProgress?.({
                    frame: f + 1,
                    total: totalFrames,
                    percent: Math.round(((f + 1) / totalFrames) * 100),
                    etaMinutes: Math.max(1, Math.ceil(etaSec / 60)),
                });
                await new Promise((r) => setTimeout(r, 0));
            }
        }

        if (encodeError) throw encodeError;

        feedAudio(1e9);
        await venc.flush();
        await aenc.flush();
        mux.finalize();

        if (opts.writableStream) {
            await opts.writableStream.close();
            return { blob: null, totalFrames, fps };
        }

        const buffer = (target as ArrayBufferTarget).buffer;
        return { blob: new Blob([buffer], { type: 'video/mp4' }), totalFrames, fps };
    } catch (err) {
        try {
            venc.close();
            aenc.close();
        } catch {
            // ignore cleanup errors
        }
        if (opts.writableStream) {
            try {
                await opts.writableStream.abort();
            } catch {
                // ignore abort errors
            }
        }
        throw err;
    }
}
