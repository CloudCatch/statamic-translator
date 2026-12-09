import '../css/addon.css';
import TranslationsIndex from './pages/Translations/Index.vue';
import UrlsIndex from './pages/Urls/Index.vue';
import SettingsIndex from './pages/Settings/Index.vue';
import ToolsIndex from './pages/Tools/Index.vue';

Statamic.booting(() => {
    Statamic.$inertia.register('localepro::Translations/Index', TranslationsIndex);
    Statamic.$inertia.register('localepro::Urls/Index', UrlsIndex);
    Statamic.$inertia.register('localepro::Settings/Index', SettingsIndex);
    Statamic.$inertia.register('localepro::Tools/Index', ToolsIndex);
});
