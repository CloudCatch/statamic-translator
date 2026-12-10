<script setup>
import ProviderAlerts from '../../lib/ProviderAlerts.vue';
import ChoiceSelect from '../../lib/ChoiceSelect.vue';
import { computed, reactive, ref } from 'vue';
import { Head } from '@statamic/cms/inertia';
import { Alert, Badge, Button, Header, Panel, Select, Switch } from '@statamic/cms/ui';
import { bytes, error, number, post, success } from '../../lib/http.js';

const props = defineProps({
    providerAlerts: { type: Array, default: () => [] },
    spend: { type: Object, required: true },
    usage: { type: Array, default: () => [] },
    providers: { type: Array, default: () => [] },
    memory: { type: Object, required: true },
    locales: { type: Array, default: () => [] },
    formats: { type: Array, default: () => [] },
    limits: { type: Object, required: true },
    urls: { type: Object, required: true },
});

const providers = ref(props.providers);
const tests = reactive({});
const testLocale = ref(props.locales[0]?.code ?? '');
const exportOptions = reactive({ format: 'jsonl', locale: '', status: '', human: false });
const importOptions = reactive({ strategy: 'fill', dryRun: true });
const importFile = ref(null);
const importing = ref(false);
const importResult = ref(null);
const doctor = ref(null);
const working = ref('');

const meterClass = computed(() => (props.spend.exhausted ? 'lp-over' : props.spend.warning ? 'lp-warn' : ''));
const reasonText = computed(() => ({
    non_production: 'Paused: this is not a production environment. Providers are only called in production unless you allow it under Settings.',
    budget_reached: 'Paused: the monthly character ceiling has been reached. Stored translations are still served.',
})[props.spend.reason] ?? '');

const localeOptions = computed(() => [{ label: 'All languages', value: '' }, ...props.locales.map((l) => ({ label: l.name, value: l.code }))]);
const testLocaleOptions = computed(() => props.locales.map((l) => ({ label: l.name, value: l.code })));
const formatOptions = computed(() => props.formats.map((f) => ({ label: { jsonl: 'JSONL (lossless)', csv: 'CSV (spreadsheets, Weglot)', xliff: 'XLIFF (translation tools)' }[f] || f, value: f })));
const statusOptions = [
    { label: 'Any status', value: '' },
    { label: 'Translated', value: 'translated' },
    { label: 'Written by a person', value: 'manual' },
    { label: 'Stale', value: 'stale' },
    { label: 'Failed', value: 'failed' },
];

const exportHref = computed(() => {
    const params = new URLSearchParams({ format: exportOptions.format, locale: exportOptions.locale, status: exportOptions.status });
    if (exportOptions.human) params.set('human', '1');

    return `${props.urls.export}?${params}`;
});

function until(timestamp) {
    if (!timestamp) return '';

    const minutes = Math.max(1, Math.round((timestamp * 1000 - Date.now()) / 60000));

    return minutes > 90 ? `about ${Math.round(minutes / 60)} h` : `${minutes} min`;
}

async function test(provider) {
    tests[provider.id] = { running: true };

    try {
        tests[provider.id] = await post(props.urls.testProvider, { provider: provider.id, locale: testLocale.value });
    } catch (e) {
        tests[provider.id] = { ok: false, error: 'The request failed.' };
    }
}

async function resume(provider) {
    const result = await post(props.urls.closeCircuit, { provider: provider.id });
    providers.value = result.providers;
    success(`${provider.name} will be tried again`);
}

async function runImport() {
    if (!importFile.value) return error('Choose a file first.');

    importing.value = true;
    importResult.value = null;

    const form = new FormData();
    form.append('file', importFile.value);
    form.append('strategy', importOptions.strategy);
    form.append('dry_run', importOptions.dryRun ? '1' : '0');

    try {
        importResult.value = await post(props.urls.import, form, { headers: { 'Content-Type': 'multipart/form-data' } });
        success(importResult.value.dryRun ? 'Checked. Nothing was written.' : 'Imported');
    } finally {
        importing.value = false;
    }
}

async function runDoctor(fix) {
    working.value = fix ? 'fix' : 'inspect';

    try {
        doctor.value = await post(props.urls.doctor, { fix });
    } finally {
        working.value = '';
    }
}

async function flush() {
    working.value = 'flush';

    try {
        await post(props.urls.flushCache);
        success('Cache cleared. Translations are read from the database again.');
    } finally {
        working.value = '';
    }
}
</script>

<template>
    <Head title="Tools" />

    <div class="lp-page">
        <Header title="Tools" icon="cog" />
        <ProviderAlerts :alerts="providerAlerts" />

        <Panel heading="This month's spend" subheading="What has been sent to translation providers">
<div class="lp-body">
            <div class="lp-stack">
                <Alert v-if="reasonText" variant="warning" :text="reasonText" />
                <div class="lp-row">
                    <strong>{{ number(spend.used) }}</strong> characters
                    <span v-if="spend.limit" class="lp-muted">of {{ number(spend.limit) }} ({{ spend.percent }}%)</span>
                    <span v-else class="lp-muted">no ceiling set</span>
                </div>
                <div v-if="spend.limit" class="lp-meter" :class="meterClass"><span :style="{ width: Math.min(100, spend.percent) + '%' }"></span></div>
                <p v-if="spend.warning" class="lp-muted">Over 80% of the ceiling. Providers pause at 100%; stored translations keep being served.</p>
            </div>
        </div>
</Panel>

        <Panel heading="Providers" subheading="API keys are read from the environment, never stored in the control panel">
<div class="lp-body">
            <div class="lp-stack">
                <div class="lp-row">
                    <span class="lp-muted">Test language:</span>
                    <div class="lp-narrow"><Select v-model="testLocale" :options="testLocaleOptions" /></div>
                </div>
                <div v-for="p in providers" :key="p.id" class="lp-rule">
                    <div class="lp-rule-head">
                        <strong>{{ p.name }}</strong>
                        <Badge :color="p.connected ? 'green' : 'default'" :text="p.connected ? 'connected' : 'no key'" />
                        <Badge v-if="p.paused" color="amber" :text="`paused: ${p.paused.reason} (${until(p.paused.until)} left)`" />
                        <span class="lp-grow"></span>
                        <Button v-if="p.paused" size="sm" text="Try again now" @click="resume(p)" />
                        <Button size="sm" text="Test" :disabled="!p.connected || !testLocale" :loading="tests[p.id]?.running" @click="test(p)" />
                    </div>
                    <div v-if="tests[p.id] && !tests[p.id].running" class="lp-muted">
                        <template v-if="tests[p.id].ok">Hello, world. → <strong>{{ tests[p.id].text }}</strong> ({{ tests[p.id].ms }} ms)</template>
                        <template v-else>{{ tests[p.id].error }}</template>
                    </div>
                </div>
                <p v-if="!providers.length" class="lp-muted">No providers are installed.</p>
            </div>
        </div>
</Panel>

        <Panel heading="Usage by month">
<div class="lp-body">
            <div v-if="usage.length" class="lp-table-wrap">
                <table class="lp-table">
                    <thead><tr><th>Month</th><th>Characters</th><th>Strings</th><th>Requests</th><th>Providers</th></tr></thead>
                    <tbody>
                        <tr v-for="m in usage" :key="m.month">
                            <td>{{ m.month }}</td>
                            <td>{{ number(m.characters) }}</td>
                            <td>{{ number(m.segments) }}</td>
                            <td>{{ number(m.requests) }}</td>
                            <td class="lp-muted"><span v-for="(t, id) in m.providers" :key="id">{{ id }} {{ number(t.characters) }} · </span></td>
                        </tr>
                    </tbody>
                </table>
            </div>
            <div v-else class="lp-empty">No provider has been used yet.</div>
        </div>
</Panel>

        <Panel heading="Export" :subheading="`${number(memory.translations)} translations over ${number(memory.segments)} source sentences`">
<div class="lp-body">
            <div class="lp-stack">
                <div class="lp-toolbar">
                    <div class="lp-fit"><Select v-model="exportOptions.format" :options="formatOptions" /></div>
                    <div class="lp-fit"><ChoiceSelect v-model="exportOptions.locale" :options="localeOptions" /></div>
                    <div class="lp-fit"><ChoiceSelect v-model="exportOptions.status" :options="statusOptions" /></div>
                    <label class="lp-row"><Switch v-model="exportOptions.human" /> Only what a person has touched</label>
                </div>
                <div><Button variant="primary" icon="download" text="Download" :href="exportHref" /></div>
                <p class="lp-muted">Your memory is yours. JSONL round-trips everything; CSV opens in a spreadsheet; XLIFF goes to translation agencies and tools.</p>
            </div>
        </div>
</Panel>

        <Panel heading="Import" :subheading="`CSV, JSONL or XLIFF, up to ${bytes(limits.importBytes)}. Weglot exports are understood.`">
<div class="lp-body">
            <div class="lp-stack">
                <input type="file" accept=".csv,.jsonl,.ndjson,.xlf,.xliff" @change="importFile = $event.target.files[0] || null" />
                <div class="lp-toolbar">
                    <div class="lp-fit"><Select v-model="importOptions.strategy" :options="[{ label: 'Fill gaps, keep what people wrote', value: 'fill' }, { label: 'Overwrite everything the file has', value: 'overwrite' }]" /></div>
                    <label class="lp-row"><Switch v-model="importOptions.dryRun" /> Check only, write nothing</label>
                    <Button variant="primary" :text="importOptions.dryRun ? 'Check file' : 'Import'" :loading="importing" @click="runImport" />
                </div>
                <div v-if="importResult" class="lp-pre">
                    {{ importResult.dryRun ? 'Would import' : 'Imported' }} ({{ importResult.format }}):
                    created {{ importResult.report.created }}, updated {{ importResult.report.updated }},
                    skipped (written by a person) {{ importResult.report.skipped_protected }},
                    re-keyed {{ importResult.report.rehashed }}, rejected {{ importResult.report.invalid }}
                    <template v-if="importResult.report.messages?.length">

{{ importResult.report.messages.slice(0, 10).join('\n') }}</template>
                </div>
            </div>
        </div>
</Panel>

        <Panel heading="Maintenance">
<div class="lp-body">
            <div class="lp-stack">
                <div class="lp-row">
                    <Button text="Inspect memory" :loading="working === 'inspect'" @click="runDoctor(false)" />
                    <Button text="Repair what is found" :loading="working === 'fix'" @click="runDoctor(true)" />
                    <Button text="Clear translation cache" :loading="working === 'flush'" @click="flush" />
                </div>
                <div v-if="doctor" class="lp-pre">{{ doctor.fixed ? 'Repaired' : 'Found' }}: {{ JSON.stringify(doctor.report, null, 2) }}</div>
                <p class="lp-muted">Inspect checks that every stored sentence is filed under the identity its text now has. Clearing the cache only makes the next views read from the database.</p>
            </div>
        </div>
</Panel>
    </div>
</template>
