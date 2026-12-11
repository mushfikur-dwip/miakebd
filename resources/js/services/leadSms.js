/**
 * What the Incomplete Orders page says about the automatic reminder text on a
 * lead (the `sms` block of CheckoutLeadResource): sent and when, link opened,
 * or not sent and why.
 *
 * "Sent" means the SMS company accepted it - none of the shop's gateways
 * reports delivery to the handset.
 */
export const SMS_LABELS = ['label.lead_sms_sent', 'label.lead_sms_opened', 'label.lead_sms_failed'];

export function smsBadges(sms) {
    if (!sms || !sms.state) {
        return [];
    }

    if (sms.state === 'failed') {
        // A refused text reached nobody, so nobody opened its link.
        return [{ key: 'label.lead_sms_failed', tone: 'bad', at: sms.at || null, detail: sms.failure || '' }];
    }

    const badges = [{ key: 'label.lead_sms_sent', tone: 'info', at: sms.at || null, detail: null }];

    if (sms.opened_at) {
        badges.push({ key: 'label.lead_sms_opened', tone: 'good', at: sms.opened_at, detail: null });
    }

    return badges;
}

/**
 * "3:05 PM" for today, "10 Dec, 3:05 PM" for another day - on the clock of
 * whoever is looking (the shop's own, on the shop's machines). Western digits
 * in every language, like the rest of the admin's times. `timeZone` is for
 * tests.
 */
export function clockText(iso, now = new Date(), timeZone = undefined) {
    const at = iso ? new Date(iso) : null;

    if (!at || Number.isNaN(at.getTime())) {
        return '';
    }

    const day = (date) => date.toLocaleDateString('en-CA', { timeZone });
    const time = at.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', timeZone });

    if (day(at) === day(now)) {
        return time;
    }

    return at.toLocaleDateString('en-GB', { day: 'numeric', month: 'short', timeZone }) + ', ' + time;
}
