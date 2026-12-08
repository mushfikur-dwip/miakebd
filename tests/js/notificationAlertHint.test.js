import { test } from 'node:test';
import assert from 'node:assert/strict';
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
    for (const key of ['pos_order_message', 'pos_customer_message', 'admin_and_manager_new_order_message']) {
        assert.equal(alerts.methods.placeholders(key), false, key);
    }
});
