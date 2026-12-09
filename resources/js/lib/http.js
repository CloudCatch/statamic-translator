// Statamic's own axios: it carries the CSRF token and turns errors into toasts.
const client = () => window.Statamic.$app.config.globalProperties.$axios;

export const get = (url, params = {}) => client().get(url, { params }).then((response) => response.data);
export const post = (url, data = {}, config = {}) => client().post(url, data, config).then((response) => response.data);
export const put = (url, data = {}) => client().put(url, data).then((response) => response.data);
export const patch = (url, data = {}) => client().patch(url, data).then((response) => response.data);
export const del = (url) => client().delete(url).then((response) => response.data);

export const success = (message) => window.Statamic.$toast.success(message);
export const error = (message) => window.Statamic.$toast.error(message);
export const info = (message) => window.Statamic.$toast.info(message);

export function debounce(fn, wait = 300) {
    let timer;

    return (...args) => {
        clearTimeout(timer);
        timer = setTimeout(() => fn(...args), wait);
    };
}

export function bytes(value) {
    if (value < 1024) return `${value} B`;
    if (value < 1024 * 1024) return `${(value / 1024).toFixed(0)} KB`;

    return `${(value / 1024 / 1024).toFixed(1)} MB`;
}

export function number(value) {
    return new Intl.NumberFormat().format(value ?? 0);
}

export function ago(timestamp) {
    if (!timestamp) return '';

    const date = new Date(timestamp.replace(' ', 'T') + (timestamp.endsWith('Z') ? '' : 'Z'));
    const seconds = Math.round((Date.now() - date.getTime()) / 1000);

    if (Number.isNaN(seconds)) return timestamp;
    if (seconds < 60) return 'just now';
    if (seconds < 3600) return `${Math.floor(seconds / 60)} min ago`;
    if (seconds < 86400) return `${Math.floor(seconds / 3600)} h ago`;
    if (seconds < 86400 * 30) return `${Math.floor(seconds / 86400)} d ago`;

    return date.toLocaleDateString();
}
