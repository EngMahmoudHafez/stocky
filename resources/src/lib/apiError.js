import { i18n } from '../i18n';

/**
 * Turns a rejected lib/http.js call into the message the user should see.
 *
 * http.js throws Error objects carrying `status` and the parsed JSON body in
 * `data`. Preference order:
 *   1. Laravel validation errors (422 `errors` bag) — the server already
 *      translates these to the user's locale, so they read as real Arabic.
 *   2. A `message` / `error` string the controller wrote on purpose
 *      (any 4xx), unless it is one of Laravel's generic English defaults.
 *   3. A translated hint for the status itself (no permission, not found,
 *      server error, no connection).
 *   4. The translated fallback key (InvalidData by default).
 *
 * 5xx bodies are never shown verbatim: in debug mode they can carry SQL or
 * stack details that mean nothing to a cashier.
 */

// Laravel/Symfony defaults that are English-only and say nothing specific.
const GENERIC = new Set([
    'The given data was invalid.',
    'Unauthenticated.',
    'This action is unauthorized.',
    'Unauthorized.',
    'Forbidden',
    'Not Found',
    'Server Error',
    'Too Many Attempts.',
    'Method Not Allowed',
    'Page Expired',
]);

const t = (key) => i18n.global.t(key);

function isSpecific(text) {
    return typeof text === 'string' && text.trim() !== '' && !GENERIC.has(text.trim())
        && !/^No query results for model/.test(text);
}

function firstValidationError(errors) {
    if (!errors || typeof errors !== 'object') return '';
    for (const value of Object.values(errors)) {
        const first = Array.isArray(value) ? value[0] : value;
        if (typeof first === 'string' && first.trim()) return first;
    }
    return '';
}

export function apiError(e, fallbackKey = 'InvalidData') {
    const status = Number(e?.status) || 0;
    const data = e?.data;

    const validation = firstValidationError(data?.errors);
    if (validation) return validation;

    if (status >= 400 && status < 500 && data && typeof data === 'object') {
        if (isSpecific(data.message)) return data.message;
        if (isSpecific(data.error)) return data.error;
    }

    if (status === 403) return t('Error_No_Permission');
    if (status === 404) return t('Error_Not_Found');
    if (status === 429) return t('Error_Too_Many_Attempts');
    if (status >= 500) return t('Error_Server');
    // fetch() (TypeError) and lib/upload.js reject this way when the request never reached the server.
    if (!status && /failed to fetch|networkerror|network error|load failed/i.test(e?.message || '')) return t('Error_Network');

    return t(fallbackKey);
}

export default apiError;
