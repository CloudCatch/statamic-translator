<script setup>
import ProviderAlerts from '../../lib/ProviderAlerts.vue';
import ChoiceSelect from '../../lib/ChoiceSelect.vue';
import { computed, onMounted, reactive, ref } from 'vue';
import { Head } from '@statamic/cms/inertia';
import { Badge, Button, Header, Input, Select, Textarea } from '@statamic/cms/ui';
import { ago, debounce, del, error, get, number, patch, post, success } from '../../lib/http.js';

const props = defineProps({
    providerAlerts: { type: Array, default: () => [] },
    locales: { type: Array, required: true },
    statuses: { type: Array, required: true },
    canEdit: { type: Boolean, default: false },
    urls: { type: Object, required: true },
});

const rows = ref([]);
const meta = reactive({ total: 0, page: 1, perPage: 25, lastPage: 1 });
const stats = ref({});
const loading = ref(false);
const selected = ref(new Set());
const editing = reactive({ id: null, text: '', saving: false });
const filters = reactive({ search: '', locale: '', status: '', manual: '', orderby: 'updated_at', order: 'desc' });

const statusColor = { translated: 'green', manual: 'blue', pending: 'default', stale: 'amber', failed: 'red' };

const localeOptions = computed(() => [
    { label: 'All languages', value: '' },
    ...props.locales.map((l) => ({ label: `${l.native} (${l.code})`, value: l.code })),
]);
const statusOptions = computed(() => [
    { label: 'Any status', value: '' },
    ...props.statuses.map((s) => ({ label: s.charAt(0).toUpperCase() + s.slice(1), value: s })),
]);
const originOptions = [
    { label: 'Any author', value: '' },
    { label: 'Written by a person', value: 'manual' },
    { label: 'Machine only', value: 'automatic' },
];

const allSelected = computed(() => rows.value.length > 0 && rows.value.every((row) => selected.value.has(row.id)));
const total = computed(() => Object.values(stats.value).reduce((sum, n) => sum + n, 0));

async function load(page = 1) {
    loading.value = true;

    try {
        const response = await get(props.urls.list, { ...filters, page, per_page: meta.perPage });

        rows.value = response.data;
        Object.assign(meta, response.meta);
        stats.value = response.stats;
        selected.value = new Set();
    } finally {
        loading.value = false;
    }
}

const reload = debounce(() => load(1), 350);

function sortBy(column) {
    filters.order = filters.orderby === column && filters.order === 'desc' ? 'asc' : 'desc';
    filters.orderby = column;
    load(1);
}

function sortMark(column) {
    return filters.orderby === column ? (filters.order === 'asc' ? ' ↑' : ' ↓') : '';
}

function toggleAll() {
    selected.value = allSelected.value ? new Set() : new Set(rows.value.map((row) => row.id));
}

function toggle(id) {
    const next = new Set(selected.value);
    next.has(id) ? next.delete(id) : next.add(id);
    selected.value = next;
}

const urlFor = (id, suffix = '') => props.urls.item.replace('__ID__', id) + suffix;

function replaceRow(updated) {
    const index = rows.value.findIndex((row) => row.id === updated.id);

    if (index !== -1 && updated.id) rows.value[index] = updated;
}

function startEdit(row) {
    if (!props.canEdit) return;

    editing.id = row.id;
    editing.text = row.effective ?? '';
}

async function saveEdit(row) {
    editing.saving = true;

    try {
        const { data } = await patch(urlFor(row.id), { text: editing.text });
        replaceRow(data);
        editing.id = null;
        success('Translation saved');
        refreshStats();
    } finally {
        editing.saving = false;
    }
}

async function act(row, action) {
    try {
        if (action === 'delete') {
            if (!window.confirm('Delete this translation? It will be translated again the next time the page is viewed.')) return;

            await del(urlFor(row.id));
            rows.value = rows.value.filter((r) => r.id !== row.id);
            meta.total -= 1;
        } else {
            const { data } = await post(urlFor(row.id, `/${action}`));
            replaceRow(data);
        }

        success({ lock: 'Locked', unlock: 'Unlocked', revert: 'Back to the machine translation', regenerate: 'Translated again', delete: 'Deleted' }[action]);
        refreshStats();
    } catch (e) {
        // Statamic has already shown the server's message.
    }
}

async function bulk(action) {
    const ids = [...selected.value];

    if (action === 'delete' && !window.confirm(`Delete ${ids.length} translation(s)?`)) return;

    try {
        const result = await post(props.urls.bulk, { action, ids });

        success(`${result.done} updated${result.skipped ? `, ${result.skipped} skipped (written or locked by a person)` : ''}`);
        load(meta.page);
    } catch (e) {
        error('That did not work.');
    }
}

async function refreshStats() {
    const response = await get(props.urls.list, { ...filters, page: meta.page, per_page: 5 });
    stats.value = response.stats;
}

function exportUrl(format) {
    const params = new URLSearchParams({ format, locale: filters.locale, status: filters.status });

    return `${props.urls.export}?${params}`;
}

onMounted(() => load(1));
</script>

<template>
    <Head title="Translations" />

    <div class="lp-page">
        <Header title="Translations" icon="globe-arrow">
            <template v-if="urls.export">
                <Button text="Export" icon="download" :href="exportUrl('jsonl')" />
            </template>
        </Header>
        <ProviderAlerts :alerts="providerAlerts" />

        <p class="lp-muted">
            Every sentence the site has translated, stored once and served from your own database. Correct a translation
            and your version wins from then on, even when the machine is asked again.
        </p>

        <div class="lp-stats">
            <Badge v-for="(count, status) in stats" :key="status" :color="statusColor[status] || 'default'" :text="`${status}: ${number(count)}`" />
            <Badge v-if="total === 0 && !loading" text="Nothing translated yet: visit a page in another language" />
        </div>

        <div class="lp-toolbar">
            <div class="lp-grow">
                <Input v-model="filters.search" placeholder="Search source and translations" @update:model-value="reload" />
            </div>
            <ChoiceSelect v-model="filters.locale" :options="localeOptions" @update:model-value="load(1)" />
            <ChoiceSelect v-model="filters.status" :options="statusOptions" @update:model-value="load(1)" />
            <ChoiceSelect v-model="filters.manual" :options="originOptions" @update:model-value="load(1)" />
        </div>

        <div v-if="canEdit && selected.size" class="lp-bulk">
            <strong>{{ selected.size }} selected</strong>
            <Button size="sm" text="Lock" @click="bulk('lock')" />
            <Button size="sm" text="Unlock" @click="bulk('unlock')" />
            <Button size="sm" text="Back to machine" @click="bulk('revert')" />
            <Button size="sm" text="Translate again" @click="bulk('regenerate')" />
            <Button size="sm" variant="danger" text="Delete" @click="bulk('delete')" />
        </div>

        <div class="lp-table-wrap">
            <table class="lp-table">
                <thead>
                    <tr>
                        <th v-if="canEdit" style="width: 2rem"><input type="checkbox" :checked="allSelected" aria-label="Select all" @change="toggleAll" /></th>
                        <th><button @click="sortBy('source_text')">Source{{ sortMark('source_text') }}</button></th>
                        <th>Translation</th>
                        <th><button @click="sortBy('locale')">Language{{ sortMark('locale') }}</button></th>
                        <th><button @click="sortBy('status')">Status{{ sortMark('status') }}</button></th>
                        <th><button @click="sortBy('updated_at')">Updated{{ sortMark('updated_at') }}</button></th>
                        <th v-if="canEdit"></th>
                    </tr>
                </thead>
                <tbody>
                    <tr v-for="row in rows" :key="row.id">
                        <td v-if="canEdit"><input type="checkbox" :checked="selected.has(row.id)" :aria-label="`Select ${row.source}`" @change="toggle(row.id)" /></td>
                        <td class="lp-cell-text">{{ row.source }}</td>
                        <td class="lp-cell-text">
                            <div v-if="editing.id === row.id" class="lp-edit">
                                <Textarea v-model="editing.text" :rows="3" elastic />
                                <p v-if="row.hasMarkup" class="lp-muted">
                                    This sentence contains links or emphasis, written as <code>&lt;a data-lt="0"&gt;…&lt;/a&gt;</code>. Keep the markers in place.
                                </p>
                                <div class="lp-edit-actions">
                                    <Button variant="primary" size="sm" text="Save" :loading="editing.saving" @click="saveEdit(row)" />
                                    <Button size="sm" text="Cancel" @click="editing.id = null" />
                                </div>
                            </div>
                            <template v-else>
                                <span
                                    :class="{ 'lp-clickable': canEdit }"
                                    :title="canEdit ? 'Click to edit' : ''"
                                    @click="startEdit(row)"
                                >
                                    <template v-if="row.effective">{{ row.effective }}</template>
                                    <em v-else class="lp-muted">{{ row.status === 'failed' ? 'The provider could not translate this' : 'Not translated yet' }}</em>
                                </span>
                                <div v-if="row.manual && row.automatic && row.manual !== row.automatic" class="lp-muted">Machine said: {{ row.automatic }}</div>
                            </template>
                        </td>
                        <td class="lp-cell-nowrap">{{ row.locale }}</td>
                        <td class="lp-cell-nowrap">
                            <Badge :color="statusColor[row.status] || 'default'" :text="row.status" />
                            <Badge v-if="row.locked" color="blue" text="locked" />
                            <div v-if="row.provider" class="lp-muted">{{ row.provider }}</div>
                        </td>
                        <td class="lp-cell-nowrap lp-muted">{{ ago(row.updatedAt) }}</td>
                        <td v-if="canEdit" class="lp-cell-nowrap">
                            <Button v-if="!row.locked" size="xs" variant="ghost" text="Lock" @click="act(row, 'lock')" />
                            <Button v-else size="xs" variant="ghost" text="Unlock" @click="act(row, 'unlock')" />
                            <Button v-if="row.manual" size="xs" variant="ghost" text="Revert" @click="act(row, 'revert')" />
                            <Button v-if="!row.locked && !row.manual" size="xs" variant="ghost" text="Redo" @click="act(row, 'regenerate')" />
                            <Button size="xs" variant="ghost" text="Delete" @click="act(row, 'delete')" />
                        </td>
                    </tr>
                    <tr v-if="!rows.length && !loading">
                        <td :colspan="canEdit ? 7 : 5"><div class="lp-empty">No translations match.</div></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="lp-pager">
            <span class="lp-muted">{{ number(meta.total) }} translation(s)</span>
            <div class="lp-row">
                <Button size="sm" text="Previous" :disabled="meta.page <= 1 || loading" @click="load(meta.page - 1)" />
                <span class="lp-muted">Page {{ meta.page }} of {{ meta.lastPage }}</span>
                <Button size="sm" text="Next" :disabled="meta.page >= meta.lastPage || loading" @click="load(meta.page + 1)" />
            </div>
        </div>
    </div>
</template>
