<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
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

const props = defineProps<{
    stats: {
        users_count: number;
        projects_count: number;
        paid_topups_idr: number;
        provider_errors_count: number;
    };
    users: AdminUserRow[];
    orders: Array<{ uuid: string; credits: number; amount_idr: number; status: string; user?: { email: string } }>;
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
}>();

const { t } = useI18n();
const tab = ref<'users' | 'orders' | 'errors' | 'catalog' | 'gateway'>('users');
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
                <p class="mt-1 text-2xl font-bold text-emerald-400">Rp {{ stats.paid_topups_idr.toLocaleString('id-ID') }}</p>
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

        <div v-else-if="tab === 'orders'" class="rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs">
            <ul class="divide-y divide-slate-800">
                <li v-for="o in orders" :key="o.uuid" class="flex justify-between py-2">
                    <span>{{ o.user?.email }} — {{ o.credits }} kredit</span>
                    <span class="font-mono">Rp {{ o.amount_idr.toLocaleString('id-ID') }} ({{ o.status }})</span>
                </li>
            </ul>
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
