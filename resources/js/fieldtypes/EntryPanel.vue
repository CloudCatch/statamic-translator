<script setup>
import { computed, onMounted, ref } from 'vue';
import { Fieldtype } from '@statamic/cms';
import { Alert, Badge, Button, Select } from '@statamic/cms/ui';
import { error, get, post, put, success } from '../lib/http.js';

const emit = defineEmits(Fieldtype.emits);
const props = defineProps(Fieldtype.props);
const { expose } = Fieldtype.use(emit, props);
defineExpose(expose);

const state = ref(null);
const busy = ref('');

const modeOptions = (language) => [
    { label: 'Automatic translation', value: 'auto' },
    { label: 'Not translated (original text)', value: 'source' },
    { label: 'Hidden in this language (404)', value: 'disabled' },
    { label: 'Written by hand', value: 'custom', disabled: !language.canHandwrite },
];

const url = computed(() => props.meta?.url || null);
const current = computed(() => state.value?.languages.find((l) => l.code === state.value.current));
const provider = computed(() => state.value?.provider || null);

const load = async () => {
    if (!url.value) return;

    try {
        state.value = await get(url.value);
    } catch (e) {
        state.value = null;
    }
};

const run = async (key, fn) => {
    busy.value = key;

    try {
        return await fn();
    } catch (e) {
        error(e?.response?.data?.message || 'That did not work.');
    } finally {
        busy.value = '';
    }
};

const setMode = (language, mode, publish = false) => run('mode-' + language.code, async () => {
    state.value = await put(state.value.urls.mode, { locale: language.code, mode, publish });
    success('Saved');

    // The published switch on this screen is stale once the server has published the version.
    if (publish) window.location.reload();
});

const copy = (language) => run('copy-' + language.code, async () => {
    const result = await post(state.value.urls.copy, { locale: language.code });
    window.location.assign(result.editUrl);
});

const translate = () => {
    if (!window.confirm(`Replace the text in this version with a fresh translation of the original, using ${provider.value}? Changes on this screen that are not saved will be lost.`)) {
        return;
    }

    return run('translate', async () => {
        await post(state.value.urls.translate);
        window.location.reload();
    });
};

const useThisVersion = () => setMode(current.value, 'custom', true);

onMounted(load);
</script>

<template>
    <div class="translator-panel">
        <p v-if="!url" class="translator-panel__muted">Save the page first, then choose how each language handles it.</p>

        <template v-else-if="state">
            <!-- A version in another language: translate it from the original. -->
            <template v-if="!state.isRoot && current">
                <p class="translator-panel__lead">
                    This is the <strong>{{ current.name }}</strong> version, written by hand.
                    <Badge v-if="current.mode === 'custom' && current.localization?.published" color="green" text="Live" />
                </p>

                <Alert
                    v-if="current.mode !== 'custom'"
                    variant="warning"
                    class="translator-panel__gap"
                    text="Visitors still see the automatic translation of the original. Use this version to replace it."
                />
                <Alert
                    v-else-if="!current.localization?.published"
                    variant="warning"
                    class="translator-panel__gap"
                    text="This version is a draft, so visitors still see the automatic translation. Publish it to make it live."
                />

                <div class="translator-panel__stack">
                    <Button
                        v-if="provider"
                        :text="busy === 'translate' ? 'Translating…' : `Translate with ${provider}`"
                        :disabled="!!busy"
                        @click="translate"
                    />
                    <p v-else class="translator-panel__muted">No translation provider is connected. Add a key to your environment to translate this page in one go.</p>

                    <p v-if="provider" class="translator-panel__muted">Fills every text field from the original. Change any of it afterwards, then save.</p>

                    <Button
                        v-if="current.mode !== 'custom'"
                        variant="primary"
                        text="Use this version and publish it"
                        :disabled="!!busy"
                        @click="useThisVersion"
                    />
                    <Button
                        v-else
                        variant="ghost"
                        text="Go back to automatic translation"
                        :disabled="!!busy"
                        @click="setMode(current, 'auto')"
                    />
                </div>
            </template>

            <p v-else-if="!state.isRoot" class="translator-panel__muted">This site is not one of the languages Statamic Translator translates into.</p>

            <!-- The original: choose how each language treats this page. -->
            <template v-else>
                <div v-for="language in state.languages" :key="language.code" class="translator-panel__language">
                    <div class="translator-panel__name">{{ language.native }} <span class="translator-panel__muted">{{ language.code }}</span></div>

                    <Select
                        :model-value="language.mode"
                        :options="modeOptions(language)"
                        :disabled="busy === 'mode-' + language.code"
                        @update:model-value="(mode) => setMode(language, mode)"
                    />

                    <div v-if="language.canHandwrite" class="translator-panel__row">
                        <template v-if="language.localization">
                            <a :href="language.localization.editUrl">Edit the {{ language.native }} version</a>
                            <Badge v-if="!language.localization.published" color="amber" text="Draft" size="sm" />
                        </template>
                        <Button
                            v-else
                            size="sm"
                            :text="busy === 'copy-' + language.code ? 'Copying…' : `Copy to ${language.native}`"
                            :disabled="!!busy"
                            @click="copy(language)"
                        />
                    </div>
                    <p v-else-if="state.multisite" class="translator-panel__muted">No site holds this language yet, so it can only be translated automatically.</p>
                </div>

                <p v-if="!state.multisite" class="translator-panel__muted">
                    To write a language by hand, add a site for it (Statamic Pro, multisite) with the language's address prefix, such as /es.
                </p>
            </template>
        </template>
    </div>
</template>
