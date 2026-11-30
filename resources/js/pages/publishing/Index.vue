<script setup lang="ts">
import Panel from '@/components/seo/Panel.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import SeoLayout from '@/layouts/SeoLayout.vue';
import { datetime } from '@/lib/format';
import type { SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/vue3';
import { ExternalLink, Send } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';

const props = defineProps<{
    platforms: { key: string; name: string; help: string; fields: string[]; label: string | null; can_publish: boolean }[];
    submissions: any[];
    drafts: { id: string; title: string; published_url: string | null }[];
}>();
const page = usePage<SharedData>();
const w = computed(() => page.props.currentWebsite!);
const role = computed(() => page.props.workspace?.role ?? '');
const canWork = computed(() => ['owner', 'admin', 'editor'].includes(role.value));
const canManage = computed(() => ['owner', 'admin'].includes(role.value));
const forms = reactive<Record<string, Record<string, string>>>(
    Object.fromEntries(props.platforms.map((p) => [p.key, Object.fromEntries(p.fields.map((f) => [f, '']))])),
);
const fieldLabel: Record<string, string> = { site_url: 'Site address (https://…)', username: 'Username', secret: 'Application password / API key' };
const failedOn = ref<string | null>(null);
const errors = computed(() => page.props.errors as Record<string, string>);
const connect = (key: string) => {
    failedOn.value = key;
    router.put(route('publishing.connect', [w.value.id, key]), forms[key], { preserveScroll: true, onSuccess: () => (forms[key].secret = '') });
};
const disconnect = (key: string) => router.delete(route('publishing.disconnect', [w.value.id, key]), { preserveScroll: true });
const submission = (draftId: string, key: string) => props.submissions.find((s) => s.content_draft_id === draftId && s.platform === key);
const statusOf = (draftId: string, key: string) => submission(draftId, key)?.status as string | undefined;
const canSend = (draftId: string, key: string) => {
    const s = submission(draftId, key);
    return !s || (s.status === 'failed' && !s.external_id);
};
const canPublish = (draftId: string, key: string) => ['failed', 'draft', undefined].includes(statusOf(draftId, key));
const submit = (d: { id: string; title: string }, p: { key: string; name: string }, publish: boolean) => {
    if (publish && !confirm(`Publish "${d.title}" on ${p.name} now? Everyone can see it.`)) return;
    router.post(route('publishing.submit', [w.value.id, d.id]), { platform: p.key, publish }, { preserveScroll: true });
};
let timer: number | undefined;
onMounted(
    () =>
        (timer = window.setInterval(() => {
            if (props.submissions.some((s) => ['queued', 'sending'].includes(s.status))) router.reload({ only: ['submissions'] });
        }, 3000)),
);
onBeforeUnmount(() => clearInterval(timer));
const notSent = (id: string) => router.post(route('publishing.not-sent', [w.value.id, id]), {}, { preserveScroll: true });
const connected = computed(() => props.platforms.filter((p) => p.label));
const status: Record<string, string> = {
    queued: 'Waiting',
    sending: 'Sending',
    draft: 'Draft created, not public yet',
    published: 'Published',
    failed: 'Failed',
    needs_action: 'Check your account',
};
const nameOf = (key: string) => props.platforms.find((p) => p.key === key)?.name ?? key;
</script>

<template>
    <SeoLayout
        title="Publishing"
        description="Send approved articles to accounts you own. Publish on DEV directly, or send a draft first. Nothing goes out twice."
    >
        <Panel title="1. Connect your accounts" description="Keys are stored encrypted and never shown again.">
            <div class="grid gap-4 lg:grid-cols-2">
                <div v-for="p in platforms" :key="p.key" class="rounded-lg border p-4">
                    <p class="font-medium">{{ p.name }}</p>
                    <p class="mt-1 text-xs text-muted-foreground">{{ p.help }}</p>
                    <div v-if="p.label" class="mt-3 flex items-center justify-between text-sm">
                        <span class="text-emerald-700">Connected: {{ p.label }}</span>
                        <Button v-if="canManage" size="sm" variant="outline" @click="disconnect(p.key)">Disconnect</Button>
                    </div>
                    <form v-else-if="canManage" class="mt-3 space-y-2" @submit.prevent="connect(p.key)">
                        <div v-for="f in p.fields" :key="f">
                            <Input
                                v-model="forms[p.key][f]"
                                :type="f === 'secret' ? 'password' : 'text'"
                                :placeholder="fieldLabel[f]"
                                :aria-label="fieldLabel[f]"
                                autocomplete="off"
                                required
                            />
                            <p v-if="failedOn === p.key && errors[f]" class="mt-1 text-xs text-red-600">{{ errors[f] }}</p>
                        </div>
                        <Button type="submit" size="sm">Connect</Button>
                    </form>
                </div>
            </div>
        </Panel>

        <Panel title="2. Send an article" description="Only articles you approved in Content Studio appear here.">
            <p v-if="errors.platform" class="mb-2 rounded-md bg-amber-50 p-2 text-sm text-amber-900">{{ errors.platform }}</p>
            <div v-for="d in drafts" :key="d.id" class="flex flex-wrap items-center justify-between gap-2 border-t py-2 text-sm">
                <Link :href="route('content.drafts.edit', [w.id, d.id])" class="font-medium hover:underline">{{ d.title }}</Link>
                <span v-if="canWork" class="flex flex-wrap items-center gap-2">
                    <template v-for="p in connected" :key="p.key">
                        <span v-if="statusOf(d.id, p.key) === 'published'" class="text-xs text-emerald-700">Published on {{ p.name }}</span>
                        <Button v-if="p.can_publish && canPublish(d.id, p.key)" size="sm" @click="submit(d, p, true)"
                            ><Send /> Publish on {{ p.name }}</Button
                        >
                        <Button v-if="canSend(d.id, p.key)" size="sm" variant="outline" @click="submit(d, p, false)"
                            >Send draft to {{ p.name }}</Button
                        >
                    </template>
                </span>
            </div>
            <p v-if="!drafts.length" class="text-sm text-muted-foreground">No approved articles yet. Approve one in Content Studio first.</p>
            <p v-else-if="!connected.length" class="mt-2 text-sm text-muted-foreground">Connect an account above to send these.</p>
        </Panel>

        <Panel title="History">
            <div v-for="s in submissions" :key="s.id" class="flex flex-wrap items-center justify-between gap-2 border-t py-2 text-sm">
                <span>
                    <b>{{ s.draft?.title }}</b> · {{ nameOf(s.platform) }} · {{ datetime(s.created_at) }}<br />
                    <span class="text-xs text-muted-foreground">{{ status[s.status] ?? s.status }}{{ s.error ? `. ${s.error}` : '' }}</span>
                </span>
                <span class="flex gap-2">
                    <Button v-if="s.external_url" size="sm" variant="outline" as-child
                        ><a :href="s.external_url" target="_blank" rel="noopener noreferrer"
                            ><ExternalLink /> {{ s.status === 'published' ? 'Open post' : 'Open draft' }}</a
                        ></Button
                    >
                    <Button v-if="s.status === 'needs_action' && canWork" size="sm" variant="outline" @click="notSent(s.id)">It is not there</Button>
                </span>
            </div>
            <p v-if="!submissions.length" class="text-sm text-muted-foreground">Nothing sent yet.</p>
        </Panel>
    </SeoLayout>
</template>
