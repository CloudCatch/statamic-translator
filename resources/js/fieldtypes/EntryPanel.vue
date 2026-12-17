<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { Fieldtype } from '@statamic/cms';
import { Badge, Button, Select } from '@statamic/cms/ui';
import { error, get, post, put, success } from '../lib/http.js';

const emit = defineEmits(Fieldtype.emits);
const props = defineProps(Fieldtype.props);
const { expose } = Fieldtype.use(emit, props);
defineExpose(expose);

const autoTag = '{{ translator:auto }}';
const state = ref(null);
const busy = ref('');

const modeOptions = (language) => [
    { label: 'Automatic (whole page)', value: 'auto' },
    { label: 'Not translated (original text)', value: 'source' },
    { label: 'Hidden in this language (404)', value: 'disabled' },
    { label: 'Written by hand (fields only)', value: 'custom', disabled: !language.canHandwrite },
];

const url = computed(() => props.meta?.url || null);
const current = computed(() => state.value?.languages.find((l) => l.code === state.value.current));
const provider = computed(() => state.value?.provider || null);
const liveNow = computed(() => current.value?.mode === 'custom' && !!current.value?.localization?.published);
const statusLine = computed(() => {
    if (!current.value) return '';
    if (liveNow.value) return 'Visitors read this version.';
    if (current.value.mode === 'custom') return 'Chosen for visitors, but still a draft. Publish it to make it live.';

    return 'Visitors read the automatic translation of the whole page, not this version.';
});

// What a language's mode means, in plain words. Written by hand is the one that surprises people.
const explain = (language) => ({
    auto: `The whole page is translated automatically, template text included.`,
    source: `Visitors see the original ${state.value.source} text.`,
    disabled: 'This page does not exist in this language.',
    custom: `Visitors read the ${language.name} version you write. Only this entry's fields are in ${language.name}: text written in the template, such as headings, buttons and menus, stays in ${state.value.source} unless the template marks it for automatic translation.`,
}[language.mode] || '');

const load = async () => {
    const requested = url.value;

    if (!requested) {
        state.value = null;
        return;
    }

    try {
        const loaded = await get(requested);

        // Switching to another language swaps the entry under this panel while it stays mounted, and
        // a slow answer for the one just left must not land on top of the one now shown.
        if (requested === url.value) state.value = loaded;
    } catch (e) {
        if (requested === url.value) state.value = null;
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

// Someone who may edit but not publish can still choose this version; it stays a draft until a publisher goes live.
const useThisVersion = () => setMode(current.value, 'custom', !!state.value.canPublish);

onMounted(load);
watch(url, () => {
    state.value = null;
    load();
});
</script>

<template>
    <div class="translator-panel">
        <p v-if="!url" class="translator-panel__hint">Save the page first, then choose how each language handles it.</p>

        <template v-else-if="state">
            <!-- A version in another language -->
            <template v-if="!state.isRoot && current">
                <div class="translator-panel__status">
                    <div class="translator-panel__title">
                        <span>{{ current.name }}</span>
                        <Badge v-if="liveNow" color="green" text="Live" size="sm" />
                        <Badge v-else-if="!current.localization?.published" color="amber" text="Draft" size="sm" />
                        <Badge v-else color="default" text="Not in use" size="sm" />
                    </div>
                    <p class="translator-panel__hint">{{ statusLine }}</p>
                    <p v-if="liveNow" class="translator-panel__note">
                        Only this entry's fields are in {{ current.name }}. Text written in the template (headings, buttons, menus) stays in {{ state.source }} unless the template marks it with {{ autoTag }}. Or switch back to automatic translation to translate the whole page.
                    </p>
                </div>

                <div class="translator-panel__actions">
                    <Button
                        v-if="provider"
                        class="translator-panel__button"
                        :text="busy === 'translate' ? 'Translating…' : `Translate from ${state.source}`"
                        :disabled="!!busy"
                        @click="translate"
                    />
                    <p v-if="provider" class="translator-panel__hint">Uses {{ provider }}. Replaces the text in this version; edit any of it afterwards.</p>
                    <p v-else class="translator-panel__hint">Connect a translation provider in your environment to translate this version in one step.</p>
                </div>

                <div class="translator-panel__actions translator-panel__actions--divided">
                    <Button
                        v-if="!liveNow"
                        class="translator-panel__button"
                        variant="primary"
                        text="Use this version"
                        :disabled="!!busy"
                        @click="useThisVersion"
                    />
                    <Button
                        v-else
                        class="translator-panel__button"
                        variant="ghost"
                        text="Switch back to automatic translation"
                        :disabled="!!busy"
                        @click="setMode(current, 'auto')"
                    />
                    <p v-if="!liveNow && state.canPublish" class="translator-panel__hint">Publishes it and shows it to visitors instead of the automatic translation.</p>
                    <p v-else-if="!liveNow" class="translator-panel__hint">Chooses it for visitors. It stays a draft until someone who may publish it makes it live.</p>
                </div>
            </template>

            <p v-else-if="!state.isRoot" class="translator-panel__hint">This site is not one of the languages Statamic Translator translates into.</p>

            <!-- The original: how each language treats this page -->
            <template v-else>
                <div v-for="language in state.languages" :key="language.code" class="translator-panel__language">
                    <div class="translator-panel__title">
                        <span>{{ language.name }}</span>
                    </div>

                    <Select
                        class="translator-panel__select"
                        :model-value="language.mode"
                        :options="modeOptions(language)"
                        :disabled="busy === 'mode-' + language.code"
                        @update:model-value="(mode) => setMode(language, mode)"
                    />

                    <p class="translator-panel__hint">{{ explain(language) }}</p>

                    <template v-if="language.canHandwrite">
                        <div v-if="language.localization" class="translator-panel__link">
                            <a :href="language.localization.editUrl">Edit the {{ language.name }} version</a>
                            <Badge v-if="!language.localization.published" color="amber" text="Draft" size="sm" />
                        </div>
                        <Button
                            v-else
                            class="translator-panel__button"
                            :text="busy === 'copy-' + language.code ? 'Copying…' : `Start a ${language.name} version`"
                            :disabled="!!busy"
                            @click="copy(language)"
                        />
                    </template>
                </div>

                <p v-if="!state.multisite" class="translator-panel__hint">
                    To write a language by hand, add a site for it (Statamic Pro, multisite).
                </p>
                <p v-else-if="state.languages.some((l) => !l.canHandwrite)" class="translator-panel__hint">
                    Languages without a site can only be translated automatically.
                </p>
            </template>
        </template>
    </div>
</template>
