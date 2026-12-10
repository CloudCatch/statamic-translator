<script setup>
import ProviderAlerts from '../../lib/ProviderAlerts.vue';
import ChoiceSelect from '../../lib/ChoiceSelect.vue';
import { computed, onMounted, reactive, ref } from 'vue';
import { Head } from '@statamic/cms/inertia';
import { Badge, Button, Header, Input, Select } from '@statamic/cms/ui';
import { debounce, error, get, number, post, put, success } from '../../lib/http.js';

const props = defineProps({
    providerAlerts: { type: Array, default: () => [] },
    locales: { type: Array, required: true },
    collections: { type: Array, default: () => [] },
    taxonomies: { type: Array, default: () => [] },
    urls: { type: Object, required: true },
});

const type = ref('entry');
const source = ref('');
const search = ref('');
const rows = ref([]);
const meta = reactive({ total: 0, page: 1, perPage: 25, lastPage: 1 });
const loading = ref(false);
const drafts = reactive({}); // id -> locale -> text being typed
const proposed = reactive({}); // id -> locale -> suggestion not yet saved
const saved = reactive({}); // id|locale -> true, briefly
const suggesting = ref('');

const groupOptions = computed(() => [
    { label: type.value === 'entry' ? 'All collections' : 'All taxonomies', value: '' },
    ...(type.value === 'entry' ? props.collections : props.taxonomies).map((g) => ({ label: g.title, value: g.handle })),
]);
const typeOptions = [
    { label: 'Pages and entries', value: 'entry' },
    { label: 'Terms', value: 'term' },
];
const pendingCount = computed(() => Object.values(proposed).reduce((sum, byLocale) => sum + Object.keys(byLocale).length, 0));

async function load(page = 1) {
    loading.value = true;

    try {
        const response = await get(props.urls.list, { type: type.value, source: source.value, search: search.value, page });

        rows.value = response.data;
        Object.assign(meta, response.meta);

        for (const row of rows.value) {
            drafts[row.id] = { ...(row.translated || {}) };
        }
    } finally {
        loading.value = false;
    }
}

const reload = debounce(() => load(1), 350);

function changeType() {
    source.value = '';
    load(1);
}

const endpoint = (row, locale) => props.urls.item.replace('__TYPE__', type.value).replace('__ID__', encodeURIComponent(row.id)).replace('__LOCALE__', locale);

function valueFor(row, locale) {
    return proposed[row.id]?.[locale] ?? drafts[row.id]?.[locale] ?? '';
}

function isPending(row, locale) {
    return proposed[row.id]?.[locale] !== undefined;
}

function typing(row, locale, value) {
    if (proposed[row.id]) delete proposed[row.id][locale];
    drafts[row.id] = { ...drafts[row.id], [locale]: value };
}

async function persist(row, locale) {
    const value = valueFor(row, locale);

    if (value === (row.translated?.[locale] ?? '')) return;

    try {
        const result = await put(endpoint(row, locale), { slug: value });

        // The server may have cleaned or suffixed it to stay unique; show what is really stored.
        drafts[row.id] = { ...drafts[row.id], [locale]: result.slug };
        row.translated = { ...(row.translated || {}), [locale]: result.slug };
        if (proposed[row.id]) delete proposed[row.id][locale];
        if (!result.slug) delete row.translated[locale];

        saved[`${row.id}|${locale}`] = true;
        setTimeout(() => delete saved[`${row.id}|${locale}`], 1800);
    } catch (e) {
        // Statamic has already shown the message.
    }
}

async function setAvailability(row, locale, available) {
    const url = props.urls.availability.replace('__TYPE__', type.value).replace('__ID__', encodeURIComponent(row.id)).replace('__LOCALE__', locale);

    try {
        const result = await put(url, { disabled: !available });
        row.disabled = result.disabled;
    } catch (e) {
        // Statamic has already shown the message.
    }
}

const isOff = (row, locale) => (row.disabled || []).includes(locale);

async function suggest(locale) {
    suggesting.value = locale;

    try {
        const items = rows.value.filter((row) => !(row.translated || {})[locale]).map((row) => ({ id: row.id, slug: row.slug }));

        if (!items.length) {
            success('Every page on this screen already has a slug in that language.');
            return;
        }

        const { suggestions } = await post(props.urls.suggest, { locale, items });

        for (const [id, slug] of Object.entries(suggestions)) {
            proposed[id] = { ...(proposed[id] || {}), [locale]: slug };
        }

        const count = Object.keys(suggestions).length;
        count ? success(`${count} suggestion(s). Review them, then save.`) : error('The provider offered nothing for these.');
    } finally {
        suggesting.value = '';
    }
}

async function saveSuggestions() {
    for (const row of rows.value) {
        for (const locale of Object.keys(proposed[row.id] || {})) {
            await persist(row, locale);
        }
    }

    success('Saved');
}

function discardSuggestions() {
    for (const id of Object.keys(proposed)) delete proposed[id];
}

onMounted(() => load(1));
</script>

<template>
    <Head title="URLs" />

    <div class="lp-page">
        <Header title="Translated URLs" icon="link" />
        <ProviderAlerts :alerts="providerAlerts" />

        <p class="lp-muted">
            Give a page its own address in each language: <code>/about</code> can be <code>/es/sobre-nosotros</code>.
            Leave a box empty to keep the source slug. Changes save when you leave the box. Untick available to remove a page from a language altogether.
        </p>

        <div v-if="!locales.length" class="lp-empty">Choose the languages the site is translated into under Settings first.</div>

        <template v-else>
            <div class="lp-toolbar">
                <Select v-model="type" :options="typeOptions" @update:model-value="changeType" />
                <ChoiceSelect v-model="source" :options="groupOptions" @update:model-value="load(1)" />
                <div class="lp-grow"><Input v-model="search" placeholder="Search by title or slug" @update:model-value="reload" /></div>
            </div>

            <div class="lp-row">
                <span class="lp-muted">Suggest slugs with machine translation:</span>
                <Button v-for="l in locales" :key="l.code" size="sm" :text="l.native" :loading="suggesting === l.code" @click="suggest(l.code)" />
                <template v-if="pendingCount">
                    <Badge color="amber" :text="`${pendingCount} unsaved suggestion(s)`" />
                    <Button size="sm" variant="primary" text="Save suggestions" @click="saveSuggestions" />
                    <Button size="sm" text="Discard" @click="discardSuggestions" />
                </template>
            </div>

            <div class="lp-table-wrap">
                <table class="lp-table">
                    <thead>
                        <tr>
                            <th>Page</th>
                            <th v-for="l in locales" :key="l.code">{{ l.native }} <span class="lp-muted">{{ l.prefix }}/</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr v-for="row in rows" :key="row.id">
                            <td class="lp-cell-text">
                                <strong>{{ row.title }}</strong>
                                <div class="lp-muted">{{ row.url || '/' + row.slug }}</div>
                            </td>
                            <td v-for="l in locales" :key="l.code">
                                <input
                                    class="lp-input"
                                    :class="{ 'lp-pending': isPending(row, l.code) }"
                                    :value="valueFor(row, l.code)"
                                    :placeholder="row.slug"
                                    :aria-label="`${row.title} in ${l.native}`"
                                    @input="typing(row, l.code, $event.target.value)"
                                    @blur="persist(row, l.code)"
                                    @keydown.enter.prevent="$event.target.blur()"
                                />
                                <span v-if="saved[`${row.id}|${l.code}`]" class="lp-muted"> saved</span>
                                <label class="lp-muted lp-avail" :title="`Untick to remove this page from ${l.native}: it answers 404 there and is left out of the language switcher`">
                                    <input type="checkbox" :checked="!isOff(row, l.code)" @change="setAvailability(row, l.code, $event.target.checked)" />
                                    {{ isOff(row, l.code) ? 'not in this language' : 'available' }}
                                </label>
                            </td>
                        </tr>
                        <tr v-if="!rows.length && !loading"><td :colspan="locales.length + 1"><div class="lp-empty">Nothing to show.</div></td></tr>
                    </tbody>
                </table>
            </div>

            <div class="lp-pager">
                <span class="lp-muted">{{ number(meta.total) }} item(s)</span>
                <div class="lp-row">
                    <Button size="sm" text="Previous" :disabled="meta.page <= 1 || loading" @click="load(meta.page - 1)" />
                    <span class="lp-muted">Page {{ meta.page }} of {{ meta.lastPage }}</span>
                    <Button size="sm" text="Next" :disabled="meta.page >= meta.lastPage || loading" @click="load(meta.page + 1)" />
                </div>
            </div>
        </template>
    </div>
</template>
