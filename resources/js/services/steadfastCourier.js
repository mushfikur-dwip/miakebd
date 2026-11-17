// What the Online Orders list and the order page show about Steadfast, in
// words a new member of staff understands: where the parcel is now, and
// whether the customer usually takes their parcels. Pure functions, so
// tests/js/steadfastCourier.test.js and onlineOrderActions.test.js hold them.

// Steadfast's delivery statuses (status_by_cid, webhook). Each has a label
// `courier.ds_<status>` in every language; anything new Steadfast adds later
// is shown in its own words (humanize).
export const DELIVERY_STATUSES = [
    'in_review',
    'pending',
    'hold',
    'delivered_approval_pending',
    'partial_delivered_approval_pending',
    'cancelled_approval_pending',
    'unknown_approval_pending',
    'delivered',
    'partial_delivered',
    'cancelled',
    'exceptional',
    'unknown',
];

// Final at Steadfast: the parcel will not move again.
export const FINAL_STATUSES = ['delivered', 'partial_delivered', 'cancelled'];

// The label key for a status, or null for one this screen does not know.
// An empty status (booked, not read yet) has its own label.
export function deliveryStatusKey(status) {
    if (!status) {
        return 'courier.ds_booked';
    }
    return DELIVERY_STATUSES.includes(status) ? 'courier.ds_' + status : null;
}

// "partial_delivered" -> "Partial delivered".
export function humanize(status) {
    const words = String(status || '').replace(/_+/g, ' ').trim();
    return words ? words.charAt(0).toUpperCase() + words.slice(1) : '';
}

// The colour family of a delivery status: green (done), cyan (moving),
// blue (booked), amber (needs a look), red (not delivered / a problem).
export function deliveryTone(status) {
    if (status === 'delivered' || status === 'delivered_approval_pending') return 'green';
    if (status === 'pending') return 'cyan';
    if (!status || status === 'in_review') return 'blue';
    if (status === 'cancelled' || status === 'cancelled_approval_pending' || status === 'exceptional') return 'red';
    return 'amber';
}

export function deliveryIcon(status) {
    return {
        in_review: 'fa-box',
        pending: 'fa-truck-fast',
        hold: 'fa-pause',
        delivered_approval_pending: 'fa-hourglass-half',
        partial_delivered_approval_pending: 'fa-hourglass-half',
        cancelled_approval_pending: 'fa-hourglass-half',
        unknown_approval_pending: 'fa-hourglass-half',
        delivered: 'fa-circle-check',
        partial_delivered: 'fa-circle-check',
        cancelled: 'fa-rotate-left',
        exceptional: 'fa-triangle-exclamation',
        unknown: 'fa-circle-question',
    }[status] || (status ? 'fa-circle-question' : 'fa-box');
}

export const TONE_CLASSES = {
    green: 'bg-green-100 text-green-700',
    cyan: 'bg-cyan-100 text-cyan-700',
    blue: 'bg-blue-100 text-blue-700',
    amber: 'bg-amber-100 text-amber-800',
    red: 'bg-red-100 text-red-700',
    gray: 'bg-gray-100 text-gray-600',
};

// How the customer's Steadfast record reads:
// 'good'    - 80% or more of their finished parcels delivered,
// 'watch'   - 50% to under 80%,
// 'risky'   - under 50%,
// 'new'     - Steadfast never carried a parcel for this number,
// 'waiting' - they have parcels, but none has finished yet (NOT a clean record).
export function fraudLevel(fraud) {
    if (!fraud) {
        return null;
    }
    const ratio = fraud.success_ratio;
    if (ratio !== null && ratio !== undefined && !Number.isNaN(Number(ratio))) {
        if (Number(ratio) >= 80) return 'good';
        return Number(ratio) >= 50 ? 'watch' : 'risky';
    }
    if (fraud.volume_band === 'none' || fraud.total === 0) {
        return 'new';
    }
    return 'waiting';
}

export function fraudTone(level) {
    return { good: 'green', watch: 'amber', risky: 'red', new: 'blue' }[level] || 'gray';
}

export function fraudIcon(level) {
    return { good: 'fa-user-check', watch: 'fa-user-clock', risky: 'fa-user-xmark', new: 'fa-user-plus' }[level] || 'fa-user';
}

// Whole percent, never above 100 or below 0; null when there is none.
export function fraudPercent(fraud) {
    if (!fraud || fraud.success_ratio === null || fraud.success_ratio === undefined) {
        return null;
    }
    return Math.max(0, Math.min(100, Math.round(Number(fraud.success_ratio))));
}

// True when Steadfast gave counts (delivered / cancelled), not only a ratio.
export function hasCounts(fraud) {
    return !!fraud && Number.isInteger(fraud.delivered) && Number.isInteger(fraud.cancelled)
        && (fraud.delivered + fraud.cancelled) > 0;
}

// The label key of Steadfast's volume band, or null.
export function volumeKey(band) {
    return ['low', 'medium', 'high', 'very_high'].includes(band) ? 'courier.volume_' + band : null;
}

// How long ago an ISO time was, as [label key, values]; null without a time.
export function timeAgo(iso, now = Date.now()) {
    const then = Date.parse(iso || '');
    if (Number.isNaN(then)) {
        return null;
    }
    const minutes = Math.max(0, Math.floor((now - then) / 60000));
    if (minutes < 1) return ['courier.ago_now', {}];
    if (minutes < 60) return ['courier.ago_minutes', { n: minutes }];
    const hours = Math.floor(minutes / 60);
    if (hours < 24) return ['courier.ago_hours', { n: hours }];
    return ['courier.ago_days', { n: Math.floor(hours / 24) }];
}

// The list rows whose parcel can still move: their status is read again.
export function movingRowIds(orders) {
    return (orders || [])
        .filter(order => {
            const parcel = order && order.courier && order.courier.parcel;
            return parcel && ['booked', 'exists'].includes(parcel.status) && !FINAL_STATUSES.includes(parcel.delivery_status);
        })
        .map(order => order.id);
}
