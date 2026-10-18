// Values such as an email address or a product name may contain &, + or #.
// Encoding each key/value keeps those characters inside their own parameter.
export default function requestQuery(requests) {
    const params = Object.entries(requests || {})
        .filter(([, value]) => value !== "" && value !== null && value !== undefined)
        .map(([key, value]) => `${encodeURIComponent(key)}=${encodeURIComponent(value)}`);

    return params.length ? `?${params.join("&")}` : "";
}
