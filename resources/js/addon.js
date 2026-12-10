import '../css/addon.css';
import TranslationsIndex from './pages/Translations/Index.vue';
import UrlsIndex from './pages/Urls/Index.vue';
import SettingsIndex from './pages/Settings/Index.vue';
import ToolsIndex from './pages/Tools/Index.vue';
import EntryPanel from './fieldtypes/EntryPanel.vue';

Statamic.booting(() => {
    Statamic.$components.register('translator-fieldtype', EntryPanel);
    Statamic.$inertia.register('translator::Translations/Index', TranslationsIndex);
    Statamic.$inertia.register('translator::Urls/Index', UrlsIndex);
    Statamic.$inertia.register('translator::Settings/Index', SettingsIndex);
    Statamic.$inertia.register('translator::Tools/Index', ToolsIndex);
});
