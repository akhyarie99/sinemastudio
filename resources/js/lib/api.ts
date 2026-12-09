import axios, { AxiosError } from 'axios';
import type {
    ApiKeyItem,
    ApiKeyProviderName,
    CatalogResponse,
    CreditLedgerItem,
} from '@/types/studio';

const http = axios.create({
    headers: {
        'X-Requested-With': 'XMLHttpRequest',
        Accept: 'application/json',
    },
    withCredentials: true,
});

export interface ApiErrorPayload {
    message: string;
    code?: string;
    retryable?: boolean;
}

export function extractApiError(error: unknown): ApiErrorPayload {
    if (error instanceof AxiosError && error.response?.data) {
        const data = error.response.data as Partial<ApiErrorPayload>;
        if (typeof data.message === 'string' && data.message.length > 0) {
            return {
                message: data.message,
                code: data.code,
                retryable: data.retryable,
            };
        }
    }

    if (error instanceof Error && !(error instanceof AxiosError) && error.message.length > 0) {
        return {
            message: error.message,
            retryable: true,
        };
    }

    return {
        message: 'Terjadi gangguan koneksi. Silakan coba lagi.',
        retryable: true,
    };
}

export const api = {
    async getCatalog(): Promise<CatalogResponse> {
        const { data } = await http.get<CatalogResponse>('/api/catalog');
        return data;
    },

    async getCredits(): Promise<{ credit_balance: number; ledger: CreditLedgerItem[] }> {
        const { data } = await http.get<{ credit_balance: number; ledger: CreditLedgerItem[] }>('/api/credits');
        return data;
    },

    async getKeys(provider: ApiKeyProviderName): Promise<{
        keys: ApiKeyItem[];
        counts: { gemini: number; cloudflare: number; max: number };
    }> {
        const { data } = await http.get(`/api/keys/${provider}`);
        return data;
    },

    async testKey(provider: ApiKeyProviderName, payload: Record<string, unknown>): Promise<{
        message: string;
        key?: ApiKeyItem;
    }> {
        const { data } = await http.post(`/api/keys/${provider}/test`, payload);
        return data;
    },

    async saveKey(provider: ApiKeyProviderName, payload: Record<string, unknown>): Promise<{
        message: string;
        key: ApiKeyItem;
        counts: { gemini: number; cloudflare: number; max: number };
    }> {
        const { data } = await http.post(`/api/keys/${provider}`, payload);
        return data;
    },

    async deleteKey(provider: ApiKeyProviderName, keyId: number): Promise<{
        message: string;
        counts: { gemini: number; cloudflare: number; max: number };
    }> {
        const { data } = await http.delete(`/api/keys/${provider}/${keyId}`);
        return data;
    },

    async dismissAnnouncement(version: number): Promise<{ dismissed_announcement_version: number }> {
        const { data } = await http.post('/api/preferences/dismiss-announcement', { version });
        return data;
    },

    async updateLocale(locale: 'id' | 'en'): Promise<{ locale: 'id' | 'en' }> {
        const { data } = await http.patch('/api/preferences/locale', { locale });
        return data;
    },

    async createProject(payload: Record<string, unknown>): Promise<{ project: { uuid: string; type: string; title: string } }> {
        const { data } = await http.post('/api/projects', payload);
        return data;
    },

    async generateMotionScript(
        projectUuid: string,
        idea: string,
        durationMinutes: number,
        languageCode?: string,
    ): Promise<{ job: { uuid: string } }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/motion/script`, {
            idea,
            duration_minutes: durationMinutes,
            ...(languageCode ? { language_code: languageCode } : {}),
        });
        return data;
    },

    async generateMotionVoice(
        projectUuid: string,
        scriptText: string,
        voiceId: number,
        styleNote?: string,
    ): Promise<{ job: { uuid: string } }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/motion/voice`, {
            script_text: scriptText,
            voice_id: voiceId,
            style_note: styleNote || null,
        });
        return data;
    },

    async generateVoiceScript(
        projectUuid: string,
        payload: { idea: string; duration_minutes: number; language_code?: string; tone?: string },
    ): Promise<{ job: { uuid: string } }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/voice/script`, payload);
        return data;
    },

    async generateVoiceAudio(
        projectUuid: string,
        scriptText: string,
        voiceId: number,
        styleNote?: string,
    ): Promise<{ job: { uuid: string } }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/voice/audio`, {
            script_text: scriptText,
            voice_id: voiceId,
            style_note: styleNote || null,
        });
        return data;
    },

    async vocalizeArabicText(text: string): Promise<{ vocalized_text: string }> {
        const { data } = await http.post<{ vocalized_text: string }>('/api/tools/arabic-harakat', { text });
        return data;
    },

    async saveVisualizerState(
        projectUuid: string,
        payload: { title?: string; aspect_ratio?: string; state: Record<string, unknown>; bg_media?: Array<Record<string, unknown>> },
    ): Promise<{ message: string; title: string }> {
        const { data } = await http.put(`/api/projects/${projectUuid}/visualizer/state`, payload);
        return data;
    },

    async uploadVisualizerAudio(
        projectUuid: string,
        file: File,
        durationMs?: number,
    ): Promise<{ asset_uuid: string; name: string; url: string; duration_ms: number | null }> {
        const form = new FormData();
        form.append('audio', file);
        if (durationMs && Number.isFinite(durationMs)) {
            form.append('duration_ms', String(Math.round(durationMs)));
        }
        const { data } = await http.post(`/api/projects/${projectUuid}/visualizer/audio`, form);
        return data;
    },

    async uploadVisualizerMedia(
        projectUuid: string,
        file: File,
    ): Promise<{ asset_uuid: string; name: string; is_video: boolean; url: string }> {
        const form = new FormData();
        form.append('file', file);
        const { data } = await http.post(`/api/projects/${projectUuid}/visualizer/media`, form);
        return data;
    },

    async uploadVisualizerLogo(
        projectUuid: string,
        file: File,
    ): Promise<{ asset_uuid: string; url: string }> {
        const form = new FormData();
        form.append('logo', file);
        const { data } = await http.post(`/api/projects/${projectUuid}/visualizer/logo`, form);
        return data;
    },

    async syncVisualizerLyrics(
        projectUuid: string,
        payload: { audio_base64: string; mode: 'align' | 'tr'; language?: string; lines?: string[] },
    ): Promise<{ items: Array<Record<string, unknown>> }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/visualizer/sync`, payload);
        return data;
    },

    async uploadMotionAudio(
        projectUuid: string,
        file: File,
        durationMs: number,
        scriptText?: string,
    ): Promise<{ asset_uuid: string; audio_url: string; duration_ms: number; plan?: Record<string, unknown> | null }> {
        const form = new FormData();
        form.append('audio', file);
        form.append('duration_ms', String(Math.round(durationMs)));
        if (scriptText) {
            form.append('script_text', scriptText);
        }
        const { data } = await http.post(`/api/projects/${projectUuid}/motion/upload-audio`, form);
        return data;
    },

    async generateMotionPlan(
        projectUuid: string,
        payload: { script_text: string; orientation: '9:16' | '16:9'; show_subtitle: boolean; director_note?: string },
    ): Promise<{ job: { uuid: string } }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/motion/plan`, payload);
        return data;
    },

    async saveMotionPlan(
        projectUuid: string,
        plan: Record<string, unknown>,
    ): Promise<{ message: string; motion_plan: { plan: Record<string, unknown>; auto_fix_log: string[] } }> {
        const { data } = await http.put(`/api/projects/${projectUuid}/motion/plan`, { plan });
        return data;
    },

    async getJob(jobUuid: string): Promise<{
        uuid: string;
        status: string;
        result: Record<string, unknown> | null;
        error_message: string | null;
    }> {
        const { data } = await http.get(`/api/jobs/${jobUuid}`);
        return data;
    },

    async authorizeRender(projectUuid: string): Promise<{
        allowed: boolean;
        free_left: number;
        cost: number;
        authorize_token: string | null;
        reason: string | null;
    }> {
        const { data } = await http.post('/api/render/authorize', { project_uuid: projectUuid });
        return data;
    },

    async completeRender(payload: {
        authorize_token: string;
        output_aspect: string;
        duration_ms: number;
    }): Promise<{ credit_balance: number; free_left: number }> {
        const { data } = await http.post('/api/render/complete', payload);
        return data;
    },

    async updateProject(projectUuid: string, payload: Record<string, unknown>): Promise<{ project: Record<string, unknown> }> {
        const { data } = await http.patch(`/api/projects/${projectUuid}`, payload);
        return data;
    },

    async generateAngles(projectUuid: string, topic: string, languageCode: string): Promise<{ job: { uuid: string } }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/angles`, {
            topic,
            language_code: languageCode,
        });
        return data;
    },

    async generateScript(projectUuid: string, angleIndex: number, durationMinutes: number): Promise<{ job: { uuid: string } }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/script`, {
            angle_index: angleIndex,
            duration_minutes: durationMinutes,
        });
        return data;
    },

    async saveCharacterDna(projectUuid: string, formData: FormData): Promise<{ message: string; updated_shots: number }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/character-dna`, formData);
        return data;
    },

    async updateScene(sceneId: number, payload: Record<string, unknown>): Promise<{ scene: Record<string, unknown> }> {
        const { data } = await http.patch(`/api/scenes/${sceneId}`, payload);
        return data;
    },

    async generateSceneVoice(sceneId: number): Promise<{ job: { uuid: string } }> {
        const { data } = await http.post(`/api/scenes/${sceneId}/voice`);
        return data;
    },

    async updateShot(shotId: number, payload: Record<string, unknown>): Promise<{ shot: Record<string, unknown> }> {
        const { data } = await http.patch(`/api/shots/${shotId}`, payload);
        return data;
    },

    async generateShotImage(shotId: number, route: 'cloudflare' | 'pro', aspect: string): Promise<{ job: { uuid: string } }> {
        const { data } = await http.post(`/api/shots/${shotId}/image`, { route, aspect });
        return data;
    },

    async uploadShotMedia(shotId: number, file: File): Promise<{ asset_uuid: string; url: string; is_video: boolean }> {
        const form = new FormData();
        form.append('file', file);
        const { data } = await http.post(`/api/shots/${shotId}/upload`, form);
        return data;
    },

    async startBatch(
        projectUuid: string,
        payload: {
            scene_voice_ids: number[];
            shot_image_ids: number[];
            gap_seconds: number;
            aspect: string;
            route?: 'cloudflare' | 'pro';
        },
    ): Promise<{ batch: { uuid: string; status: string; total: number; done: number; failed: number } }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/batches`, payload);
        return data;
    },

    async cancelBatch(batchUuid: string): Promise<void> {
        await http.post(`/api/batches/${batchUuid}/cancel`);
    },

    async retryFailedBatch(batchUuid: string): Promise<{ batch: { uuid: string; status: string; total: number; done: number; failed: number } }> {
        const { data } = await http.post(`/api/batches/${batchUuid}/retry-failed`);
        return data;
    },

    async getTopups(): Promise<{ orders: Array<Record<string, unknown>> }> {
        const { data } = await http.get('/api/topups');
        return data;
    },

    async createTopup(packageSlug: string): Promise<{ order: Record<string, unknown>; payment_url: string }> {
        const { data } = await http.post('/api/topups', { package_slug: packageSlug });
        return data;
    },

    async purchaseRenderGuarantee(projectUuid: string): Promise<{ credit_balance: number; has_guarantee: boolean }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/render-guarantee`);
        return data;
    },

    async uploadProjectBgm(projectUuid: string, file: File): Promise<{ asset_uuid: string; url: string }> {
        const form = new FormData();
        form.append('audio', file);
        const { data } = await http.post(`/api/projects/${projectUuid}/bgm`, form);
        return data;
    },

    async uploadWatermarkLogo(projectUuid: string, file: File): Promise<{ asset_uuid: string; url: string }> {
        const form = new FormData();
        form.append('logo', file);
        const { data } = await http.post(`/api/projects/${projectUuid}/watermark-logo`, form);
        return data;
    },

    async uploadSceneVoice(sceneId: number, file: File, durationMs: number): Promise<{ url: string; duration_ms: number }> {
        const form = new FormData();
        form.append('audio', file);
        form.append('duration_ms', String(Math.round(durationMs)));
        const { data } = await http.post(`/api/scenes/${sceneId}/upload-voice`, form);
        return data;
    },

    async applyCameraAll(
        projectUuid: string,
        cameraEffect: string,
    ): Promise<{ message?: string; shot_effects?: Record<string, string> }> {
        const { data } = await http.post<{ message?: string; shot_effects?: Record<string, string> }>(
            `/api/projects/${projectUuid}/apply-camera-all`,
            { camera_effect: cameraEffect },
        );
        return data;
    },

    async generateShotVideo(
        shotId: number,
        payload: { model_slug: string; video_prompt: string; aspect: string; duration: number },
    ): Promise<{ job: { uuid: string } }> {
        const { data } = await http.post(`/api/shots/${shotId}/video`, payload);
        return data;
    },

    async duplicateProject(projectUuid: string): Promise<{ project: Record<string, unknown> }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/duplicate`);
        return data;
    },

    async deleteProject(projectUuid: string): Promise<void> {
        await http.delete(`/api/projects/${projectUuid}`);
    },

    async exportProject(projectUuid: string): Promise<Record<string, unknown>> {
        const { data } = await http.get<Record<string, unknown>>(`/api/projects/${projectUuid}/export`);
        return data;
    },

    async importProject(payload: Record<string, unknown>): Promise<{ project: Record<string, unknown> }> {
        const { data } = await http.post('/api/projects/import', { data: payload });
        return data;
    },

    async adminToggleBan(userId: number, isBanned: boolean, reason?: string): Promise<void> {
        await http.post(`/admin/users/${userId}/ban`, { is_banned: isBanned, banned_reason: reason });
    },

    async adminUpdateUser(
        userId: number,
        payload: { name: string; email: string; phone_wa?: string | null; role: 'user' | 'admin'; credit_balance?: number },
    ): Promise<void> {
        await http.put(`/admin/users/${userId}`, payload);
    },

    async adminDeleteUser(userId: number): Promise<void> {
        await http.delete(`/admin/users/${userId}`);
    },

    async adminAdjustCredits(userId: number, delta: number, note?: string): Promise<void> {
        await http.post(`/admin/users/${userId}/credits`, { delta, note });
    },

    async adminToggleModel(modelId: number): Promise<void> {
        await http.post(`/admin/models/${modelId}/toggle`);
    },

    async adminCreateAnnouncement(title: string, bodyMd: string): Promise<void> {
        await http.post('/admin/announcements', { title, body_md: bodyMd });
    },

    async adminToggleProFlag(enabled: boolean): Promise<void> {
        await http.post('/admin/feature-flag', { enabled });
    },

    async adminWaStatus(): Promise<{ success: boolean; connected?: boolean; simulated?: boolean; error?: string | null }> {
        const { data } = await http.get('/admin/gateway/wa-status');
        return data;
    },

    async adminTestEmail(payload: { email: string; subject?: string; message?: string }): Promise<{ message: string }> {
        const { data } = await http.post('/admin/gateway/test-email', payload);
        return data;
    },

    async adminTestWa(payload: { phone: string; message?: string }): Promise<{ message: string }> {
        const { data } = await http.post('/admin/gateway/test-wa', payload);
        return data;
    },

    async updatePhoneWa(phoneWa: string, name?: string): Promise<{ phone_wa: string; name: string; message: string }> {
        const { data } = await http.post('/api/account/phone-wa', {
            phone_wa: phoneWa,
            ...(name ? { name } : {}),
        });
        return data;
    },

    async getAutopilotSchedules(): Promise<{
        schedules: Record<string, unknown>[];
        free_renders_left: number;
        credit_balance: number;
    }> {
        const { data } = await http.get('/api/autopilot/schedules');
        return data;
    },

    async generateAutopilotTopics(baseTopic: string, count: number, languageCode = 'id'): Promise<{ topics: string[] }> {
        const { data } = await http.post('/api/autopilot/topics', {
            base_topic: baseTopic,
            count,
            language_code: languageCode,
        });
        return data;
    },

    async createAutopilotSchedule(payload: Record<string, unknown>): Promise<{ schedule: Record<string, unknown>; message: string }> {
        const { data } = await http.post('/api/autopilot/schedules', payload);
        return data;
    },

    async runAutopilotNow(scheduleUuid: string): Promise<{ dispatched: number; schedules: Record<string, unknown>[] }> {
        const { data } = await http.post(`/api/autopilot/schedules/${scheduleUuid}/run-now`);
        return data;
    },

    async toggleAutopilotSchedule(scheduleUuid: string): Promise<{ schedule: Record<string, unknown> }> {
        const { data } = await http.post(`/api/autopilot/schedules/${scheduleUuid}/toggle`);
        return data;
    },

    async deleteAutopilotSchedule(scheduleUuid: string): Promise<void> {
        await http.delete(`/api/autopilot/schedules/${scheduleUuid}`);
    },

    async approveAutopilotItem(itemUuid: string, allowCreditFallback = false): Promise<{
        item: Record<string, unknown>;
        schedules: Record<string, unknown>[];
    }> {
        const { data } = await http.post(`/api/autopilot/items/${itemUuid}/approve-render`, {
            allow_credit_fallback: allowCreditFallback,
        });
        return data;
    },

    async retryAutopilotItem(itemUuid: string): Promise<{ schedules: Record<string, unknown>[] }> {
        const { data } = await http.post(`/api/autopilot/items/${itemUuid}/retry`);
        return data;
    },

    async cancelAutopilotItem(itemUuid: string): Promise<{ schedules: Record<string, unknown>[] }> {
        const { data } = await http.post(`/api/autopilot/items/${itemUuid}/cancel`);
        return data;
    },

    async updateDriveSettings(payload: { auto_backup?: boolean; retention_days?: number }): Promise<{
        drive_connection: Record<string, unknown>;
        message: string;
    }> {
        const { data } = await http.patch('/api/drive/settings', payload);
        return data;
    },

    async backupDriveNow(): Promise<{ result: { uploaded: number; skipped: number; failed: number }; message: string }> {
        const { data } = await http.post('/api/drive/backup-now');
        return data;
    },

    async purgeDriveExpired(): Promise<{ result: { purged: number; freed_bytes: number }; storage_used_bytes: number; message: string }> {
        const { data } = await http.post('/api/drive/purge-now');
        return data;
    },

    async disconnectDrive(): Promise<void> {
        await http.delete('/api/drive/disconnect');
    },

    async restoreDriveAsset(assetUuid: string): Promise<{ message: string }> {
        const { data } = await http.post(`/api/assets/${assetUuid}/restore-drive`);
        return data;
    },
};
