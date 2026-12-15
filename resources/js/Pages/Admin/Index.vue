<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api, extractApiError } from '@/lib/api';

interface AdminUserRow {
    id: number;
    name: string;
    email: string;
    phone_wa: string | null;
    role: 'user' | 'admin';
    credit_balance: number;
    is_banned: boolean;
}

interface AdminOrderRow {
    id?: number;
    uuid: string;
    user_id?: number;
    credits: number;
    amount_idr: number;
    status: string;
    gateway?: string;
    gateway_ref?: string | null;
    payment_method?: string | null;
    payment_url?: string | null;
    note?: string | null;
    created_at?: string | null;
    user?: { id?: number; name?: string; email: string };
}

const props = defineProps<{
    stats: {
        users_count: number;
        projects_count: number;
        paid_topups_idr: number;
        provider_errors_count: number;
    };
    users: AdminUserRow[];
    orders: AdminOrderRow[];
    provider_errors: Array<{
        uuid: string;
        type: string;
        provider: string;
        model_slug: string;
        error_code: string | null;
        error_message: string | null;
        user?: { email: string };
    }>;
    models: Array<{ id: number; slug: string; label: string; kind: string; credit_cost: number; is_active: boolean }>;
    pro_enabled: boolean;
    gateway_status: {
        mail_host: string;
        mail_from: string;
        resend_configured: boolean;
        wa_base_url: string;
        wa_configured: boolean;
        wa_admin_phone: string;
    };
    google_oauth: {
        configured: boolean;
        source: 'admin_panel' | 'env' | 'none';
        client_id: string;
        has_secret: boolean;
        client_secret_hint: string;
        redirect_uri: string;
        drive_redirect_uri: string;
        youtube_redirect_uri: string;
        suggested_login_redirect: string;
        suggested_drive_redirect: string;
        suggested_youtube_redirect: string;
    };
    music_admin: {
        settings: {
            enabled: boolean;
            has_api_key: boolean;
            masked_api_key: string;
            base_url: string;
            paused: boolean;
            pause_reason: string | null;
            max_parallel: number;
            credit_cost: number;
            mugen_cost_per_generate_idr: number;
            free_trial: boolean;
            last_quota: Record<string, unknown> | null;
            last_quota_checked_at: string | null;
        };
        stats: {
            total_generations: number;
            completed_count: number;
            failed_count: number;
            active_count: number;
            albums_count: number;
            total_credits_used: number;
            estimated_mugen_spend_idr: number;
        };
        presets: Array<{ id: number; name: string; styles: string; description: string | null; is_instrumental_default: boolean }>;
        blocklist: Array<{ id: number; term: string; type: string; action: string }>;
        recent_generations: Array<{
            uuid: string;
            title: string | null;
            mode: string;
            source: string;
            status: string;
            progress: number;
            credit_cost: number;
            refunded_at: string | null;
            mugen_task_id: string | null;
            error_message: string | null;
            files_count: number;
            user_email: string | null;
            created_at: string | null;
        }>;
    };
}>();

const { t } = useI18n();
const tab = ref<'users' | 'orders' | 'errors' | 'catalog' | 'gateway' | 'music'>('users');
const proFlag = ref(props.pro_enabled);
const annTitle = ref('');
const annBody = ref('');
const userSearch = ref('');
const feedbackMsg = ref<{ type: 'success' | 'error'; text: string } | null>(null);

const editingUser = ref<AdminUserRow | null>(null);
const editForm = ref<{
    name: string;
    email: string;
    phone_wa: string;
    role: 'user' | 'admin';
    credit_balance: number;
}>({
    name: '',
    email: '',
    phone_wa: '',
    role: 'user',
    credit_balance: 0,
});
const busyUserAction = ref(false);

const testEmailTo = ref('');
const testEmailSubject = ref('');
const testEmailBody = ref('');
const testWaPhone = ref(props.gateway_status.wa_admin_phone || '');
const testWaMessage = ref('');
const waDeviceInfo = ref<string | null>(null);
const busyGateway = ref(false);

const oauthState = ref(props.google_oauth);
const oauthClientId = ref(props.google_oauth.client_id || '');
const oauthClientSecret = ref('');
const oauthLoginRedirect = ref(props.google_oauth.redirect_uri || props.google_oauth.suggested_login_redirect);
const oauthDriveRedirect = ref(props.google_oauth.drive_redirect_uri || props.google_oauth.suggested_drive_redirect);
const oauthYoutubeRedirect = ref(props.google_oauth.youtube_redirect_uri || props.google_oauth.suggested_youtube_redirect);
const showOauthSecret = ref(false);
const copiedField = ref<string | null>(null);

const musicAdmin = ref(props.music_admin);
const musicForm = ref({
    api_key: '',
    base_url: props.music_admin.settings.base_url || 'https://mugen.dinogreen.id',
    enabled: props.music_admin.settings.enabled,
    max_parallel: props.music_admin.settings.max_parallel || 2,
    credit_cost: props.music_admin.settings.credit_cost || 2,
    mugen_cost_per_generate_idr: props.music_admin.settings.mugen_cost_per_generate_idr || 1500,
    free_trial: props.music_admin.settings.free_trial,
});
const busyMusic = ref(false);
const newPreset = ref({ name: '', styles: '', description: '', is_instrumental_default: false });
const newBlockTerm = ref({ term: '', type: 'artist', action: 'block' });

const orderList = ref<AdminOrderRow[]>(props.orders);
const paidTopupsIdr = ref<number>(props.stats.paid_topups_idr);
const manualOrder = ref({
    user_id: props.users[0]?.id ?? 0,
    credits: 100,
    amount_idr: 0,
    mark_paid_now: true,
    note: 'Top-up tester / manual admin',
});
const busyOrder = ref(false);

function applyManualOrderPreset(credits: number, amountIdr: number, markPaidNow: boolean, note: string): void {
    manualOrder.value.credits = credits;
    manualOrder.value.amount_idr = amountIdr;
    manualOrder.value.mark_paid_now = markPaidNow;
    manualOrder.value.note = note;
}

async function submitManualOrder(): Promise<void> {
    if (!manualOrder.value.user_id || manualOrder.value.credits < 1) {
        feedbackMsg.value = { type: 'error', text: 'Pilih pengguna dan isi jumlah kredit minimal 1.' };
        return;
    }
    busyOrder.value = true;
    feedbackMsg.value = null;
    try {
        const res = await api.adminCreateManualOrder({
            user_id: Number(manualOrder.value.user_id),
            credits: Math.max(1, Math.round(Number(manualOrder.value.credits))),
            amount_idr: Math.max(0, Math.round(Number(manualOrder.value.amount_idr) || 0)),
            mark_paid_now: manualOrder.value.mark_paid_now,
            note: manualOrder.value.note.trim() || undefined,
        });
        const created = res.order as unknown as AdminOrderRow;
        orderList.value = [created, ...orderList.value];
        paidTopupsIdr.value = res.paid_topups_idr;
        const targetUser = props.users.find((u) => u.id === Number(manualOrder.value.user_id));
        if (targetUser) {
            targetUser.credit_balance = res.user_credit_balance;
        }
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyOrder.value = false;
    }
}

async function approveOrderManual(order: AdminOrderRow): Promise<void> {
    busyOrder.value = true;
    feedbackMsg.value = null;
    try {
        const res = await api.adminApproveOrder(order.uuid, 'Konfirmasi lunas manual admin');
        const updated = res.order as unknown as AdminOrderRow;
        orderList.value = orderList.value.map((o) => (o.uuid === order.uuid ? updated : o));
        paidTopupsIdr.value = res.paid_topups_idr;
        const uid = updated.user?.id ?? updated.user_id ?? order.user_id;
        if (uid) {
            const targetUser = props.users.find((u) => u.id === uid);
            if (targetUser) {
                targetUser.credit_balance = res.user_credit_balance;
            }
        }
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyOrder.value = false;
    }
}

const filteredUsers = computed(() => {
    const q = userSearch.value.trim().toLowerCase();
    if (!q) {
        return props.users;
    }
    return props.users.filter(
        (u) =>
            u.name.toLowerCase().includes(q) ||
            u.email.toLowerCase().includes(q) ||
            (u.phone_wa ?? '').toLowerCase().includes(q),
    );
});

async function togglePro(): Promise<void> {
    proFlag.value = !proFlag.value;
    await api.adminToggleProFlag(proFlag.value);
}

function openEditModal(user: AdminUserRow): void {
    feedbackMsg.value = null;
    editingUser.value = user;
    editForm.value = {
        name: user.name,
        email: user.email,
        phone_wa: user.phone_wa ?? '',
        role: user.role,
        credit_balance: user.credit_balance,
    };
}

async function saveEditUser(): Promise<void> {
    if (!editingUser.value) {
        return;
    }
    busyUserAction.value = true;
    feedbackMsg.value = null;
    try {
        await api.adminUpdateUser(editingUser.value.id, {
            name: editForm.value.name.trim(),
            email: editForm.value.email.trim(),
            phone_wa: editForm.value.phone_wa.trim() || null,
            role: editForm.value.role,
            credit_balance: Number(editForm.value.credit_balance),
        });
        editingUser.value = null;
        feedbackMsg.value = { type: 'success', text: 'Data pengguna berhasil diperbarui.' };
        router.reload();
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyUserAction.value = false;
    }
}

async function deleteUser(user: AdminUserRow): Promise<void> {
    if (!window.confirm(t('admin.confirm_delete_user', { email: user.email }))) {
        return;
    }
    busyUserAction.value = true;
    feedbackMsg.value = null;
    try {
        await api.adminDeleteUser(user.id);
        feedbackMsg.value = { type: 'success', text: `Akun ${user.email} berhasil dihapus.` };
        router.reload();
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyUserAction.value = false;
    }
}

async function adjustUserCredits(user: AdminUserRow): Promise<void> {
    const raw = window.prompt(`Tambah/kurangi kredit untuk ${user.email} (contoh: 50 atau -10):`, '10');
    if (!raw) {
        return;
    }
    const delta = Number.parseInt(raw, 10);
    if (!Number.isFinite(delta) || delta === 0) {
        return;
    }
    await api.adminAdjustCredits(user.id, delta, 'Penyesuaian panel admin');
    router.reload();
}

async function toggleBan(user: AdminUserRow): Promise<void> {
    await api.adminToggleBan(user.id, !user.is_banned, !user.is_banned ? 'Diblokir oleh admin' : undefined);
    router.reload();
}

async function toggleModel(modelId: number): Promise<void> {
    await api.adminToggleModel(modelId);
    router.reload();
}

async function publishAnnouncement(): Promise<void> {
    if (!annTitle.value.trim() || !annBody.value.trim()) {
        return;
    }
    await api.adminCreateAnnouncement(annTitle.value.trim(), annBody.value.trim());
    annTitle.value = '';
    annBody.value = '';
    router.reload();
}

async function checkWaStatus(): Promise<void> {
    busyGateway.value = true;
    waDeviceInfo.value = null;
    try {
        const res = await api.adminWaStatus();
        if (res.simulated) {
            waDeviceInfo.value = 'Token belum diisi (mode simulasi).';
        } else if (res.success && res.connected) {
            waDeviceInfo.value = 'Perangkat WA Responder TERHUBUNG (Online).';
        } else if (res.success) {
            waDeviceInfo.value = 'Gateway aktif, namun sesi WA belum terhubung.';
        } else {
            waDeviceInfo.value = `Gagal memeriksa status: ${res.error ?? 'Error'}`;
        }
    } catch (err) {
        waDeviceInfo.value = extractApiError(err).message;
    } finally {
        busyGateway.value = false;
    }
}

async function sendTestEmail(): Promise<void> {
    if (!testEmailTo.value.trim()) {
        return;
    }
    busyGateway.value = true;
    feedbackMsg.value = null;
    try {
        const res = await api.adminTestEmail({
            email: testEmailTo.value.trim(),
            subject: testEmailSubject.value.trim() || undefined,
            message: testEmailBody.value.trim() || undefined,
        });
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyGateway.value = false;
    }
}

async function sendTestWa(): Promise<void> {
    if (!testWaPhone.value.trim()) {
        return;
    }
    busyGateway.value = true;
    feedbackMsg.value = null;
    try {
        const res = await api.adminTestWa({
            phone: testWaPhone.value.trim(),
            message: testWaMessage.value.trim() || undefined,
        });
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyGateway.value = false;
    }
}

async function copyRedirectUrl(value: string, key: string): Promise<void> {
    if (!value) return;
    await navigator.clipboard.writeText(value);
    copiedField.value = key;
    setTimeout(() => {
        if (copiedField.value === key) copiedField.value = null;
    }, 2000);
}

async function saveGoogleOAuth(): Promise<void> {
    if (!oauthClientId.value.trim()) {
        feedbackMsg.value = { type: 'error', text: 'Google Client ID wajib diisi.' };
        return;
    }
    busyGateway.value = true;
    feedbackMsg.value = null;
    try {
        const res = await api.adminSaveGoogleOAuth({
            client_id: oauthClientId.value.trim(),
            client_secret: oauthClientSecret.value.trim() || undefined,
            redirect_uri: oauthLoginRedirect.value.trim() || undefined,
            drive_redirect_uri: oauthDriveRedirect.value.trim() || undefined,
            youtube_redirect_uri: oauthYoutubeRedirect.value.trim() || undefined,
        });
        oauthState.value = res.google_oauth as typeof props.google_oauth;
        oauthClientSecret.value = '';
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyGateway.value = false;
    }
}

async function clearGoogleOAuth(): Promise<void> {
    if (!window.confirm('Hapus pengaturan Google OAuth yang disimpan di Panel Admin?')) {
        return;
    }
    busyGateway.value = true;
    feedbackMsg.value = null;
    try {
        const res = await api.adminClearGoogleOAuth();
        oauthState.value = res.google_oauth as typeof props.google_oauth;
        oauthClientId.value = oauthState.value.client_id || '';
        oauthClientSecret.value = '';
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyGateway.value = false;
    }
}

async function saveMusicSettings(): Promise<void> {
    busyMusic.value = true;
    feedbackMsg.value = null;
    try {
        const res = await api.adminSaveMusicSettings({
            ...musicForm.value,
            api_key: musicForm.value.api_key.trim() || undefined,
        });
        musicAdmin.value = res.music_admin as typeof props.music_admin;
        musicForm.value.api_key = '';
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyMusic.value = false;
    }
}

async function checkMugenQuota(): Promise<void> {
    busyMusic.value = true;
    feedbackMsg.value = null;
    try {
        const res = await api.adminCheckMugenQuota();
        musicAdmin.value = res.music_admin as typeof props.music_admin;
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyMusic.value = false;
    }
}

async function toggleMusicPause(): Promise<void> {
    busyMusic.value = true;
    feedbackMsg.value = null;
    try {
        const res = await api.adminToggleMusicPause();
        musicAdmin.value = res.music_admin as typeof props.music_admin;
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyMusic.value = false;
    }
}

async function dispatchMusicTick(): Promise<void> {
    busyMusic.value = true;
    feedbackMsg.value = null;
    try {
        const res = await api.adminDispatchMusicTick();
        musicAdmin.value = res.music_admin as typeof props.music_admin;
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyMusic.value = false;
    }
}

async function addMusicPreset(): Promise<void> {
    if (!newPreset.value.name.trim() || !newPreset.value.styles.trim()) return;
    busyMusic.value = true;
    try {
        const res = await api.adminStoreMusicPreset(newPreset.value);
        musicAdmin.value = res.music_admin as typeof props.music_admin;
        newPreset.value = { name: '', styles: '', description: '', is_instrumental_default: false };
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyMusic.value = false;
    }
}

async function removeMusicPreset(id: number): Promise<void> {
    busyMusic.value = true;
    try {
        const res = await api.adminDeleteMusicPreset(id);
        musicAdmin.value = res.music_admin as typeof props.music_admin;
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyMusic.value = false;
    }
}

async function addMusicBlockTerm(): Promise<void> {
    if (!newBlockTerm.value.term.trim()) return;
    busyMusic.value = true;
    try {
        const res = await api.adminStoreMusicBlocklist(newBlockTerm.value);
        musicAdmin.value = res.music_admin as typeof props.music_admin;
        newBlockTerm.value = { term: '', type: 'artist', action: 'block' };
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyMusic.value = false;
    }
}

async function removeMusicBlockTerm(id: number): Promise<void> {
    busyMusic.value = true;
    try {
        const res = await api.adminDeleteMusicBlocklist(id);
        musicAdmin.value = res.music_admin as typeof props.music_admin;
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyMusic.value = false;
    }
}

async function refundMusicGen(uuid: string): Promise<void> {
    busyMusic.value = true;
    try {
        const res = await api.adminRefundMusicGeneration(uuid);
        musicAdmin.value = res.music_admin as typeof props.music_admin;
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyMusic.value = false;
    }
}

async function retryMusicDownload(uuid: string): Promise<void> {
    busyMusic.value = true;
    try {
        const res = await api.adminRetryMusicDownload(uuid);
        musicAdmin.value = res.music_admin as typeof props.music_admin;
        feedbackMsg.value = { type: 'success', text: res.message };
    } catch (err) {
        feedbackMsg.value = { type: 'error', text: extractApiError(err).message };
    } finally {
        busyMusic.value = false;
    }
}
</script>

<template>
    <Head :title="t('admin.title')" />
    <AppLayout>
        <div class="mb-5 flex flex-wrap items-center justify-between gap-3">
            <h1 class="text-xl font-bold text-amber-400">{{ t('admin.title') }}</h1>
            <button
                type="button"
                class="rounded-xl px-4 py-2 text-xs font-bold"
                :class="proFlag ? 'bg-emerald-500 text-slate-950' : 'bg-rose-500 text-white'"
                @click="togglePro"
            >
                {{ t('admin.pro_flag') }}: {{ proFlag ? 'ON' : 'OFF' }}
            </button>
        </div>

        <div
            v-if="feedbackMsg"
            class="mb-4 rounded-xl border p-3 text-xs"
            :class="
                feedbackMsg.type === 'success'
                    ? 'border-emerald-500/30 bg-emerald-500/10 text-emerald-300'
                    : 'border-rose-500/30 bg-rose-500/10 text-rose-300'
            "
        >
            {{ feedbackMsg.text }}
        </div>

        <div class="mb-6 grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
                <p class="text-xs text-slate-400">Pengguna</p>
                <p class="mt-1 text-2xl font-bold text-slate-100">{{ stats.users_count }}</p>
            </div>
            <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
                <p class="text-xs text-slate-400">Proyek</p>
                <p class="mt-1 text-2xl font-bold text-slate-100">{{ stats.projects_count }}</p>
            </div>
            <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
                <p class="text-xs text-slate-400">Top-Up Lunas (IDR)</p>
                <p class="mt-1 text-2xl font-bold text-emerald-400">Rp {{ paidTopupsIdr.toLocaleString('id-ID') }}</p>
            </div>
            <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
                <p class="text-xs text-slate-400">Log Error Provider</p>
                <p class="mt-1 text-2xl font-bold text-rose-400">{{ stats.provider_errors_count }}</p>
            </div>
        </div>

        <div class="mb-4 flex flex-wrap gap-2 text-xs">
            <button
                v-for="k in ['users', 'orders', 'errors', 'catalog', 'gateway'] as const"
                :key="k"
                type="button"
                class="rounded-xl px-3.5 py-2 font-semibold"
                :class="tab === k ? 'bg-amber-400 text-slate-950' : 'border border-slate-800 bg-slate-900 text-slate-300'"
                @click="tab = k"
            >
                {{ t(`admin.${k}_tab`) }}
            </button>
            <button
                type="button"
                class="rounded-xl px-3.5 py-2 font-semibold"
                :class="tab === 'music' ? 'bg-amber-400 text-slate-950' : 'border border-slate-800 bg-slate-900 text-slate-300'"
                @click="tab = 'music'"
            >
                🎵 Musik AI (MuGen)
            </button>
        </div>

        <div v-if="tab === 'users'" class="space-y-3 rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <input
                    v-model="userSearch"
                    type="search"
                    :placeholder="t('admin.search_users')"
                    class="w-full max-w-xs rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-xs text-slate-100 focus:border-amber-400 focus:outline-none"
                />
                <span class="text-slate-400">{{ filteredUsers.length }} pengguna ditampilkan</span>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left">
                    <thead>
                        <tr class="border-b border-slate-800 text-slate-400">
                            <th class="py-2">Nama / Email / WA</th>
                            <th class="py-2">Role</th>
                            <th class="py-2">Saldo</th>
                            <th class="py-2">Status</th>
                            <th class="py-2 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="u in filteredUsers" :key="u.id" class="border-b border-slate-800/60">
                            <td class="py-2.5">
                                <p class="font-semibold text-slate-100">{{ u.name }}</p>
                                <p class="text-slate-400">{{ u.email }}</p>
                                <p v-if="u.phone_wa" class="text-[11px] text-emerald-400">WA: {{ u.phone_wa }}</p>
                            </td>
                            <td class="py-2.5">
                                <span
                                    class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase"
                                    :class="u.role === 'admin' ? 'bg-amber-400/20 text-amber-300' : 'bg-slate-800 text-slate-300'"
                                >
                                    {{ u.role }}
                                </span>
                            </td>
                            <td class="py-2.5 font-mono text-amber-300">{{ u.credit_balance }}</td>
                            <td class="py-2.5">
                                <span :class="u.is_banned ? 'text-rose-400' : 'text-emerald-400'">
                                    {{ u.is_banned ? 'Diblokir' : 'Aktif' }}
                                </span>
                            </td>
                            <td class="py-2.5 text-right whitespace-nowrap">
                                <button
                                    type="button"
                                    class="mr-1.5 rounded border border-sky-500/40 px-2 py-1 text-sky-300 hover:bg-sky-500/10"
                                    @click="openEditModal(u)"
                                >
                                    {{ t('admin.edit_user_btn') }}
                                </button>
                                <button
                                    type="button"
                                    class="mr-1.5 rounded border border-slate-700 px-2 py-1 hover:bg-slate-800"
                                    @click="adjustUserCredits(u)"
                                >
                                    ± Kredit
                                </button>
                                <button
                                    type="button"
                                    class="mr-1.5 rounded border border-amber-500/40 px-2 py-1 text-amber-300 hover:bg-amber-500/10"
                                    @click="toggleBan(u)"
                                >
                                    {{ u.is_banned ? 'Buka Blokir' : 'Blokir' }}
                                </button>
                                <button
                                    type="button"
                                    :disabled="busyUserAction"
                                    class="rounded border border-rose-500/40 px-2 py-1 text-rose-300 hover:bg-rose-500/10 disabled:opacity-50"
                                    @click="deleteUser(u)"
                                >
                                    {{ t('admin.delete_user_btn') }}
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div v-else-if="tab === 'orders'" class="space-y-4 text-xs">
            <!-- Form Top-Up Manual & Tester Nilai Kustom -->
            <div class="space-y-3 rounded-2xl border border-amber-400/35 bg-slate-900/80 p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                        <h2 class="text-sm font-bold text-amber-300">➕ Buat Order Top-Up Manual / Tester (Nilai Kustom)</h2>
                        <p class="text-[11px] text-slate-400">
                            Cocok untuk transfer manual WhatsApp/Bank maupun uji coba Midtrans QRIS/VA nominal kecil (mis. Rp 1.000) atau tester gratis Rp 0.
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-1.5">
                        <button
                            type="button"
                            class="rounded-lg border border-emerald-500/40 bg-emerald-500/10 px-2.5 py-1 text-[11px] font-semibold text-emerald-300 hover:bg-emerald-500/20"
                            @click="applyManualOrderPreset(100, 0, true, 'Bonus Tester Gratis (Rp 0)')"
                        >
                            🎁 Tester Gratis 100 cr (Rp 0)
                        </button>
                        <button
                            type="button"
                            class="rounded-lg border border-sky-500/40 bg-sky-500/10 px-2.5 py-1 text-[11px] font-semibold text-sky-300 hover:bg-sky-500/20"
                            @click="applyManualOrderPreset(10, 1000, false, 'Uji Coba Midtrans Live Rp 1.000')"
                        >
                            🧪 Uji Coba Midtrans Rp 1.000 (10 cr)
                        </button>
                        <button
                            type="button"
                            class="rounded-lg border border-amber-400/40 bg-amber-400/10 px-2.5 py-1 text-[11px] font-semibold text-amber-300 hover:bg-amber-400/20"
                            @click="applyManualOrderPreset(250, 44000, true, 'Transfer Manual Paket Starter')"
                        >
                            🏦 Manual Transfer 250 cr (Rp 44rb)
                        </button>
                    </div>
                </div>

                <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                    <label class="block lg:col-span-2">
                        <span class="mb-1 block text-slate-400">Pilih Pengguna</span>
                        <select v-model.number="manualOrder.user_id" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100">
                            <option v-for="u in users" :key="u.id" :value="u.id">
                                {{ u.name }} — {{ u.email }} (Saldo: {{ u.credit_balance }})
                            </option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-slate-400">Jumlah Kredit (Kustom)</span>
                        <input v-model.number="manualOrder.credits" type="number" min="1" max="1000000" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100" />
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-slate-400">Nominal Bayar (Rp, 0 = Gratis)</span>
                        <input v-model.number="manualOrder.amount_idr" type="number" min="0" max="100000000" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100" />
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-slate-400">Mode Order</span>
                        <select v-model="manualOrder.mark_paid_now" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100">
                            <option :value="true">Langsung Lunas (Masuk Saldo)</option>
                            <option :value="false">Link Bayar Midtrans (Pending)</option>
                        </select>
                    </label>
                </div>

                <div class="flex flex-wrap items-center gap-3">
                    <input
                        v-model="manualOrder.note"
                        type="text"
                        placeholder="Catatan order (mis. Transfer BCA / Uji QRIS Midtrans)"
                        class="min-w-[240px] flex-1 rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100"
                    />
                    <button
                        type="button"
                        :disabled="busyOrder"
                        class="rounded-xl bg-amber-400 px-4 py-2 font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                        @click="submitManualOrder"
                    >
                        {{ busyOrder ? 'Memproses...' : manualOrder.mark_paid_now ? '✓ Buat & Langsung Lunaskan' : '🔗 Buat Link Bayar Midtrans' }}
                    </button>
                </div>
            </div>

            <!-- Daftar Order Top-Up -->
            <div class="overflow-x-auto rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
                <h3 class="mb-3 font-bold text-slate-100">📜 Daftar Order Top-Up ({{ orderList.length }})</h3>
                <table class="w-full text-left">
                    <thead>
                        <tr class="border-b border-slate-800 text-slate-400">
                            <th class="py-2">Pengguna / Ref</th>
                            <th class="py-2">Kredit</th>
                            <th class="py-2">Nominal</th>
                            <th class="py-2">Status / Gateway</th>
                            <th class="py-2 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="o in orderList" :key="o.uuid" class="border-b border-slate-800/60">
                            <td class="py-2">
                                <p class="font-semibold text-slate-100">{{ o.user?.email || '-' }}</p>
                                <p class="font-mono text-[11px] text-slate-400">{{ o.gateway_ref || o.uuid }}</p>
                                <p v-if="o.note" class="text-[11px] text-sky-300">{{ o.note }}</p>
                            </td>
                            <td class="py-2 font-mono font-bold text-amber-300">+{{ o.credits }} cr</td>
                            <td class="py-2 font-mono">Rp {{ o.amount_idr.toLocaleString('id-ID') }}</td>
                            <td class="py-2">
                                <span
                                    class="rounded-full px-2 py-0.5 text-[10px] font-bold uppercase"
                                    :class="o.status === 'paid' ? 'bg-emerald-500/20 text-emerald-300' : o.status === 'pending' ? 'bg-amber-400/20 text-amber-300' : 'bg-rose-500/20 text-rose-300'"
                                >
                                    {{ o.status }}
                                </span>
                                <span class="ml-1 text-[11px] text-slate-400">{{ o.payment_method || o.gateway || '' }}</span>
                            </td>
                            <td class="py-2 text-right whitespace-nowrap">
                                <a
                                    v-if="o.status === 'pending' && o.payment_url"
                                    :href="o.payment_url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="mr-1.5 rounded border border-sky-500/40 px-2 py-1 text-sky-300 hover:bg-sky-500/10"
                                >
                                    Link Bayar ↗
                                </a>
                                <button
                                    v-if="o.status === 'pending'"
                                    type="button"
                                    :disabled="busyOrder"
                                    class="rounded bg-emerald-500 px-2.5 py-1 font-bold text-slate-950 hover:bg-emerald-400 disabled:opacity-50"
                                    @click="approveOrderManual(o)"
                                >
                                    ✓ Tandai Lunas
                                </button>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <div v-else-if="tab === 'errors'" class="rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs">
            <ul class="divide-y divide-slate-800">
                <li v-for="e in provider_errors" :key="e.uuid" class="py-2">
                    <p class="font-semibold text-rose-300">{{ e.provider }} / {{ e.model_slug }} ({{ e.error_code }})</p>
                    <p class="text-slate-400">{{ e.user?.email }} — {{ e.error_message }}</p>
                </li>
            </ul>
        </div>

        <div v-else-if="tab === 'catalog'" class="grid gap-4 lg:grid-cols-2">
            <div class="rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs">
                <h2 class="mb-3 font-bold text-slate-100">Model AI</h2>
                <ul class="space-y-2">
                    <li v-for="m in models" :key="m.id" class="flex items-center justify-between rounded-lg bg-slate-950 px-3 py-2">
                        <span>{{ m.label }} ({{ m.credit_cost }} cr)</span>
                        <button type="button" class="rounded border border-slate-700 px-2.5 py-1" @click="toggleModel(m.id)">
                            {{ m.is_active ? 'Aktif' : 'Nonaktif' }}
                        </button>
                    </li>
                </ul>
            </div>
            <div class="space-y-3 rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs">
                <h2 class="font-bold text-slate-100">Terbitkan Pengumuman Baru</h2>
                <input v-model="annTitle" type="text" placeholder="Judul pengumuman" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100" />
                <textarea v-model="annBody" rows="4" placeholder="Isi pengumuman (Markdown)" class="w-full rounded-lg border border-slate-700 bg-slate-950 p-3 text-slate-100" />
                <button type="button" class="rounded-xl bg-amber-400 px-4 py-2 font-bold text-slate-950" @click="publishAnnouncement">
                    Terbitkan
                </button>
            </div>
        </div>

        <div v-else class="grid gap-4 lg:grid-cols-2">
            <!-- Google OAuth & Google Drive Setup Card -->
            <div class="grid gap-5 rounded-2xl border border-sky-500/35 bg-slate-900/80 p-5 text-xs lg:col-span-2 lg:grid-cols-2">
                <div class="space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <h2 class="text-sm font-bold text-slate-100">☁️ Google OAuth &amp; Google Drive (SaaS Backup + Direct Flow)</h2>
                            <p class="mt-0.5 text-[11px] text-slate-400">
                                Isi sekali dari Panel Admin agar tombol <strong>Hubungkan Google Drive</strong> aktif tanpa edit file <code>.env</code>.
                            </p>
                        </div>
                        <span
                            class="rounded-full px-2.5 py-0.5 text-[10px] font-bold"
                            :class="oauthState.configured ? 'bg-emerald-500/20 text-emerald-300' : 'bg-rose-500/20 text-rose-300'"
                        >
                            {{
                                oauthState.configured
                                    ? oauthState.source === 'admin_panel'
                                        ? 'Aktif (Panel Admin)'
                                        : 'Aktif (.env)'
                                    : 'Belum Diisi'
                            }}
                        </span>
                    </div>

                    <label class="block">
                        <span class="mb-1 block text-slate-300">Google Client ID</span>
                        <input
                            v-model="oauthClientId"
                            type="text"
                            placeholder="1234567890-xxxx.apps.googleusercontent.com"
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 font-mono text-slate-100 focus:border-sky-400 focus:outline-none"
                        />
                    </label>

                    <label class="block">
                        <div class="mb-1 flex items-center justify-between">
                            <span class="text-slate-300">
                                Google Client Secret
                                <span v-if="oauthState.has_secret" class="ml-1 text-[10px] text-emerald-300">
                                    (Tersimpan: {{ oauthState.client_secret_hint }})
                                </span>
                            </span>
                            <button type="button" class="text-[11px] text-sky-300 hover:underline" @click="showOauthSecret = !showOauthSecret">
                                {{ showOauthSecret ? 'Sembunyikan' : 'Tampilkan' }}
                            </button>
                        </div>
                        <input
                            v-model="oauthClientSecret"
                            :type="showOauthSecret ? 'text' : 'password'"
                            :placeholder="oauthState.has_secret ? 'Kosongkan jika tidak ingin mengganti secret lama' : 'GOCSPX-xxxxxxxxxxxxxxxxxxxx'"
                            class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 font-mono text-slate-100 focus:border-sky-400 focus:outline-none"
                        />
                    </label>

                    <div class="space-y-2">
                        <div>
                            <span class="mb-1 block text-slate-400">Authorized Redirect URI #1 — Login Google</span>
                            <div class="flex gap-1.5">
                                <input
                                    v-model="oauthLoginRedirect"
                                    type="url"
                                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 font-mono text-[11px] text-slate-200"
                                />
                                <button
                                    type="button"
                                    class="shrink-0 rounded-lg border border-slate-700 bg-slate-800 px-2.5 py-1.5 text-[11px] text-slate-200 hover:bg-slate-700"
                                    @click="copyRedirectUrl(oauthLoginRedirect, 'login')"
                                >
                                    {{ copiedField === 'login' ? 'Disalin ✓' : '📋 Copy' }}
                                </button>
                            </div>
                        </div>

                        <div>
                            <span class="mb-1 block text-slate-400">Authorized Redirect URI #2 — Google Drive Backup</span>
                            <div class="flex gap-1.5">
                                <input
                                    v-model="oauthDriveRedirect"
                                    type="url"
                                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 font-mono text-[11px] text-slate-200"
                                />
                                <button
                                    type="button"
                                    class="shrink-0 rounded-lg border border-slate-700 bg-slate-800 px-2.5 py-1.5 text-[11px] text-slate-200 hover:bg-slate-700"
                                    @click="copyRedirectUrl(oauthDriveRedirect, 'drive')"
                                >
                                    {{ copiedField === 'drive' ? 'Disalin ✓' : '📋 Copy' }}
                                </button>
                            </div>
                        </div>

                        <div>
                            <span class="mb-1 block text-slate-400">Authorized Redirect URI #3 — YouTube Multi-Channel</span>
                            <div class="flex gap-1.5">
                                <input
                                    v-model="oauthYoutubeRedirect"
                                    type="url"
                                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-1.5 font-mono text-[11px] text-slate-200"
                                />
                                <button
                                    type="button"
                                    class="shrink-0 rounded-lg border border-slate-700 bg-slate-800 px-2.5 py-1.5 text-[11px] text-slate-200 hover:bg-slate-700"
                                    @click="copyRedirectUrl(oauthYoutubeRedirect, 'youtube')"
                                >
                                    {{ copiedField === 'youtube' ? 'Disalin ✓' : '📋 Copy' }}
                                </button>
                            </div>
                        </div>
                    </div>

                    <div class="flex flex-wrap items-center gap-2 pt-1">
                        <button
                            type="button"
                            :disabled="busyGateway"
                            class="rounded-xl bg-sky-400 px-4 py-2 font-bold text-slate-950 hover:bg-sky-300 disabled:opacity-50"
                            @click="saveGoogleOAuth"
                        >
                            💾 Simpan Kredensial Google OAuth
                        </button>
                        <Link
                            v-if="oauthState.configured"
                            href="/projects"
                            class="rounded-xl bg-emerald-500 px-3.5 py-2 font-bold text-slate-950 hover:bg-emerald-400"
                        >
                            ☁️ Uji Hubungkan Drive di Proyek Saya →
                        </Link>
                        <button
                            v-if="oauthState.source === 'admin_panel'"
                            type="button"
                            :disabled="busyGateway"
                            class="rounded-xl border border-rose-500/40 px-3 py-2 text-rose-300 hover:bg-rose-500/10 disabled:opacity-50"
                            @click="clearGoogleOAuth"
                        >
                            Hapus
                        </button>
                    </div>
                </div>

                <!-- Step-by-step Google Cloud Console Guide -->
                <div class="rounded-xl border border-slate-800 bg-slate-950/75 p-4">
                    <h3 class="mb-2 text-xs font-bold text-amber-300">📖 Langkah Membuat Kredensial Google Drive &amp; Login (5 Menit):</h3>
                    <ol class="list-inside list-decimal space-y-2 text-[11px] leading-relaxed text-slate-300">
                        <li>
                            <strong>Buat / Pilih Project:</strong> Buka
                            <a
                                href="https://console.cloud.google.com/projectcreate"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-semibold text-sky-300 underline hover:text-sky-200"
                            >
                                Google Cloud — Buat Project ↗
                            </a>
                            lalu beri nama misalnya <code>Studio Produksi</code>.
                        </li>
                        <li>
                            <strong>Aktifkan Google Drive API &amp; YouTube Data API v3:</strong> Buka
                            <a
                                href="https://console.cloud.google.com/apis/library/drive.googleapis.com"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-semibold text-sky-300 underline hover:text-sky-200"
                            >
                                Google Drive API Library ↗
                            </a>
                            dan
                            <a
                                href="https://console.cloud.google.com/apis/library/youtube.googleapis.com"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-semibold text-rose-300 underline hover:text-rose-200"
                            >
                                YouTube Data API v3 Library ↗
                            </a>
                            lalu klik <strong>Enable</strong> pada keduanya.
                        </li>
                        <li>
                            <strong>Atur Layar Izin (OAuth Consent):</strong> Buka
                            <a
                                href="https://console.cloud.google.com/apis/credentials/consent"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-semibold text-sky-300 underline hover:text-sky-200"
                            >
                                OAuth Consent Screen ↗
                            </a>
                            → pilih <strong>External</strong> → isi App name &amp; email Anda. Jika status masih <em>Testing</em>, tambahkan email Gmail Anda pada bagian <strong>Test users</strong>.
                        </li>
                        <li>
                            <strong>Buat Client ID &amp; Secret:</strong> Buka
                            <a
                                href="https://console.cloud.google.com/apis/credentials"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="font-semibold text-sky-300 underline hover:text-sky-200"
                            >
                                Google Cloud Credentials ↗
                            </a>
                            → klik <strong>+ Create Credentials → OAuth client ID</strong> → pilih Application type: <strong>Web application</strong>.
                        </li>
                        <li>
                            <strong>Tempel Ketiga Redirect URI:</strong> Salin <strong>Redirect URI #1, #2 &amp; #3</strong> di sebelah kiri (pakai tombol Copy) ke kolom <em>Authorized redirect URIs</em> di Google Cloud → klik <strong>Save / Create</strong> → salin <strong>Client ID</strong> &amp; <strong>Client Secret</strong> ke form ini dan klik Simpan.
                        </li>
                    </ol>
                </div>
            </div>

            <!-- Resend Email Test Card -->
            <div class="space-y-3 rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs">
                <div class="flex items-center justify-between">
                    <h2 class="font-bold text-slate-100">Email Gateway (Resend SMTP)</h2>
                    <span
                        class="rounded-full px-2.5 py-0.5 text-[10px] font-bold"
                        :class="gateway_status.resend_configured ? 'bg-emerald-500/20 text-emerald-300' : 'bg-rose-500/20 text-rose-300'"
                    >
                        {{ gateway_status.resend_configured ? 'Terpasang' : 'Belum Diisi' }}
                    </span>
                </div>
                <p class="text-slate-400">
                    Host: <span class="font-mono text-slate-200">{{ gateway_status.mail_host || '-' }}</span> • Pengirim:
                    <span class="font-mono text-slate-200">{{ gateway_status.mail_from || '-' }}</span>
                </p>
                <input
                    v-model="testEmailTo"
                    type="email"
                    placeholder="Email tujuan tes (mis. nama@gmail.com)"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100"
                />
                <input
                    v-model="testEmailSubject"
                    type="text"
                    placeholder="Subjek tes (opsional)"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100"
                />
                <textarea
                    v-model="testEmailBody"
                    rows="3"
                    placeholder="Isi email tes (opsional)"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 p-3 text-slate-100"
                />
                <button
                    type="button"
                    :disabled="busyGateway || !testEmailTo.trim()"
                    class="rounded-xl bg-amber-400 px-4 py-2 font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                    @click="sendTestEmail"
                >
                    Kirim Email Tes via Resend
                </button>
            </div>

            <!-- WA Responder Test Card -->
            <div class="space-y-3 rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs">
                <div class="flex items-center justify-between">
                    <h2 class="font-bold text-slate-100">WhatsApp Gateway (crm.waresponder.com)</h2>
                    <span
                        class="rounded-full px-2.5 py-0.5 text-[10px] font-bold"
                        :class="gateway_status.wa_configured ? 'bg-emerald-500/20 text-emerald-300' : 'bg-rose-500/20 text-rose-300'"
                    >
                        {{ gateway_status.wa_configured ? 'Terpasang' : 'Belum Diisi' }}
                    </span>
                </div>
                <div class="flex flex-wrap items-center justify-between gap-2 text-slate-400">
                    <span>Alert Admin: <strong class="font-mono text-emerald-300">{{ gateway_status.wa_admin_phone || '-' }}</strong></span>
                    <button
                        type="button"
                        :disabled="busyGateway"
                        class="rounded-lg border border-slate-700 px-2.5 py-1 text-slate-200 hover:bg-slate-800"
                        @click="checkWaStatus"
                    >
                        Cek Status Perangkat WA
                    </button>
                </div>
                <p v-if="waDeviceInfo" class="rounded-lg bg-slate-950 px-3 py-2 text-amber-300">
                    {{ waDeviceInfo }}
                </p>
                <input
                    v-model="testWaPhone"
                    type="tel"
                    placeholder="Nomor WhatsApp tujuan (mis. 0812xxxx)"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100"
                />
                <textarea
                    v-model="testWaMessage"
                    rows="3"
                    placeholder="Isi pesan WA tes (opsional)"
                    class="w-full rounded-lg border border-slate-700 bg-slate-950 p-3 text-slate-100"
                />
                <button
                    type="button"
                    :disabled="busyGateway || !testWaPhone.trim()"
                    class="rounded-xl bg-emerald-400 px-4 py-2 font-bold text-slate-950 hover:bg-emerald-300 disabled:opacity-50"
                    @click="sendTestWa"
                >
                    Kirim WA Tes via WaResponder
                </button>
            </div>
        </div>

        <!-- TAB MUSIK AI (MUGEN) -->
        <div v-if="tab === 'music'" class="space-y-5 text-xs">
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
                    <p class="text-slate-400">Total Lagu / Album</p>
                    <p class="mt-1 text-xl font-bold text-slate-100">
                        {{ musicAdmin.stats.total_generations }} Lagu • {{ musicAdmin.stats.albums_count }} Album
                    </p>
                </div>
                <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
                    <p class="text-slate-400">Selesai / Antre / Gagal</p>
                    <p class="mt-1 text-xl font-bold text-emerald-400">
                        {{ musicAdmin.stats.completed_count }} / {{ musicAdmin.stats.active_count }} / {{ musicAdmin.stats.failed_count }}
                    </p>
                </div>
                <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
                    <p class="text-slate-400">Total Kredit Terpakai</p>
                    <p class="mt-1 text-xl font-bold text-amber-300">{{ musicAdmin.stats.total_credits_used }} Kredit</p>
                </div>
                <div class="rounded-xl border border-slate-800 bg-slate-900/70 p-4">
                    <p class="text-slate-400">Estimasi Biaya MuGen</p>
                    <p class="mt-1 text-xl font-bold text-sky-300">Rp {{ musicAdmin.stats.estimated_mugen_spend_idr.toLocaleString('id-ID') }}</p>
                </div>
            </div>

            <div class="grid gap-4 lg:grid-cols-2">
                <!-- Konfigurasi MuGen -->
                <div class="space-y-3 rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <h2 class="font-bold text-amber-300">⚙️ Konfigurasi API MuGen v1</h2>
                        <span
                            class="rounded-full px-2.5 py-0.5 text-[10px] font-bold"
                            :class="musicAdmin.settings.has_api_key ? 'bg-emerald-500/20 text-emerald-300' : 'bg-rose-500/20 text-rose-300'"
                        >
                            {{ musicAdmin.settings.has_api_key ? `Terpasang (${musicAdmin.settings.masked_api_key})` : 'API Key Belum Diisi' }}
                        </span>
                    </div>

                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="block sm:col-span-2">
                            <span class="mb-1 block text-slate-400">API Key MuGen (kosongkan jika tidak ingin mengubah)</span>
                            <input
                                v-model="musicForm.api_key"
                                type="password"
                                :placeholder="musicAdmin.settings.has_api_key ? 'Tersimpan terenkripsi — ketik untuk mengganti' : 'mgkey_live_...'"
                                class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100"
                            />
                        </label>
                        <label class="block sm:col-span-2">
                            <span class="mb-1 block text-slate-400">Base URL MuGen</span>
                            <input v-model="musicForm.base_url" type="url" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100" />
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-slate-400">Biaya User (Kredit / Lagu)</span>
                            <input v-model.number="musicForm.credit_cost" type="number" min="1" max="100" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100" />
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-slate-400">Harga Modal MuGen (Rp / Generate)</span>
                            <input v-model.number="musicForm.mugen_cost_per_generate_idr" type="number" min="0" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100" />
                        </label>
                        <label class="block">
                            <span class="mb-1 block text-slate-400">Maks Paralel MuGen (1–2)</span>
                            <input v-model.number="musicForm.max_parallel" type="number" min="1" max="2" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100" />
                        </label>
                        <div class="flex flex-col justify-end gap-1.5">
                            <label class="flex items-center gap-2 text-slate-200">
                                <input v-model="musicForm.enabled" type="checkbox" class="rounded border-slate-600 text-amber-400" />
                                <span>Aktifkan Fitur Musik AI</span>
                            </label>
                            <label class="flex items-center gap-2 text-slate-200">
                                <input v-model="musicForm.free_trial" type="checkbox" class="rounded border-slate-600 text-amber-400" />
                                <span>Gratis 1 Lagu Uji Coba Baru</span>
                            </label>
                        </div>
                    </div>

                    <div class="flex flex-wrap gap-2 pt-2">
                        <button
                            type="button"
                            :disabled="busyMusic"
                            class="rounded-xl bg-amber-400 px-4 py-2 font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                            @click="saveMusicSettings"
                        >
                            💾 Simpan Pengaturan MuGen
                        </button>
                        <button
                            type="button"
                            :disabled="busyMusic"
                            class="rounded-xl border border-sky-500/40 bg-sky-500/10 px-3 py-2 font-semibold text-sky-300 hover:bg-sky-500/20 disabled:opacity-50"
                            @click="checkMugenQuota"
                        >
                            🔄 Cek Kuota (/api/v1/me)
                        </button>
                        <button
                            type="button"
                            :disabled="busyMusic"
                            class="rounded-xl px-3 py-2 font-bold disabled:opacity-50"
                            :class="musicAdmin.settings.paused ? 'bg-emerald-500 text-slate-950' : 'border border-rose-500/40 bg-rose-500/15 text-rose-300'"
                            @click="toggleMusicPause"
                        >
                            {{ musicAdmin.settings.paused ? '▶ Lanjutkan Antrean' : '⏸ Jeda Antrean' }}
                        </button>
                        <button
                            type="button"
                            :disabled="busyMusic"
                            class="rounded-xl border border-slate-700 px-3 py-2 text-slate-200 hover:bg-slate-800"
                            @click="dispatchMusicTick"
                        >
                            ⚡ Proses Antrean Sekarang
                        </button>
                    </div>

                    <div v-if="musicAdmin.settings.paused" class="rounded-lg bg-rose-950/50 p-2.5 text-rose-200">
                        Status Jeda: {{ musicAdmin.settings.pause_reason || 'Dijeda oleh admin' }}
                    </div>
                    <pre v-if="musicAdmin.settings.last_quota" class="max-h-36 overflow-auto rounded-lg bg-slate-950 p-2.5 font-mono text-[11px] text-slate-300">{{ JSON.stringify(musicAdmin.settings.last_quota, null, 2) }}</pre>
                </div>

                <!-- Presets & Blocklist -->
                <div class="space-y-4 rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
                    <div>
                        <h3 class="mb-2 font-bold text-slate-100">🎹 Preset Gaya Musik ({{ musicAdmin.presets.length }})</h3>
                        <div class="grid gap-2 sm:grid-cols-3">
                            <input v-model="newPreset.name" type="text" placeholder="Nama Preset" class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" />
                            <input v-model="newPreset.styles" type="text" placeholder="Tag gaya (Inggris)" class="rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100 sm:col-span-2" />
                        </div>
                        <button type="button" :disabled="busyMusic" class="mt-2 rounded-lg bg-slate-800 px-3 py-1.5 font-semibold text-amber-300 hover:bg-slate-700" @click="addMusicPreset">
                            + Tambah Preset
                        </button>
                        <div class="mt-2 max-h-32 space-y-1 overflow-auto">
                            <div v-for="p in musicAdmin.presets" :key="p.id" class="flex items-center justify-between gap-2 rounded bg-slate-950 px-2.5 py-1">
                                <span class="truncate"><strong>{{ p.name }}:</strong> {{ p.styles }}</span>
                                <button type="button" class="text-rose-400 hover:underline" @click="removeMusicPreset(p.id)">Hapus</button>
                            </div>
                        </div>
                    </div>

                    <div class="border-t border-slate-800 pt-3">
                        <h3 class="mb-2 font-bold text-slate-100">🛡 Blocklist Moderasi ({{ musicAdmin.blocklist.length }})</h3>
                        <div class="flex flex-wrap gap-2">
                            <input v-model="newBlockTerm.term" type="text" placeholder="Nama artis / kata terlarang" class="flex-1 rounded-lg border border-slate-700 bg-slate-950 px-2.5 py-1.5 text-slate-100" />
                            <select v-model="newBlockTerm.type" class="rounded-lg border border-slate-700 bg-slate-950 px-2 py-1.5 text-slate-100">
                                <option value="artist">Artis</option>
                                <option value="nsfw">NSFW</option>
                                <option value="hate">Hate</option>
                                <option value="custom">Lainnya</option>
                            </select>
                            <button type="button" :disabled="busyMusic" class="rounded-lg bg-rose-500/20 px-3 py-1.5 font-semibold text-rose-200 hover:bg-rose-500/30" @click="addMusicBlockTerm">
                                + Blokir
                            </button>
                        </div>
                        <div class="mt-2 flex max-h-28 flex-wrap gap-1.5 overflow-auto">
                            <span v-for="b in musicAdmin.blocklist" :key="b.id" class="inline-flex items-center gap-1 rounded-full border border-slate-700 bg-slate-950 px-2 py-0.5 text-[11px]">
                                {{ b.term }} ({{ b.type }})
                                <button type="button" class="text-rose-400" @click="removeMusicBlockTerm(b.id)">×</button>
                            </span>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Riwayat Generasi Lagu -->
            <div class="overflow-x-auto rounded-2xl border border-slate-800 bg-slate-900/70 p-4">
                <h3 class="mb-3 font-bold text-slate-100">📜 Riwayat Generasi Musik AI Terbaru</h3>
                <table class="w-full text-left">
                    <thead>
                        <tr class="border-b border-slate-800 text-slate-400">
                            <th class="py-2">Judul / User</th>
                            <th class="py-2">Status</th>
                            <th class="py-2">Task MuGen</th>
                            <th class="py-2">Kredit</th>
                            <th class="py-2 text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="g in musicAdmin.recent_generations" :key="g.uuid" class="border-b border-slate-800/60">
                            <td class="py-2">
                                <p class="font-semibold text-slate-100">{{ g.title || '-' }}</p>
                                <p class="text-[11px] text-slate-400">{{ g.user_email }} • {{ g.source }} ({{ g.files_count }} file)</p>
                                <p v-if="g.error_message" class="text-[11px] text-rose-300">{{ g.error_message }}</p>
                            </td>
                            <td class="py-2 uppercase">{{ g.status }} ({{ g.progress }}%)</td>
                            <td class="py-2 font-mono text-[11px] text-slate-400">{{ g.mugen_task_id || '-' }}</td>
                            <td class="py-2">
                                {{ g.credit_cost }}
                                <span v-if="g.refunded_at" class="text-emerald-300">(Refund ✓)</span>
                            </td>
                            <td class="py-2 text-right">
                                <div class="flex justify-end gap-1.5">
                                    <button
                                        v-if="g.mugen_task_id"
                                        type="button"
                                        class="rounded border border-sky-500/40 px-2 py-1 text-sky-300 hover:bg-sky-500/10"
                                        @click="retryMusicDownload(g.uuid)"
                                    >
                                        Unduh Ulang
                                    </button>
                                    <button
                                        v-if="g.credit_cost > 0 && !g.refunded_at && g.status !== 'completed'"
                                        type="button"
                                        class="rounded border border-amber-400/40 px-2 py-1 text-amber-300 hover:bg-amber-400/10"
                                        @click="refundMusicGen(g.uuid)"
                                    >
                                        Refund Kredit
                                    </button>
                                </div>
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>

        <!-- Modal Edit Pengguna -->
        <div
            v-if="editingUser"
            class="fixed inset-0 z-50 flex items-center justify-center bg-slate-950/80 p-4 backdrop-blur-sm"
            role="dialog"
            aria-modal="true"
        >
            <form class="w-full max-w-md space-y-3 rounded-2xl border border-slate-800 bg-slate-900 p-6 text-xs shadow-2xl" @submit.prevent="saveEditUser">
                <h2 class="text-base font-bold text-amber-400">{{ t('admin.edit_user_title') }}</h2>
                <label class="block">
                    <span class="mb-1 block text-slate-400">Nama Lengkap</span>
                    <input v-model="editForm.name" type="text" required class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100" />
                </label>
                <label class="block">
                    <span class="mb-1 block text-slate-400">Email</span>
                    <input v-model="editForm.email" type="email" required class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100" />
                </label>
                <label class="block">
                    <span class="mb-1 block text-slate-400">Nomor WhatsApp (opsional)</span>
                    <input v-model="editForm.phone_wa" type="tel" placeholder="0812xxxxxxxx" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100" />
                </label>
                <div class="grid grid-cols-2 gap-3">
                    <label class="block">
                        <span class="mb-1 block text-slate-400">Role</span>
                        <select v-model="editForm.role" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100">
                            <option value="user">user</option>
                            <option value="admin">admin</option>
                        </select>
                    </label>
                    <label class="block">
                        <span class="mb-1 block text-slate-400">Saldo Kredit</span>
                        <input v-model.number="editForm.credit_balance" type="number" min="0" class="w-full rounded-lg border border-slate-700 bg-slate-950 px-3 py-2 text-slate-100" />
                    </label>
                </div>
                <div class="flex justify-end gap-2 pt-2">
                    <button
                        type="button"
                        class="rounded-lg border border-slate-700 px-3.5 py-2 text-slate-300"
                        @click="editingUser = null"
                    >
                        {{ t('admin.cancel') }}
                    </button>
                    <button
                        type="submit"
                        :disabled="busyUserAction"
                        class="rounded-lg bg-amber-400 px-4 py-2 font-bold text-slate-950 hover:bg-amber-300 disabled:opacity-50"
                    >
                        {{ t('admin.save_changes') }}
                    </button>
                </div>
            </form>
        </div>
    </AppLayout>
</template>
