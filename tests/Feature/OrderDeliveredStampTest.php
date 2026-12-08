<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\Source;
use App\Enums\Status;
use App\Enums\SwitchBox;
use App\Models\NotificationAlert;
use App\Models\Order;
use App\Models\User;
use Database\Seeders\NotificationAlertTableSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** When an order was delivered is the clock every review reminder runs on. */
class OrderDeliveredStampTest extends TestCase
{
    use RefreshDatabase;

    private function order(int $status = OrderStatus::PENDING): Order
    {
        $user = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);

        return Order::create([
            'user_id' => $user->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 500, 'total' => 595,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 95, 'status' => $status, 'payment_status' => 5,
            'source' => Source::WEB, 'payment_method' => 2, 'active' => Ask::YES, 'order_datetime' => now(),
        ]);
    }

    public function test_an_order_is_stamped_the_first_time_it_is_saved_as_delivered(): void
    {
        Carbon::setTestNow('2026-11-01 12:00:00');
        $order = $this->order();
        $this->assertNull($order->fresh()->delivered_at);

        $order->status = OrderStatus::DELIVERED;
        $order->save();

        $this->assertSame('2026-11-01 12:00:00', $order->fresh()->delivered_at->format('Y-m-d H:i:s'));
    }

    public function test_the_stamp_is_not_moved_by_later_saves(): void
    {
        Carbon::setTestNow('2026-11-01 12:00:00');
        $order = $this->order(OrderStatus::DELIVERED);

        Carbon::setTestNow('2026-11-03 12:00:00');
        $order->status = OrderStatus::CONFIRMED;
        $order->save();
        $order->status = OrderStatus::DELIVERED;
        $order->save();

        $this->assertSame('2026-11-01 12:00:00', $order->fresh()->delivered_at->format('Y-m-d H:i:s'));
    }

    public function test_an_order_created_delivered_is_stamped_at_creation(): void
    {
        Carbon::setTestNow('2026-11-01 12:00:00');

        $this->assertSame('2026-11-01 12:00:00', $this->order(OrderStatus::DELIVERED)->fresh()->delivered_at->format('Y-m-d H:i:s'));
    }

    public function test_the_reminder_row_ships_with_sms_and_mail_on(): void
    {
        $alert = NotificationAlert::where('language', 'review_reminder_message')->first();

        $this->assertNotNull($alert, 'the row Settings > Notification Alert lists');
        $this->assertSame('Review Reminder Message', $alert->name);
        $this->assertSame((int) SwitchBox::ON, (int) $alert->sms);
        $this->assertSame((int) SwitchBox::ON, (int) $alert->mail);
        $this->assertSame((int) SwitchBox::OFF, (int) $alert->push_notification);
        $this->assertSame('Hi {name}, how are you liking your order #{order}? Rate your products in one tap: {link}', $alert->sms_message);
        // The email view already opens with "Hello {name},".
        $this->assertSame('How are you liking your order #{order}? Rate your products in one tap: {link}', $alert->mail_message);
    }

    public function test_an_order_delivered_before_this_release_is_not_stamped_by_an_unrelated_save(): void
    {
        Carbon::setTestNow('2026-11-01 12:00:00');
        $order = $this->order(OrderStatus::DELIVERED);
        DB::table('orders')->where('id', $order->id)->update(['delivered_at' => null]);

        $order = $order->fresh();
        $order->payment_status = 10;
        $order->save();

        $this->assertNull($order->fresh()->delivered_at);
    }

    public function test_seeding_the_alerts_does_not_duplicate_the_reminder_row(): void
    {
        $this->seed(NotificationAlertTableSeeder::class);

        $this->assertSame(1, NotificationAlert::where('language', 'review_reminder_message')->count());
        $this->assertSame((int) SwitchBox::ON, (int) NotificationAlert::where('language', 'review_reminder_message')->value('sms'));
    }
}
