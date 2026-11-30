<script setup lang="ts">
import Panel from '@/components/seo/Panel.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import SeoLayout from '@/layouts/SeoLayout.vue';
import { datetime } from '@/lib/format';
import type { SharedData } from '@/types';
import { router, useForm, usePage } from '@inertiajs/vue3';
import { Download, ExternalLink, RefreshCw, Trash2 } from 'lucide-vue-next';
import { computed, ref } from 'vue';

defineProps<{
    links: any[];
    stats: { live: number; checking: number; lost: number; sent: number; placed: number };
    lastRun: { started_at: string; status: string; result_json: any; error_message: string | null } | null;
    suppressions: { id: string; domain: string; reason: string | null }[];
}>();
const page = usePage<SharedData>();
const w = computed(() => page.props.currentWebsite!);
const canWork = computed(() => ['owner', 'admin', 'editor'].includes(page.props.workspace?.role ?? ''));
const open = ref<string | null>(null);
const checkAll = () => router.post(route('links.monitor', w.value.id), {}, { preserveScroll: true });
const recheck = (id: string) => router.post(route('links.recheck', [w.value.id, id]), {}, { preserveScroll: true });
const form = useForm({ domain: '', reason: '' });
const add = () => form.post(route('suppressions.store', w.value.id), { preserveScroll: true, onSuccess: () => form.reset() });
const remove = (id: string) => router.delete(route('suppressions.destroy', [w.value.id, id]), { preserveScroll: true });
const state: Record<string, [string, string]> = {
    active: ['Live', 'bg-emerald-100 text-emerald-800'],
    checking: ['Checking again', 'bg-amber-100 text-amber-800'],
    lost: ['Lost', 'bg-red-100 text-red-800'],
};
const result: Record<string, string> = {
    found: 'Link found',
    missing: 'Link not found',
    inaccessible: 'Page did not open',
    blocked: 'Site does not allow checks',
    unknown: 'Could not tell',
};
</script>

<template>
    <SeoLayout
        title="Link tracker"
        description="Links to your website. Each one is checked weekly and you get a notification when one is lost or added."
    >
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-xl border p-4">
                <p class="text-xs uppercase text-muted-foreground">Live links</p>
                <p class="text-2xl font-semibold text-emerald-700">{{ stats.live }}</p>
            </div>
            <div class="rounded-xl border p-4">
                <p class="text-xs uppercase text-muted-foreground">Checking again</p>
                <p class="text-2xl font-semibold">{{ stats.checking }}</p>
            </div>
            <div class="rounded-xl border p-4">
                <p class="text-xs uppercase text-muted-foreground">Lost</p>
                <p class="text-2xl font-semibold" :class="stats.lost ? 'text-red-700' : ''">{{ stats.lost }}</p>
            </div>
            <div class="rounded-xl border p-4">
                <p class="text-xs uppercase text-muted-foreground">Messages sent → links won</p>
                <p class="text-2xl font-semibold">{{ stats.sent }} → {{ stats.placed }}</p>
            </div>
        </div>

        <Panel title="Your links" description="A link counts as lost only after two checks, about a day apart. Click a row for its history.">
            <template #actions>
                <Button v-if="canWork" size="sm" variant="outline" @click="checkAll"><RefreshCw /> Check now</Button>
                <Button size="sm" variant="outline" as-child
                    ><a :href="route('links.export', w.id)"><Download /> CSV</a></Button
                >
            </template>
            <p v-if="lastRun" class="mb-2 text-xs text-muted-foreground">
                Last run {{ datetime(lastRun.started_at) }}:
                {{ lastRun.error_message ?? `${lastRun.result_json?.checked ?? 0} checked, ${lastRun.result_json?.new_links ?? 0} new` }}
            </p>
            <div class="overflow-x-auto">
                <table class="w-full text-sm">
                    <thead class="text-left text-xs text-muted-foreground">
                        <tr>
                            <th class="py-1 pr-4">Website</th>
                            <th class="pr-4">Link text</th>
                            <th class="pr-4">Type</th>
                            <th class="pr-4">Status</th>
                            <th class="pr-4">Last checked</th>
                            <th />
                        </tr>
                    </thead>
                    <tbody>
                        <template v-for="l in links" :key="l.id">
                            <tr class="cursor-pointer border-t hover:bg-muted/40" @click="open = open === l.id ? null : l.id">
                                <td class="py-1.5 pr-4 font-medium">{{ l.source_domain }}</td>
                                <td class="max-w-48 truncate pr-4">{{ l.anchor_text || '—' }}</td>
                                <td class="pr-4 text-xs">{{ l.rel_attributes || 'followed' }}</td>
                                <td class="pr-4">
                                    <span class="whitespace-nowrap rounded-full px-2 py-0.5 text-xs" :class="state[l.status]?.[1] ?? 'bg-muted'">{{
                                        state[l.status]?.[0] ?? l.status
                                    }}</span>
                                </td>
                                <td class="pr-4 text-xs text-muted-foreground">{{ l.last_checked_at ? datetime(l.last_checked_at) : 'not yet' }}</td>
                                <td class="whitespace-nowrap text-right" @click.stop>
                                    <Button size="sm" variant="ghost" as-child
                                        ><a :href="l.source_url" target="_blank" rel="noopener noreferrer"><ExternalLink /> Open</a></Button
                                    >
                                    <Button v-if="canWork" size="sm" variant="ghost" @click="recheck(l.id)"><RefreshCw /> Check</Button>
                                </td>
                            </tr>
                            <tr v-if="open === l.id">
                                <td colspan="6" class="bg-muted/40 p-3 text-xs">
                                    <p class="break-all">{{ l.source_url }} → {{ l.target_url }}</p>
                                    <p v-for="c in l.checks" :key="c.id" class="mt-1 text-muted-foreground">
                                        {{ datetime(c.created_at) }}: {{ result[c.result] ?? c.result
                                        }}{{ c.http_status ? ` (HTTP ${c.http_status})` : '' }}{{ c.note ? `. ${c.note}` : '' }}
                                    </p>
                                    <p v-if="!l.checks.length" class="mt-1 text-muted-foreground">No checks yet.</p>
                                </td>
                            </tr>
                        </template>
                        <tr v-if="!links.length">
                            <td colspan="6" class="py-3 text-muted-foreground">
                                No links found yet. Finish the sites on the "Get listed" page; they appear here once they are live.
                            </td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </Panel>

        <Panel title="Do not contact" description="The app will never draft a message to these websites, and open prospects on them are rejected.">
            <form v-if="canWork" class="flex flex-wrap gap-2" @submit.prevent="add">
                <Input v-model="form.domain" class="w-60" placeholder="example.com" aria-label="Website" required />
                <Input v-model="form.reason" class="w-60" placeholder="Reason (optional)" aria-label="Reason" />
                <Button type="submit" :disabled="form.processing">Add</Button>
            </form>
            <p v-if="form.errors.domain" class="mt-1 text-xs text-red-600">{{ form.errors.domain }}</p>
            <ul class="mt-3 space-y-1 text-sm">
                <li v-for="s in suppressions" :key="s.id" class="flex items-center gap-2">
                    <b>{{ s.domain }}</b> <span class="text-muted-foreground">{{ s.reason }}</span>
                    <Button v-if="canWork" size="sm" variant="ghost" :aria-label="`Remove ${s.domain}`" @click="remove(s.id)"><Trash2 /></Button>
                </li>
            </ul>
        </Panel>
    </SeoLayout>
</template>
