/** Keep Laravel field errors visible without depending on an Axios response. */
export function productFormErrors(error, fallback) {
    const body = error?.response?.data;
    const fields = {};
    if (body?.errors && typeof body.errors === 'object' && !Array.isArray(body.errors)) {
        for (const [field, value] of Object.entries(body.errors)) {
            const messages = (Array.isArray(value) ? value : [value])
                .filter(message => typeof message === 'string' && message.trim() !== '');
            if (messages.length) fields[field] = messages;
        }
    }
    const message = typeof body?.message === 'string' && body.message.trim() ? body.message : fallback;
    return { fields, message };
}
