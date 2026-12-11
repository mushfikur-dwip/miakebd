import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs/promises';
import { loadVueComponent } from './helpers/loadVueComponent.js';

const component = (path) => loadVueComponent(new URL('../../resources/js/components/' + path, import.meta.url));

test('the placeholder hint offers {link} only on messages sent once the order is delivered', async () => {
    const alerts = await component('admin/settings/NotificationAlert/NotificationAlertComponent.vue');

    for (const key of ['order_delivered_message', 'review_reminder_message']) {
        assert.equal(alerts.methods.placeholders(key), 'link', key);
    }
    for (const key of ['order_pending_message', 'order_confirmation_message', 'order_on_the_way_message',
        'order_canceled_message', 'order_rejected_message']) {
        assert.equal(alerts.methods.placeholders(key), 'basic', key);
    }
    for (const key of ['pos_customer_message', 'admin_and_manager_new_order_message']) {
        assert.equal(alerts.methods.placeholders(key), false, key);
    }
    // The till's own message has its own list, with the receipt link (posReceiptLink.test.js).
    assert.equal(alerts.methods.placeholders('pos_order_message'), 'receipt');
});

// The incomplete-order reminder (2026-12-12) is a text message and nothing
// else: it is left off the mail and push tabs like the till's two messages,
// and its hint names the three things the text can carry.
test('the incomplete-order reminder is SMS only, with its own hint', async () => {
    const alerts = await component('admin/settings/NotificationAlert/NotificationAlertComponent.vue');

    assert.equal(alerts.methods.placeholders('incomplete_order_reminder_message'), 'basket');

    for (const key of ['incomplete_order_reminder_message', 'pos_order_message', 'pos_customer_message']) {
        assert.equal(alerts.methods.smsOnly(key), true, key);
    }
    for (const key of ['order_pending_message', 'order_delivered_message', 'review_reminder_message', 'admin_and_manager_new_order_message']) {
        assert.equal(alerts.methods.smsOnly(key), false, key);
    }

    const source = await fs.readFile(new URL('../../resources/js/components/admin/settings/NotificationAlert/NotificationAlertComponent.vue', import.meta.url), 'utf8');

    assert.equal((source.match(/in notificationAlerts\.filter\(alert => !smsOnly\(alert\.language\)\)"/g) || []).length, 2, 'the mail and push tabs both leave SMS-only messages off');
    assert.equal((source.match(/v-for="notification in notificationAlerts" :key/g) || []).length, 1, 'the SMS tab lists every message');

    const hint = source.match(/<p v-else-if="placeholders\(notification\.language\) === 'basket'"[^>]*>([^\n]*)<\/p>/);
    assert.ok(hint, 'the SMS tab has a hint for the reminder');
    assert.match(hint[1], /\{link\}, \{name\}, \{total\}/);
    assert.match(hint[1], /\$t\('label\.lead_sms_link_hint'\)/);
    // It has to come before the catch-all hint, which would otherwise answer for it.
    assert.ok(source.indexOf("=== 'basket'\"") < source.indexOf('<p v-else-if="placeholders(notification.language)" class'), 'the reminder hint is tested before the general one');
});
