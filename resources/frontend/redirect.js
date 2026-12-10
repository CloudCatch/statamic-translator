(function () {
    var cfg = window.translatorLocale || {};
    var urls = cfg.urls || {};
    function readCookie() {
        var name = cfg.cookie + '=';
        var parts = document.cookie ? document.cookie.split('; ') : [];
        for (var i = 0; i < parts.length; i++) {
            if (parts[i].indexOf(name) === 0) {
                return decodeURIComponent(parts[i].substring(name.length));
            }
        }
        return '';
    }
    function writeCookie(value) {
        document.cookie = cfg.cookie + '=' + encodeURIComponent(value)
            + '; Max-Age=' + cfg.maxAge
            + '; Path=' + (cfg.path || '/')
            + (cfg.domain ? '; Domain=' + cfg.domain : '')
            + (cfg.secure ? '; Secure' : '');
    }
    function normalize(tag) {
        return String(tag || '').toLowerCase().replace(/_/g, '-');
    }
    function match(tag) {
        var normalized = normalize(tag);
        var primary = normalized.split('-')[0];
        var locales = [cfg.source].concat(cfg.enabled || []);
        var i;
        var compare;
        for (i = 0; i < locales.length; i++) {
            compare = normalize(locales[i]);
            if (compare === normalized) {
                return locales[i];
            }
        }
        for (i = 0; i < locales.length; i++) {
            compare = normalize(locales[i]);
            if (compare.split('-')[0] === primary && primary) {
                return locales[i];
            }
        }
        return '';
    }
    function isBot() {
        var agent = (navigator.userAgent || '').toLowerCase();
        var bots = cfg.bots || [];
        if (!agent) {
            return true;
        }
        for (var i = 0; i < bots.length; i++) {
            if (agent.indexOf(bots[i]) !== -1) {
                return true;
            }
        }
        return false;
    }
    if (cfg.locale) {
        if (readCookie() !== cfg.locale) {
            writeCookie(cfg.locale);
        }
        return;
    }
    if (!cfg.redirect || isBot()) {
        return;
    }
    var choice = readCookie();
    if (choice) {
        if (urls[choice] && urls[choice] !== window.location.href) {
            window.location.replace(urls[choice]);
        }
        return;
    }
    var languages = navigator.languages || [navigator.language || ''];
    for (var j = 0; j < languages.length; j++) {
        choice = match(languages[j]);
        if (choice && choice !== cfg.source && urls[choice]) {
            window.location.replace(urls[choice]);
            return;
        }
    }
})();
