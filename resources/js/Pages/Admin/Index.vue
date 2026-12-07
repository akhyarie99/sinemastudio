<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { ref } from 'vue';
import { useI18n } from 'vue-i18n';
import AppLayout from '@/Layouts/AppLayout.vue';
import { api } from '@/lib/api';

interface AdminUserRow {
    id: number;
    name: string;
    email: string;
    role: string;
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
    provider_errors: Array<{ uuid: string; type: string; provider: string; model_slug: string; error_code: string | null; error_message: string | null; user?: { email: string } }>;
    models: Array<{ id: number; slug: string; label: string; kind: string; credit_cost: number; is_active: boolean }>;
    pro_enabled: boolean;
}>();

const { t } = useI18n();
const tab = ref<'users' | 'orders' | 'errors' | 'catalog'>('users');
const proFlag = ref(props.pro_enabled);
const annTitle = ref('');
const annBody = ref('');

async function togglePro(): Promise<void> {
    proFlag.value = !proFlag.value;
    await api.adminToggleProFlag(proFlag.value);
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
                v-for="k in ['users', 'orders', 'errors', 'catalog'] as const"
                :key="k"
                type="button"
                class="rounded-xl px-3.5 py-2 font-semibold"
                :class="tab === k ? 'bg-amber-400 text-slate-950' : 'border border-slate-800 bg-slate-900 text-slate-300'"
                @click="tab = k"
            >
                {{ t(`admin.${k}_tab`) }}
            </button>
        </div>

        <div v-if="tab === 'users'" class="overflow-x-auto rounded-2xl border border-slate-800 bg-slate-900/70 p-4 text-xs">
            <table class="w-full text-left">
                <thead>
                    <tr class="border-b border-slate-800 text-slate-400">
                        <th class="py-2">Nama / Email</th>
                        <th class="py-2">Saldo</th>
                        <th class="py-2">Status</th>
                        <th class="py-2 text-right">Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="u in users" :key="u.id" class="border-b border-slate-800/60">
                        <td class="py-2">
                            <p class="font-semibold text-slate-100">{{ u.name }}</p>
                            <p class="text-slate-400">{{ u.email }}</p>
                        </td>
                        <td class="py-2 font-mono text-amber-300">{{ u.credit_balance }}</td>
                        <td class="py-2">
                            <span :class="u.is_banned ? 'text-rose-400' : 'text-emerald-400'">
                                {{ u.is_banned ? 'Diblokir' : 'Aktif' }}
                            </span>
                        </td>
                        <td class="py-2 text-right">
                            <button type="button" class="mr-2 rounded border border-slate-700 px-2 py-1" @click="adjustUserCredits(u)">
                                ± Kredit
                            </button>
                            <button type="button" class="rounded border border-rose-500/40 px-2 py-1 text-rose-300" @click="toggleBan(u)">
                                {{ u.is_banned ? 'Buka Blokir' : 'Blokir' }}
                            </button>
                        </td>
                    </tr>
                </tbody>
            </table>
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

        <div v-else class="grid gap-4 lg:grid-cols-2">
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
    </AppLayout>
</template>
