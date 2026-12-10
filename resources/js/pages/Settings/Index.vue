<script setup>
import ProviderAlerts from '../../lib/ProviderAlerts.vue';
import ChoiceSelect from '../../lib/ChoiceSelect.vue';
import { computed, onMounted, reactive, ref, watch } from 'vue';
import { Head } from '@statamic/cms/inertia';
import { Alert, Badge, Button, Field, Header, Input, Panel, Select, Switch, Textarea } from '@statamic/cms/ui';
import { debounce, error, post, put, success } from '../../lib/http.js';

const props = defineProps({
    providerAlerts: { type: Array, default: () => [] },
    settings: { type: Object, required: true },
    options: { type: Object, required: true },
    urls: { type: Object, required: true },
});

const clone = (value) => JSON.parse(JSON.stringify(value));

const form = reactive(clone(props.settings));
const snapshot = ref('');
const saving = ref(false);
const tab = ref('languages');
const languageSearch = ref('');
const previewHtml = ref('');
const antlersTag = '{' + '{ translator:switcher }' + '}';

// Archive segments are stored as { es: { blog: 'diario' } }; a list of rows is what a person edits.
const archiveRows = ref(flattenArchive(form.archive_slugs));

function flattenArchive(map) {
    const rows = [];

    for (const [locale, bases] of Object.entries(map || {})) {
        for (const [base, translated] of Object.entries(bases)) rows.push({ locale, base, translated });
    }

    return rows;
}

function inflateArchive(rows) {
    const map = {};

    for (const row of rows) {
        if (!row.locale || !row.base.trim() || !row.translated.trim()) continue;
        (map[row.locale] ||= {})[row.base.trim()] = row.translated.trim();
    }

    return map;
}

const tabs = [
    { id: 'languages', label: 'Languages' },
    { id: 'translation', label: 'Translation' },
    { id: 'urls', label: 'URLs' },
    { id: 'rules', label: 'Exclusions' },
    { id: 'switcher', label: 'Switcher' },
];

const payload = () => ({ ...clone(form), archive_slugs: inflateArchive(archiveRows.value) });
const dirty = computed(() => JSON.stringify(payload()) !== snapshot.value);
snapshot.value = JSON.stringify(payload());

const catalog = computed(() => props.options.locales);
const catalogLabel = (code) => {
    const found = catalog.value.find((l) => l.code === code);

    return found ? `${found.native} (${found.code})` : code;
};
const sourceOptions = computed(() => catalog.value.map((l) => ({ label: `${l.native}: ${l.name} (${l.code})`, value: l.code })));
const visibleLanguages = computed(() => {
    const q = languageSearch.value.trim().toLowerCase();

    return catalog.value.filter((l) => l.code !== form.source && (!q || `${l.native} ${l.name} ${l.code}`.toLowerCase().includes(q)));
});

function toggleLanguage(code) {
    const index = form.enabled.indexOf(code);

    index === -1 ? form.enabled.push(code) : form.enabled.splice(index, 1);
}

const providerOptions = computed(() => [
    { label: 'Automatic: try each connected provider in turn', value: 'auto' },
    ...props.options.providers.map((p) => ({ label: p.name + (p.connected ? '' : ' (no key)'), value: p.id })),
]);
const registerOptions = [
    { label: 'Provider default', value: '' },
    { label: 'Formal', value: 'more' },
    { label: 'Informal', value: 'less' },
];

const protectedTerms = computed({
    get: () => (form.protected_terms || []).join('\n'),
    set: (value) => (form.protected_terms = value.split('\n').map((t) => t.trim()).filter(Boolean)),
});

const choices = (name) => (props.options.switcher[name] || []).map((v) => ({ label: v, value: v }));
const positionOptions = computed(() => props.options.floating.positions.map((v) => ({ label: v.replace('_', ' '), value: v })));
const floatingLayoutOptions = computed(() => props.options.floating.layouts.map((v) => ({ label: v, value: v })));

const localeChoice = computed(() => [{ label: 'Every language', value: '' }, ...form.enabled.map((c) => ({ label: catalogLabel(c), value: c }))]);
const enabledChoice = computed(() => form.enabled.map((c) => ({ label: catalogLabel(c), value: c })));
const kindOptions = computed(() => props.options.rules.kinds.map((k) => ({ label: { path: 'Address', collection: 'Collection', taxonomy: 'Taxonomy' }[k] || k, value: k })));
const operatorOptions = computed(() => props.options.rules.operators.map((o) => ({ label: o.toLowerCase().replaceAll('_', ' '), value: o })));
const behaviorOptions = [
    { label: 'Send the visitor to the source-language page', value: 'redirect' },
    { label: 'Show the page in the source language', value: 'not_translated' },
    { label: 'Answer as though the page does not exist', value: 'not_found' },
];

// -- Glossary and rules ----------------------------------------------------------------------

const addTerm = () => form.glossary.push({ term: '', locale: '', translation: '' });
const addRule = () => form.excluded_paths.push({ kind: 'path', operator: 'START_WITH', value: '', languages: [], behavior: 'redirect', hide_switcher: false, include_archive: false });
const addArchive = () => archiveRows.value.push({ locale: form.enabled[0] ?? '', base: '', translated: '' });

function move(list, index, delta) {
    const target = index + delta;

    if (target < 0 || target >= list.length) return;
    list.splice(target, 0, list.splice(index, 1)[0]);
}

function toggleRuleLanguage(rule, code) {
    const index = rule.languages.indexOf(code);

    index === -1 ? rule.languages.push(code) : rule.languages.splice(index, 1);
}

function valueOptions(rule) {
    return (rule.kind === 'collection' ? props.options.collections : props.options.taxonomies).map((g) => ({ label: g.title, value: g.handle }));
}

// -- Saving ----------------------------------------------------------------------------------

async function save() {
    saving.value = true;

    try {
        const result = await put(props.urls.save, { settings: payload() });

        Object.keys(form).forEach((key) => delete form[key]);
        Object.assign(form, clone(result.settings));
        archiveRows.value = flattenArchive(form.archive_slugs);
        snapshot.value = JSON.stringify(payload());

        success('Settings saved');
        result.warnings.forEach((w) => error(w));
    } catch (e) {
        // Statamic has already shown the message.
    } finally {
        saving.value = false;
    }
}

// -- Live preview of the switcher ------------------------------------------------------------

const refreshPreview = debounce(async () => {
    try {
        const { html, css } = await post(props.urls.preview, {
            layout: form.switcher_layout,
            labels: form.switcher_labels,
            flags: form.switcher_flags,
            flag_shape: form.switcher_flag_shape,
        });

        previewHtml.value = `<!doctype html><meta charset="utf-8"><style>body{font:16px system-ui;margin:1rem}${css}</style>${html || '<em>Choose at least one language to translate into.</em>'}`;
    } catch (e) {
        previewHtml.value = '';
    }
}, 300);

watch(() => [form.switcher_layout, form.switcher_labels, form.switcher_flags, form.switcher_flag_shape], refreshPreview);
onMounted(refreshPreview);
</script>

<template>
    <Head title="Settings" />

    <div class="lp-page">
        <Header title="Statamic Translator settings" icon="cog">
            <Button variant="primary" text="Save" :disabled="!dirty" :loading="saving" @click="save" />
        </Header>
        <ProviderAlerts :alerts="providerAlerts" />

        <div class="lp-tabs" role="tablist">
            <button v-for="t in tabs" :key="t.id" class="lp-tab" role="tab" :aria-selected="tab === t.id" @click="tab = t.id">{{ t.label }}</button>
        </div>

        <!-- Languages -->
        <div v-show="tab === 'languages'" class="lp-stack">
            <Panel heading="Source language" subheading="The language your content is written in">
<div class="lp-body">
                <div class="lp-narrow"><Select v-model="form.source" :options="sourceOptions" /></div>
            </div>
</Panel>

            <Panel heading="Languages to translate into" :subheading="`${form.enabled.length} selected`">
<div class="lp-body">
                <div class="lp-stack">
                    <div class="lp-chips">
                        <Badge v-for="code in form.enabled" :key="code" color="blue" :text="catalogLabel(code)" />
                        <span v-if="!form.enabled.length" class="lp-muted">None yet. Pick from the list below.</span>
                    </div>
                    <Input v-model="languageSearch" placeholder="Search languages" />
                    <div class="lp-langs">
                        <label v-for="l in visibleLanguages" :key="l.code" class="lp-lang">
                            <input type="checkbox" :checked="form.enabled.includes(l.code)" @change="toggleLanguage(l.code)" />
                            <span>{{ l.native }} <span class="lp-muted">{{ l.name }} · {{ l.code }}</span></span>
                        </label>
                    </div>
                </div>
            </div>
</Panel>

            <Panel v-if="form.enabled.length" heading="Per language" subheading="The address segment, the voice, and the flag">
<div class="lp-body">
                <div class="lp-table-wrap">
                    <table class="lp-table">
                        <thead><tr><th>Language</th><th>URL segment</th><th>Voice</th><th>Flag</th></tr></thead>
                        <tbody>
                            <tr v-for="code in form.enabled" :key="code">
                                <td>{{ catalogLabel(code) }}</td>
                                <td>
                                    <input class="lp-input" :placeholder="code" :value="form.slugs[code] || ''" :aria-label="`URL segment for ${code}`"
                                           @input="form.slugs[code] = $event.target.value.trim().toLowerCase()" />
                                    <div class="lp-muted">/{{ form.slugs[code] || code }}/about</div>
                                </td>
                                <td>
                                    <ChoiceSelect :model-value="form.formality[code] || ''" :options="registerOptions"
                                            @update:model-value="(v) => (v ? (form.formality[code] = v) : delete form.formality[code])" />
                                </td>
                                <td>
                                    <input class="lp-input" list="lp-flag-regions" :placeholder="'automatic'" :value="form.language_flags[code] ?? ''" :aria-label="`Flag for ${code}`"
                                           @input="form.language_flags[code] = $event.target.value.trim().toLowerCase()" />
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <datalist id="lp-flag-regions"><option v-for="r in options.flagRegions" :key="r" :value="r" /></datalist>
                <p class="lp-muted">Leave the segment empty to use the language code. Formality is only used by providers that offer it. An empty flag follows the language's usual country; type a country code to change it.</p>
            </div>
</Panel>
        </div>

        <!-- Translation -->
        <div v-show="tab === 'translation'" class="lp-stack">
            <Panel heading="Providers" subheading="Keys live in the environment, so they never reach version control">
<div class="lp-body">
                <div class="lp-stack">
                    <Field label="Which provider translates">
                        <div class="lp-narrow"><Select v-model="form.mt_provider" :options="providerOptions" /></div>
                    </Field>
                    <div v-for="p in options.providers" :key="p.id" class="lp-row">
                        <strong>{{ p.name }}</strong>
                        <Badge :color="p.connected ? 'green' : 'default'" :text="p.connected ? 'connected' : 'no key'" />
                        <span v-if="!p.connected" class="lp-muted">Set <code>{{ p.env }}</code> in your <code>.env</code> file.</span>
                    </div>
                    <Field v-if="form.mt_provider === 'microsoft-translator' || form.mt_provider === 'auto'" label="Microsoft region" instructions="Only for a regional Azure resource, such as westeurope. Leave empty for a global one.">
                        <Input v-model="form.microsoft_region" placeholder="global" />
                    </Field>
                </div>
            </div>
</Panel>

            <Panel heading="When a page is first visited">
<div class="lp-body">
                <div class="lp-stack">
                    <Field inline label="Translate while the visitor waits" instructions="On: the first visitor to a new page waits a moment and everyone after is instant. Off: untranslated text is served until something else has translated it.">
                        <Switch v-model="form.immediate" />
                    </Field>
                </div>
            </div>
</Panel>

            <Panel heading="Beyond the page" subheading="Content that is not part of a rendered page">
<div class="lp-body">
                <div class="lp-stack">
                    <Field inline label="Translate pages in the background when an entry is saved" instructions="Queues a job that visits the entry in every language, so the first visitor never waits. Needs a queue worker.">
                        <Switch v-model="form.warmup" />
                    </Field>
                    <Field inline label="Translate API and GraphQL responses" instructions="A caller names its language with an X-Translator-Locale header or by the page it calls from. Answered from stored translations only, so a caller can never spend your provider quota.">
                        <Switch v-model="form.dynamic" />
                    </Field>
                    <Field inline label="Translate outgoing email" instructions="Visitors get mail in the language they were reading. Your own team's addresses are never translated unless a user's profile language says so.">
                        <Switch v-model="form.translate_email" />
                    </Field>
                </div>
            </div>
</Panel>

            <Panel heading="Cost control">
<div class="lp-body">
                <div class="lp-stack">
                    <Field label="Monthly character ceiling" instructions="Providers pause at this many characters each month. Zero means no ceiling. Stored translations are always served.">
                        <input class="lp-input" type="number" min="0" step="1000" v-model.number="form.monthly_character_limit" />
                    </Field>
                    <Field inline label="Allow providers outside production" :instructions="`This site runs in the ${options.environment} environment. A copied database or a laptop carries your live keys, so non-production sites never call a provider unless you say so.`">
                        <Switch v-model="form.allow_provider_outside_production" />
                    </Field>
                </div>
            </div>
</Panel>

            <Panel heading="Protected terms" subheading="Brand names the machine must leave exactly as written, one per line">
<div class="lp-body">
                <Textarea v-model="protectedTerms" :rows="4" placeholder="Acme Cloud&#10;Statamic" />
            </div>
</Panel>

            <Panel heading="Glossary" subheading="This term, in this language, always becomes that translation. Leave the translation empty to keep the term as written.">
<div class="lp-body">
                <div class="lp-stack">
                    <div v-for="(row, index) in form.glossary" :key="index" class="lp-row">
                        <input class="lp-input" v-model="row.term" placeholder="Term" />
                        <div class="lp-fit"><ChoiceSelect v-model="row.locale" :options="localeChoice" /></div>
                        <input class="lp-input" v-model="row.translation" placeholder="Translation (empty = keep as written)" />
                        <Button size="xs" variant="ghost" text="Remove" @click="form.glossary.splice(index, 1)" />
                    </div>
                    <div><Button size="sm" text="Add a term" @click="addTerm" /></div>
                </div>
            </div>
</Panel>
        </div>

        <!-- URLs -->
        <div v-show="tab === 'urls'" class="lp-stack">
            <Panel heading="Language redirect">
<div class="lp-body">
                <Field inline label="Send first-time visitors to their browser's language" instructions="Crawlers, signed-in users and forms are never redirected, and a visitor's own choice always wins from then on.">
                    <Switch v-model="form.auto_redirect" />
                </Field>
            </div>
</Panel>

            <Panel heading="Translated base segments" subheading="A collection or taxonomy route can have its own word per language: /blog becomes /es/diario">
<div class="lp-body">
                <div class="lp-stack">
                    <div v-for="(row, index) in archiveRows" :key="index" class="lp-row">
                        <div class="lp-fit"><Select v-model="row.locale" :options="enabledChoice" /></div>
                        <input class="lp-input" v-model="row.base" placeholder="Source segment, e.g. blog" />
                        <span>→</span>
                        <input class="lp-input" v-model="row.translated" placeholder="Translated, e.g. diario" />
                        <Button size="xs" variant="ghost" text="Remove" @click="archiveRows.splice(index, 1)" />
                    </div>
                    <div><Button size="sm" text="Add a segment" :disabled="!form.enabled.length" @click="addArchive" /></div>
                    <p class="lp-muted">The address of each individual page is set under URLs in the menu.</p>
                </div>
            </div>
</Panel>
        </div>

        <!-- Exclusions -->
        <div v-show="tab === 'rules'" class="lp-stack">
            <Alert variant="tip" text="Rules decide which pages are not translated. They are checked in order and the first match wins, so put an exception above the rule it is an exception to." />

            <div v-for="(rule, index) in form.excluded_paths" :key="index" class="lp-rule">
                <div class="lp-rule-head">
                    <strong>{{ index + 1 }}.</strong>
                    <div class="lp-fit"><Select v-model="rule.kind" :options="kindOptions" @update:model-value="rule.value = ''" /></div>
                    <template v-if="rule.kind === 'path'">
                        <div class="lp-fit"><Select v-model="rule.operator" :options="operatorOptions" /></div>
                        <input class="lp-input" v-model="rule.value" placeholder="/legal" />
                    </template>
                    <template v-else>
                        <div class="lp-fit"><Select v-model="rule.value" :options="valueOptions(rule)" /></div>
                        <label class="lp-row"><Switch v-model="rule.include_archive" /> Include the listing page</label>
                    </template>
                    <span class="lp-grow"></span>
                    <Button size="xs" variant="ghost" text="↑" :disabled="index === 0" @click="move(form.excluded_paths, index, -1)" />
                    <Button size="xs" variant="ghost" text="↓" :disabled="index === form.excluded_paths.length - 1" @click="move(form.excluded_paths, index, 1)" />
                    <Button size="xs" variant="ghost" text="Remove" @click="form.excluded_paths.splice(index, 1)" />
                </div>
                <div class="lp-row">
                    <span class="lp-muted">Then</span>
                    <div class="lp-fit"><Select v-model="rule.behavior" :options="behaviorOptions" /></div>
                    <label class="lp-row"><Switch v-model="rule.hide_switcher" /> Hide the language switcher</label>
                </div>
                <div class="lp-row">
                    <span class="lp-muted">In</span>
                    <label v-for="code in form.enabled" :key="code" class="lp-lang">
                        <input type="checkbox" :checked="rule.languages.includes(code)" @change="toggleRuleLanguage(rule, code)" /> {{ catalogLabel(code) }}
                    </label>
                    <span class="lp-muted">{{ rule.languages.length ? '' : '(none ticked means every language)' }}</span>
                </div>
            </div>

            <div><Button text="Add a rule" icon="add" @click="addRule" /></div>
        </div>

        <!-- Switcher -->
        <div v-show="tab === 'switcher'" class="lp-grid lp-grid-2">
            <div class="lp-stack">
                <Panel heading="Appearance" subheading="Used wherever a switcher is placed, unless its tag says otherwise">
<div class="lp-body">
                    <div class="lp-stack">
                        <Field label="Layout"><div class="lp-fit"><Select v-model="form.switcher_layout" :options="choices('switcher_layout')" /></div></Field>
                        <Field label="Language names"><div class="lp-fit"><Select v-model="form.switcher_labels" :options="choices('switcher_labels')" /></div></Field>
                        <Field label="Flags"><div class="lp-fit"><Select v-model="form.switcher_flags" :options="choices('switcher_flags')" /></div></Field>
                        <Field label="Flag shape"><div class="lp-fit"><Select v-model="form.switcher_flag_shape" :options="choices('switcher_flag_shape')" /></div></Field>
                    </div>
                </div>
</Panel>

                <Panel heading="Corner switcher" subheading="For sites that do not place one in a template">
<div class="lp-body">
                    <div class="lp-stack">
                        <Field inline label="Show it on every page"><Switch v-model="form.switcher_floating" /></Field>
                        <template v-if="form.switcher_floating">
                            <Field label="Corner"><div class="lp-fit"><Select v-model="form.switcher_floating_position" :options="positionOptions" /></div></Field>
                            <Field label="Layout"><div class="lp-fit"><Select v-model="form.switcher_floating_layout" :options="floatingLayoutOptions" /></div></Field>
                            <Field label="Distance from the edges (px)"><input class="lp-input" type="number" min="0" max="200" v-model.number="form.switcher_floating_offset" /></Field>
                            <Field inline label="Show it on phones"><Switch v-model="form.switcher_floating_on_mobile" /></Field>
                            <Field inline label="Step aside when the page has its own switcher"><Switch v-model="form.switcher_floating_only_when_alone" /></Field>
                        </template>
                    </div>
                </div>
</Panel>
            </div>

            <Panel heading="Preview" subheading="Updates as you change the options">
<div class="lp-body">
                <iframe class="lp-preview" title="Switcher preview" :srcdoc="previewHtml" sandbox="" />
                <p class="lp-muted">In a template use <code v-text="antlersTag"></code> in Antlers or <code>&lt;x-translator-switcher /&gt;</code> in Blade.</p>
            </div>
</Panel>
        </div>
    </div>
</template>
