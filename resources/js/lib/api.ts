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

    async generatePodcastScript(
        projectUuid: string,
        payload: {
            idea: string;
            duration_minutes: number;
            language_code?: string;
            podcast_style?: string;
            host_name?: string;
            guest_name?: string;
            tone?: string;
        },
    ): Promise<{ job: { uuid: string } }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/podcast/script`, payload);
        return data;
    },

    async generatePodcastAudio(
        projectUuid: string,
        payload: {
            turns: Array<{ speaker: 'host' | 'guest'; emotion: string; text: string }>;
            host_voice_id: number;
            guest_voice_id: number;
            host_name?: string;
            guest_name?: string;
        },
    ): Promise<{ job: { uuid: string } }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/podcast/audio`, payload);
        return data;
    },

    async savePodcastState(
        projectUuid: string,
        payload: { title?: string; aspect_ratio?: '16:9' | '9:16'; state: Record<string, unknown> },
    ): Promise<{ message: string; title: string; podcast_state: Record<string, unknown> }> {
        const { data } = await http.put(`/api/projects/${projectUuid}/podcast/state`, payload);
        return data;
    },

    async generatePodcastTurnImage(
        projectUuid: string,
        index: number,
        prompt?: string,
    ): Promise<{ asset_uuid: string; image_url: string; image_prompt: string }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/podcast/turns/${index}/image`, {
            ...(prompt ? { prompt } : {}),
        });
        return data;
    },

    async uploadPodcastTurnMedia(
        projectUuid: string,
        index: number,
        file: File,
    ): Promise<{ asset_uuid: string; is_video: boolean; url: string; name: string }> {
        const form = new FormData();
        form.append('file', file);
        const { data } = await http.post(`/api/projects/${projectUuid}/podcast/turns/${index}/media`, form, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        return data;
    },

    async handlePodcastMasterRef(
        projectUuid: string,
        role: 'host' | 'guest' | 'studio',
        mode: 'upload' | 'generate' | 'clear',
        file?: File,
        dna?: string,
    ): Promise<{ asset_uuid: string | null; url: string | null }> {
        const form = new FormData();
        form.append('role', role);
        form.append('mode', mode);
        if (file) form.append('file', file);
        if (dna) form.append('dna', dna);
        const { data } = await http.post(`/api/projects/${projectUuid}/podcast/master-ref`, form, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
        return data;
    },

    async getPodcastFlowPacket(projectUuid: string): Promise<Record<string, unknown>> {
        const { data } = await http.get(`/api/projects/${projectUuid}/podcast/flow-packet`);
        return data;
    },

    async getVideoFlowPacket(projectUuid: string): Promise<Record<string, unknown>> {
        const { data } = await http.get(`/api/projects/${projectUuid}/flow-packet`);
        return data;
    },

    async getMotionFlowPacket(projectUuid: string): Promise<Record<string, unknown>> {
        const { data } = await http.get(`/api/projects/${projectUuid}/motion/flow-packet`);
        return data;
    },

    async uploadMotionSceneVideo(
        projectUuid: string,
        index: number,
        file: File,
    ): Promise<{ asset_uuid: string; video_url: string }> {
        const form = new FormData();
        form.append('file', file);
        const { data } = await http.post(`/api/projects/${projectUuid}/motion/scenes/${index}/video`, form, {
            headers: { 'Content-Type': 'multipart/form-data' },
        });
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

    async selectVisualizerAudio(
        projectUuid: string,
        assetUuid: string,
        name?: string,
    ): Promise<{ asset_uuid: string; name: string; url: string; duration_ms: number | null }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/visualizer/select-audio`, {
            asset_uuid: assetUuid,
            name,
        });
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

    async listQuranSurahs(): Promise<{
        surahs: Array<{ number: number; name_ar: string; name_en: string; ayahs_count: number }>;
    }> {
        const { data } = await http.get('/api/visualizer/quran/surahs');
        return data;
    },

    async fetchQuranAyahs(payload: {
        surah: number;
        from: number;
        to: number;
        lang: 'id' | 'en';
    }): Promise<{
        surah_number: number;
        surah_arabic: string;
        surah_english: string;
        lines: string[];
        lines_text: string;
        count: number;
    }> {
        const { data } = await http.post('/api/visualizer/quran/ayahs', payload);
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

    async createCustomTopup(customCredits: number): Promise<{ order: Record<string, unknown>; payment_url: string }> {
        const { data } = await http.post('/api/topups', { custom_credits: customCredits });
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

    async adminCreateManualOrder(payload: {
        user_id: number;
        credits: number;
        amount_idr: number;
        mark_paid_now: boolean;
        note?: string;
    }): Promise<{
        order: Record<string, unknown>;
        user_credit_balance: number;
        paid_topups_idr: number;
        message: string;
    }> {
        const { data } = await http.post('/admin/orders/manual', payload);
        return data;
    },

    async adminApproveOrder(orderUuid: string, note?: string): Promise<{
        order: Record<string, unknown>;
        user_credit_balance: number;
        paid_topups_idr: number;
        message: string;
    }> {
        const { data } = await http.post(`/admin/orders/${orderUuid}/approve`, { note });
        return data;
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

    async adminSaveGoogleOAuth(payload: {
        client_id: string;
        client_secret?: string;
        redirect_uri?: string;
        drive_redirect_uri?: string;
        youtube_redirect_uri?: string;
    }): Promise<{ google_oauth: Record<string, unknown>; message: string }> {
        const { data } = await http.post('/admin/gateway/google-oauth', payload);
        return data;
    },

    async adminClearGoogleOAuth(): Promise<{ google_oauth: Record<string, unknown>; message: string }> {
        const { data } = await http.delete('/admin/gateway/google-oauth');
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

    async retryAutopilotItem(itemUuid: string): Promise<{ schedules: Record<string, unknown>[]; message?: string }> {
        const { data } = await http.post(`/api/autopilot/items/${itemUuid}/retry`);
        return data;
    },

    async retryFailedAutopilotSchedule(scheduleUuid: string): Promise<{ resumed_count: number; dispatched: number; schedules: Record<string, unknown>[]; message: string }> {
        const { data } = await http.post(`/api/autopilot/schedules/${scheduleUuid}/retry-failed`);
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

    async purgeDriveExpired(force = false): Promise<{ result: { purged: number; freed_bytes: number }; storage_used_bytes: number; message: string }> {
        const { data } = await http.post('/api/drive/purge-now', { force });
        return data;
    },

    async disconnectDrive(): Promise<void> {
        await http.delete('/api/drive/disconnect');
    },

    async restoreDriveAsset(assetUuid: string): Promise<{ message: string }> {
        const { data } = await http.post(`/api/assets/${assetUuid}/restore-drive`);
        return data;
    },

    async createSeries(payload: {
        project_uuid?: string | null;
        niche_slug?: string | null;
        title?: string;
        topic: string;
        source_angles: Array<Record<string, unknown>>;
        language_code: string;
        aspect_ratio: '16:9' | '9:16';
        episode_count: number;
        duration_per_episode: number;
        auto_generate_outline?: boolean;
    }): Promise<{ series: Record<string, unknown>; episodes: Array<Record<string, unknown>> }> {
        const { data } = await http.post('/api/series', payload);
        return data;
    },

    async getSeriesStatus(seriesUuid: string): Promise<{ series: Record<string, unknown>; episodes: Array<Record<string, unknown>> }> {
        const { data } = await http.get(`/api/series/${seriesUuid}/status`);
        return data;
    },

    async generateSeriesOutline(seriesUuid: string): Promise<{ series: Record<string, unknown>; episodes: Array<Record<string, unknown>> }> {
        const { data } = await http.post(`/api/series/${seriesUuid}/outline`);
        return data;
    },

    async updateSeries(seriesUuid: string, payload: Record<string, unknown>): Promise<{ series: Record<string, unknown>; episodes: Array<Record<string, unknown>> }> {
        const { data } = await http.put(`/api/series/${seriesUuid}`, payload);
        return data;
    },

    async saveSeriesCharacterDna(seriesUuid: string, payload: Record<string, string>): Promise<{ character_dna: Record<string, string>; updated_shots: number }> {
        const { data } = await http.post(`/api/series/${seriesUuid}/character-dna`, payload);
        return data;
    },

    async appendSeriesParts(seriesUuid: string, additionalCount: number): Promise<{ series: Record<string, unknown>; episodes: Array<Record<string, unknown>> }> {
        const { data } = await http.post(`/api/series/${seriesUuid}/append`, { additional_count: additionalCount });
        return data;
    },

    async buildSeriesEpisodes(seriesUuid: string, partNumbers?: number[]): Promise<{
        queued_count: number;
        jobs: Array<{ uuid: string; project_id: number; series_part_number: number | null; status: string }>;
    }> {
        const { data } = await http.post(`/api/series/${seriesUuid}/episodes`, {
            part_numbers: partNumbers && partNumbers.length > 0 ? partNumbers : undefined,
        });
        return data;
    },

    async deleteSeries(seriesUuid: string): Promise<void> {
        await http.delete(`/api/series/${seriesUuid}`);
    },

    // Musik AI (MuGen) & Studio Album
    async listMusicGenerations(): Promise<{ generations: Array<Record<string, unknown>>; credit_balance: number }> {
        const { data } = await http.get('/api/music/generations');
        return data;
    },

    async generateMusicLyrics(prompt: string, title?: string): Promise<{ lyrics: string; title?: string }> {
        const { data } = await http.post('/api/music/lyrics', { prompt, title });
        return data;
    },

    async createMusicGeneration(payload: {
        mode: 'prompt' | 'lyrics';
        title?: string;
        prompt?: string;
        lyrics?: string;
        styles?: string;
        is_instrumental?: boolean;
        project_uuid?: string;
        album_track_uuid?: string;
        source?: 'manual' | 'from_script' | 'album';
    }): Promise<{ generation: Record<string, unknown>; credit_balance: number; message: string }> {
        const { data } = await http.post('/api/music/generate', payload);
        return data;
    },

    async deleteMusicGeneration(uuid: string): Promise<{ message: string; credit_balance?: number }> {
        const { data } = await http.delete(`/api/music/generations/${uuid}`);
        return data;
    },

    async retryMusicDownload(uuid: string): Promise<{ generation: Record<string, unknown>; downloaded_count?: number; message: string }> {
        const { data } = await http.post(`/api/music/generations/${uuid}/retry-download`);
        return data;
    },

    async suggestMusicFromProject(projectUuid: string): Promise<{
        suggestion: { title: string; mode: 'prompt'; prompt: string; styles: string; is_instrumental: boolean };
    }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/music/suggest`);
        return data;
    },

    async attachMusicFileToProjectBgm(
        projectUuid: string,
        musicFileUuid: string,
    ): Promise<{ bgm_url: string; bgm_title: string; has_vocals: boolean; warning: string | null; message: string }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/music/attach/${musicFileUuid}`);
        return data;
    },

    async createMusicAlbum(payload: {
        title: string;
        theme_idea: string;
        genre: string;
        language_code: string;
        aspect_ratio: '16:9' | '9:16' | '1:1';
        track_count: number;
        shots_per_track?: number;
        visual_style_id?: string | null;
        character_dna?: Record<string, string> | null;
        auto_plan?: boolean;
    }): Promise<{ album: Record<string, unknown>; plan_error: string | null; message: string }> {
        const { data } = await http.post('/api/albums', payload);
        return data;
    },

    async getMusicAlbumStatus(albumUuid: string): Promise<{ album: Record<string, unknown> }> {
        const { data } = await http.get(`/api/albums/${albumUuid}/status`);
        return data;
    },

    async generateAlbumPlan(albumUuid: string, shotsPerTrack?: number): Promise<{ album: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/api/albums/${albumUuid}/plan`, shotsPerTrack ? { shots_per_track: shotsPerTrack } : {});
        return data;
    },

    async generateAllAlbumMusic(albumUuid: string): Promise<{
        album: Record<string, unknown>;
        queued_count: number;
        credit_balance: number;
        message: string;
    }> {
        const { data } = await http.post(`/api/albums/${albumUuid}/generate-all-music`);
        return data;
    },

    async getAlbumFlowPacket(albumUuid: string, trackUuid?: string): Promise<Record<string, unknown>> {
        const { data } = await http.get(`/api/albums/${albumUuid}/flow-packet`, {
            params: trackUuid ? { track: trackUuid } : undefined,
        });
        return data;
    },

    async compileMusicAlbum(albumUuid: string): Promise<{ album: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/api/albums/${albumUuid}/compile`);
        return data;
    },

    async generateAlbumSeo(albumUuid: string): Promise<{ album: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/api/albums/${albumUuid}/seo`);
        return data;
    },

    async generateAlbumThumbnail(albumUuid: string, prompt?: string): Promise<{ album: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/api/albums/${albumUuid}/thumbnail`, prompt ? { prompt } : {});
        return data;
    },

    async deleteMusicAlbum(albumUuid: string): Promise<{ message: string }> {
        const { data } = await http.delete(`/api/albums/${albumUuid}`);
        return data;
    },

    async updateAlbumTrack(trackUuid: string, payload: Record<string, unknown>): Promise<{ album: Record<string, unknown>; message: string }> {
        const { data } = await http.patch(`/api/album-tracks/${trackUuid}`, payload);
        return data;
    },

    async generateTrackSeo(trackUuid: string): Promise<{ album: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/api/album-tracks/${trackUuid}/seo`);
        return data;
    },

    async generateTrackThumbnail(trackUuid: string, prompt?: string): Promise<{ album: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/api/album-tracks/${trackUuid}/thumbnail`, prompt ? { prompt } : {});
        return data;
    },

    async generateTrackMusic(trackUuid: string): Promise<{ album: Record<string, unknown>; credit_balance: number; message: string }> {
        const { data } = await http.post(`/api/album-tracks/${trackUuid}/generate-music`);
        return data;
    },

    async generateTrackClipImages(trackUuid: string): Promise<{ album: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/api/album-tracks/${trackUuid}/generate-images`);
        return data;
    },

    async uploadTrackAudio(trackUuid: string, file: File): Promise<{ album: Record<string, unknown>; message: string }> {
        const form = new FormData();
        form.append('audio', file);
        const { data } = await http.post(`/api/album-tracks/${trackUuid}/upload-audio`, form);
        return data;
    },

    async uploadTrackShotMedia(trackUuid: string, shotIndex: number, file: File): Promise<{ album: Record<string, unknown>; message: string }> {
        const form = new FormData();
        form.append('shot_index', String(shotIndex));
        form.append('file', file);
        const { data } = await http.post(`/api/album-tracks/${trackUuid}/upload-shot-media`, form);
        return data;
    },

    async renderTrackMv(trackUuid: string): Promise<{ album: Record<string, unknown>; video_url: string; message: string }> {
        const { data } = await http.post(`/api/album-tracks/${trackUuid}/render-mv`);
        return data;
    },

    // Admin Musik AI (MuGen)
    async adminSaveMusicSettings(payload: Record<string, unknown>): Promise<{ music_admin: Record<string, unknown>; message: string }> {
        const { data } = await http.post('/admin/music/settings', payload);
        return data;
    },

    async adminCheckMugenQuota(): Promise<{ quota: Record<string, unknown>; music_admin: Record<string, unknown>; message: string }> {
        const { data } = await http.post('/admin/music/check-quota');
        return data;
    },

    async adminToggleMusicPause(reason?: string): Promise<{ music_admin: Record<string, unknown>; message: string }> {
        const { data } = await http.post('/admin/music/toggle-pause', { reason });
        return data;
    },

    async adminDispatchMusicTick(): Promise<{ music_admin: Record<string, unknown>; message: string }> {
        const { data } = await http.post('/admin/music/dispatch-tick');
        return data;
    },

    async adminStoreMusicPreset(payload: Record<string, unknown>): Promise<{ music_admin: Record<string, unknown>; message: string }> {
        const { data } = await http.post('/admin/music/presets', payload);
        return data;
    },

    async adminDeleteMusicPreset(presetId: number): Promise<{ music_admin: Record<string, unknown>; message: string }> {
        const { data } = await http.delete(`/admin/music/presets/${presetId}`);
        return data;
    },

    async adminStoreMusicBlocklist(payload: Record<string, unknown>): Promise<{ music_admin: Record<string, unknown>; message: string }> {
        const { data } = await http.post('/admin/music/blocklist', payload);
        return data;
    },

    async adminDeleteMusicBlocklist(termId: number): Promise<{ music_admin: Record<string, unknown>; message: string }> {
        const { data } = await http.delete(`/admin/music/blocklist/${termId}`);
        return data;
    },

    async adminRefundMusicGeneration(uuid: string): Promise<{ music_admin: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/admin/music/generations/${uuid}/refund`);
        return data;
    },

    async adminRetryMusicDownload(uuid: string): Promise<{ music_admin: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/admin/music/generations/${uuid}/retry-download`);
        return data;
    },

    // Looping Relaksasi 1–10 Jam
    async listMusicLoops(jobsOnly = false, audioAssetUuid?: string): Promise<{
        jobs: Array<Record<string, unknown>>;
        library: {
            visuals: Array<{ uuid: string; kind: string; mime: string; name: string; category?: string; duration_ms: number | null; url: string }>;
            audios: Array<{ asset_uuid: string; title: string; styles: string | null; duration_seconds: number | null; source: string; url: string }>;
            album_presets: Array<{ uuid: string; title: string; track_count: number; audio_asset_uuids: string[]; suggested_visual_uuid: string | null }>;
            overlays: Array<{ uuid: string; kind: string; mime: string; name: string; url: string }>;
            atmosphere_presets?: Array<{ id: string; label: string; description: string }>;
            element_presets?: Array<{ id: string; label: string; description: string; default_scale_pct: number }>;
        };
    }> {
        const params: Record<string, string | number> = {};
        if (jobsOnly) {
            params.jobs_only = 1;
        }
        if (audioAssetUuid) {
            params.audio_asset_uuid = audioAssetUuid;
        }
        const { data } = await http.get('/api/music/loop', {
            params: Object.keys(params).length > 0 ? params : undefined,
        });
        return data;
    },

    async createMusicLoopPresetVisual(
        preset: string,
        aspectRatio: '16:9' | '9:16' | '1:1' = '16:9',
    ): Promise<{ asset: { uuid: string; kind: string; mime: string; name: string; category?: string; duration_ms: number | null; url: string }; message: string }> {
        const { data } = await http.post('/api/music/loop/preset-visual', {
            preset,
            aspect_ratio: aspectRatio,
        });
        return data;
    },

    async generateMusicLoopAiVisual(payload: {
        style: 'auto' | 'nature' | 'gradient' | 'retro_lofi' | 'luxury_lounge' | 'cozy_cafe';
        aspect_ratio: '16:9' | '9:16' | '1:1';
        music_title?: string;
        music_styles?: string;
        ambience?: string;
    }): Promise<{ asset: { uuid: string; kind: string; mime: string; name: string; category?: string; duration_ms: number | null; url: string }; prompt_used: string; message: string }> {
        const { data } = await http.post('/api/music/loop/generate-visual', payload);
        return data;
    },

    async uploadMusicLoopAsset(
        role: 'visual' | 'audio' | 'overlay' | 'logo',
        file: File,
    ): Promise<{ asset: { uuid: string; kind: string; mime: string; name: string; duration_ms: number | null; url: string } }> {
        const form = new FormData();
        form.append('role', role);
        form.append('file', file);
        const { data } = await http.post('/api/music/loop/upload', form, {
            headers: { 'Content-Type': 'multipart/form-data' },
            timeout: 300000,
        });
        return data;
    },

    async createMusicLoop(payload: Record<string, unknown>): Promise<{ job: Record<string, unknown>; message: string }> {
        const { data } = await http.post('/api/music/loop', payload);
        return data;
    },

    async extendVideoToLoop(
        payload: { title: string; target_duration_minutes: number; auto_drive_cleanup?: boolean; source_video_asset_uuid?: string; video?: Blob | File },
    ): Promise<{ job: Record<string, unknown>; message: string }> {
        const form = new FormData();
        form.append('title', payload.title);
        form.append('target_duration_minutes', String(payload.target_duration_minutes));
        form.append('auto_drive_cleanup', payload.auto_drive_cleanup ? '1' : '0');
        if (payload.source_video_asset_uuid) {
            form.append('source_video_asset_uuid', payload.source_video_asset_uuid);
        } else if (payload.video) {
            form.append('video', payload.video, payload.video instanceof File ? payload.video.name : 'visualizer_cycle.mp4');
        }
        const { data } = await http.post('/api/music/loop/from-video', form, {
            headers: { 'Content-Type': 'multipart/form-data' },
            timeout: 300000,
        });
        return data;
    },

    async getMusicLoop(uuid: string): Promise<{ job: Record<string, unknown> }> {
        const { data } = await http.get(`/api/music/loop/${uuid}`);
        return data;
    },

    async deleteMusicLoop(uuid: string): Promise<{ deleted: boolean }> {
        const { data } = await http.delete(`/api/music/loop/${uuid}`);
        return data;
    },

    // Studio Iklan Produk Per-Detik
    async saveAdState(
        projectUuid: string,
        payload: { title?: string; aspect_ratio?: '16:9' | '9:16'; state: Record<string, unknown> },
    ): Promise<{ message: string; title: string; ad_state: Record<string, unknown> }> {
        const { data } = await http.put(`/api/projects/${projectUuid}/ad/state`, payload);
        return data;
    },

    async applyAdPreset(
        projectUuid: string,
        category: string,
    ): Promise<{ message: string; ad_state: Record<string, unknown> }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/ad/preset`, { category });
        return data;
    },

    async uploadAdMedia(
        projectUuid: string,
        role: 'logo' | 'beat_media' | 'beat_secondary',
        file: File,
        beatIndex?: number,
    ): Promise<{ asset_uuid: string; is_video: boolean; url: string; ad_state: Record<string, unknown> }> {
        const form = new FormData();
        form.append('role', role);
        if (typeof beatIndex === 'number') {
            form.append('beat_index', String(beatIndex));
        }
        form.append('file', file);
        const { data } = await http.post(`/api/projects/${projectUuid}/ad/upload`, form, {
            headers: { 'Content-Type': 'multipart/form-data' },
            timeout: 300000,
        });
        return data;
    },

    async generateAdBeatSheet(
        projectUuid: string,
        payload: {
            category: string;
            brand_name: string;
            tagline?: string;
            cta_text?: string;
            product_brief: string;
            duration_sec: number;
            language_code?: 'id' | 'en';
            attached_media_note?: string;
        },
    ): Promise<{ message: string; ad_state: Record<string, unknown> }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/ad/beat-sheet`, payload);
        return data;
    },

    async generateAdBeatImage(
        projectUuid: string,
        beatIndex: number,
        prompt?: string,
    ): Promise<{ asset_uuid: string; image_url: string; image_prompt: string; ad_state: Record<string, unknown> }> {
        const { data } = await http.post(`/api/projects/${projectUuid}/ad/beats/${beatIndex}/image`, {
            ...(prompt ? { prompt } : {}),
        });
        return data;
    },

    // YouTube Multi-Channel Auto-Publisher
    async youtubeCreateConnectLink(payload: { category?: string; mode?: 'platform' | 'custom' }): Promise<{ url: string; expires_in_minutes: number; message: string }> {
        const { data } = await http.post('/api/youtube/connect-link', payload);
        return data;
    },

    async youtubeSaveCustomOauth(payload: { client_id: string; client_secret?: string; label?: string }): Promise<{ custom_oauth: Record<string, unknown>; message: string }> {
        const { data } = await http.post('/api/youtube/custom-oauth', payload);
        return data;
    },

    async youtubeClearCustomOauth(): Promise<{ custom_oauth: Record<string, unknown>; message: string }> {
        const { data } = await http.delete('/api/youtube/custom-oauth');
        return data;
    },

    async youtubeChannels(): Promise<{ channels: Record<string, unknown>[] }> {
        const { data } = await http.get('/api/youtube/channels');
        return data;
    },

    async youtubeUpdateChannel(channelUuid: string, payload: Record<string, unknown>): Promise<{ channels: Record<string, unknown>[]; message: string }> {
        const { data } = await http.patch(`/api/youtube/channels/${channelUuid}`, payload);
        return data;
    },

    async youtubeDisconnectChannel(channelUuid: string): Promise<{ channels: Record<string, unknown>[]; jobs: Record<string, unknown>[]; message: string }> {
        const { data } = await http.delete(`/api/youtube/channels/${channelUuid}`);
        return data;
    },

    async youtubeJobs(): Promise<{ jobs: Record<string, unknown>[]; ready_sources?: Record<string, unknown> }> {
        const { data } = await http.get('/api/youtube/jobs');
        return data;
    },

    async youtubeDispatchNow(): Promise<{ dispatched: number; jobs: Record<string, unknown>[]; message: string }> {
        const { data } = await http.post('/api/youtube/dispatch-now');
        return data;
    },

    async youtubeSuggestSeo(assetUuid: string): Promise<{
        seo: { title: string; description: string; tags: string[]; playlist_title: string | null; category_id: string };
        ready_sources?: Record<string, unknown>;
        message: string;
    }> {
        const { data } = await http.post('/api/youtube/suggest-seo', { asset_uuid: assetUuid });
        return data;
    },

    async youtubeQueueAlbum(albumUuid: string, payload: Record<string, unknown>): Promise<{ created_count: number; jobs: Record<string, unknown>[]; ready_sources?: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/api/youtube/queue/album/${albumUuid}`, payload);
        return data;
    },

    async youtubeQueueTrack(trackUuid: string, payload: Record<string, unknown>): Promise<{ jobs: Record<string, unknown>[]; ready_sources?: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/api/youtube/queue/track/${trackUuid}`, payload);
        return data;
    },

    async youtubeQueueAutopilotItem(itemUuid: string, payload: Record<string, unknown>): Promise<{ job_uuid: string; jobs: Record<string, unknown>[]; ready_sources?: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/api/youtube/queue/autopilot-item/${itemUuid}`, payload);
        return data;
    },

    async youtubeQueueLoopJob(loopUuid: string, payload: Record<string, unknown>): Promise<{ jobs: Record<string, unknown>[]; ready_sources?: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/api/youtube/queue/loop/${loopUuid}`, payload);
        return data;
    },

    async youtubeQueueAsset(payload: Record<string, unknown>): Promise<{ jobs: Record<string, unknown>[]; ready_sources?: Record<string, unknown>; message: string }> {
        const { data } = await http.post('/api/youtube/queue/asset', payload);
        return data;
    },

    async youtubeRetryJob(jobUuid: string): Promise<{ jobs: Record<string, unknown>[]; message: string }> {
        const { data } = await http.post(`/api/youtube/jobs/${jobUuid}/retry`);
        return data;
    },

    async youtubeCancelJob(jobUuid: string): Promise<{ jobs: Record<string, unknown>[]; ready_sources?: Record<string, unknown>; message: string }> {
        const { data } = await http.post(`/api/youtube/jobs/${jobUuid}/cancel`);
        return data;
    },

    async youtubeDeleteJob(jobUuid: string): Promise<{ jobs: Record<string, unknown>[]; ready_sources?: Record<string, unknown>; message: string }> {
        const { data } = await http.delete(`/api/youtube/jobs/${jobUuid}`);
        return data;
    },
};
