<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\OrderType;
use App\Enums\Role as EnumRole;
use App\Enums\Source;
use App\Enums\Status;
use App\Mail\OrderMail;
use App\Models\Order;
use App\Models\Product;
use App\Models\Stock;
use App\Models\User;
use App\Support\OrderMessage;
use App\Support\ReviewLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * The {name}/{order}/{link} placeholders every order-status message (SMS,
 * mail, push) can carry, and the optional subject OrderMail now takes.
 */
class OrderMessageTest extends TestCase
{
    use RefreshDatabase;

    private Product $product;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
        ]);
    }

    private function customer(string $name): User
    {
        $user = User::create([
            'name' => $name, 'username' => strtolower($name), 'email' => strtolower($name) . '@example.com',
            'password' => bcrypt('secret123'), 'phone' => '017' . random_int(10000000, 99999999), 'country_code' => '+880',
            'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $user->assignRole(EnumRole::CUSTOMER);

        return $user;
    }

    /** A delivered order for two of $this->product at 500, with its stock row. */
    private function deliveredOrder(User $owner, int $status = OrderStatus::DELIVERED): Order
    {
        $order = Order::create([
            'user_id' => $owner->id, 'order_type' => OrderType::DELIVERY, 'subtotal' => 1000, 'total' => 1095,
            'discount' => 0, 'tax' => 0, 'shipping_charge' => 95, 'status' => $status, 'payment_status' => 5,
            'source' => Source::WEB, 'payment_method' => 2, 'active' => Ask::YES, 'order_datetime' => now(),
        ]);
        $order->update(['order_serial_no' => 'SN' . $order->id]);

        Stock::create([
            'product_id' => $this->product->id, 'model_type' => Order::class, 'model_id' => $order->id,
            'item_type' => Product::class, 'item_id' => $this->product->id, 'variation_names' => '', 'sku' => 'SERUM1',
            'price' => 500, 'quantity' => -2, 'discount' => 0, 'tax' => 0, 'subtotal' => 1000, 'total' => 1000,
            'status' => Status::ACTIVE,
        ]);

        return $order;
    }

    public function test_placeholders_are_filled_from_the_order_and_its_customer(): void
    {
        config(['app.url' => 'https://suglow.com']);
        $owner = $this->customer('Rima Akter');
        $order = $this->deliveredOrder($owner);

        $this->assertSame(
            'Hi Rima, order #' . $order->order_serial_no . ' https://suglow.com/rate/' . $order->id . '/' . ReviewLink::token($order->id),
            OrderMessage::fill('Hi {name}, order #{order} {link}', $order, $owner)
        );
        $this->assertSame('Your order is on the way.', OrderMessage::fill('Your order is on the way.', $order, $owner));
        $this->assertSame('Hi , bye', OrderMessage::fill('Hi {name}, bye', $order, null));
    }

    public function test_the_first_name_skips_a_leading_md_or_mst(): void
    {
        $this->assertSame('Rahim', OrderMessage::firstName('Md. Rahim Uddin'));
        $this->assertSame('Ayesha', OrderMessage::firstName('Mst. Ayesha Khatun'));
        $this->assertSame('Karim', OrderMessage::firstName('MD Karim'));
        $this->assertSame('Md.', OrderMessage::firstName('Md.'));
        $this->assertSame('Rima', OrderMessage::firstName('Rima Akter'));
        $this->assertSame('', OrderMessage::firstName(null));

        $owner = $this->customer('Md. Rahim Uddin');
        $this->assertSame('Hi Rahim,', OrderMessage::fill('Hi {name},', $this->deliveredOrder($owner), $owner));
    }

    public function test_an_empty_template_is_filled_as_an_empty_message_instead_of_throwing(): void
    {
        $owner = $this->customer('Rima');
        $order = $this->deliveredOrder($owner);

        $this->assertSame('', OrderMessage::fill(null, $order, $owner));
    }

    public function test_the_order_mail_takes_an_optional_subject(): void
    {
        $this->assertSame('Order Notification', (new OrderMail('Rima', 'SN1', 'Hello'))->build()->subject);
        $this->assertSame('How are you liking order #SN1?', (new OrderMail('Rima', 'SN1', 'Hello', 'How are you liking order #SN1?'))->build()->subject);
    }

    public function test_the_order_mail_turns_a_bare_link_into_a_link_and_is_not_a_code_block(): void
    {
        $html = (new OrderMail('Rima', 'SN1', 'Rate here: https://suglow.com/rate/1/abc', 'How are you liking order #SN1?'))->render();

        $this->assertStringContainsString('<a href="https://suglow.com/rate/1/abc"', $html);
        // '<pre' rather than '<pre>': the CSS inliner gives the tag a style
        // attribute, so a code block renders as <pre style="...">.
        $this->assertStringNotContainsString('<pre', $html);
    }
}
