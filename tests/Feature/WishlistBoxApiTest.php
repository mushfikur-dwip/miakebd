<?php

namespace Tests\Feature;

use App\Enums\Role as EnumRole;
use App\Models\ManualWish;
use App\Models\Product;
use App\Models\User;
use App\Models\Wishlist;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Feature\Concerns\MakesShopFixtures;
use Tests\TestCase;

/**
 * The Wishlist Box (2026-11-16): "make wishlist box where can see customer
 * wishlist and manual wishlist can be add".
 *
 * One list of what customers want: the hearts they pressed on the website,
 * and the wishes staff note down by hand - for a customer on the phone or at
 * the counter, and for a product the shop does not even stock yet.
 */
class WishlistBoxApiTest extends TestCase
{
    use RefreshDatabase;
    use MakesShopFixtures;

    private User $staff;
    private User $rima;
    private User $sadia;
    private Product $aloe;
    private Product $banana;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeRoles(['wishlist-box', 'customers']);

        $this->staff  = $this->makeUser(EnumRole::POS_OPERATOR, ['wishlist-box'], ['name' => 'Cashier Nila']);
        $this->rima   = $this->makeUser(EnumRole::CUSTOMER, [], ['name' => 'Rima Akter', 'phone' => '1711111111']);
        $this->sadia  = $this->makeUser(EnumRole::CUSTOMER, [], ['name' => 'Sadia Islam', 'phone' => '1922222222']);
        $this->aloe   = $this->makeProduct('Aloe Gel', 550);
        $this->banana = $this->makeProduct('Banana Cream', 1200);

        Sanctum::actingAs($this->staff);
    }

    private function heart(User $customer, Product $product, string $when): int
    {
        return DB::table('wishlists')->insertGetId([
            'user_id' => $customer->id, 'product_id' => $product->id, 'created_at' => $when, 'updated_at' => $when,
        ]);
    }

    private function note(array $more, string $when): ManualWish
    {
        $wish = ManualWish::create($more + [
            'customer_name' => 'Mita', 'customer_phone' => '01811111111', 'product_name' => 'Laneige Lip Mask',
            'created_by' => $this->staff->id,
        ]);
        DB::table('manual_wishes')->where('id', $wish->id)->update(['created_at' => $when, 'updated_at' => $when]);

        return $wish->fresh();
    }

    /** Three wishes on three days: a heart, a staff note, a heart. */
    private function threeWishes(): void
    {
        $this->heart($this->rima, $this->aloe, '2026-11-10 10:00:00');
        $this->note(['note' => 'Wants the 20g jar'], '2026-11-12 10:00:00');
        $this->heart($this->sadia, $this->banana, '2026-11-14 10:00:00');
    }

    private function rows(string $query = ''): array
    {
        return $this->getJson('/api/admin/wishlist-box?paginate=1&per_page=10' . $query)->assertOk()->json('data');
    }

    // ------------------------------------------------------------- who may

    public function test_a_customer_cannot_open_the_box(): void
    {
        Sanctum::actingAs($this->rima);

        $this->getJson('/api/admin/wishlist-box')->assertStatus(403);
    }

    public function test_staff_without_the_permission_cannot_read_add_or_delete(): void
    {
        $wish = $this->note([], '2026-11-12 10:00:00');
        Sanctum::actingAs($this->makeUser(EnumRole::MANAGER, ['customers']));

        $this->getJson('/api/admin/wishlist-box')->assertStatus(403);
        $this->getJson('/api/admin/wishlist-box/customers?search=rima')->assertStatus(403);
        $this->postJson('/api/admin/wishlist-box', ['customer_name' => 'X', 'product_name' => 'Y'])->assertStatus(403);
        $this->deleteJson('/api/admin/wishlist-box/' . $wish->id)->assertStatus(403);

        $this->assertSame(1, ManualWish::count());
    }

    // ------------------------------------------------------------- the list

    public function test_the_box_lists_website_hearts_and_staff_notes_together_newest_first(): void
    {
        $this->threeWishes();

        $response = $this->getJson('/api/admin/wishlist-box?paginate=1&per_page=10')->assertOk();
        $rows     = $response->json('data');

        $this->assertSame(3, $response->json('meta.total'));
        $this->assertSame(['Sadia Islam', 'Mita', 'Rima Akter'], array_column($rows, 'customer_name'));
        $this->assertSame(['website', 'staff', 'website'], array_column($rows, 'source'));
        $this->assertSame(['Banana Cream', 'Laneige Lip Mask', 'Aloe Gel'], array_column($rows, 'product_name'));

        // A heart from the website: the customer's own name and number.
        $this->assertSame('+8801922222222', $rows[0]['customer_phone']);
        $this->assertSame($this->sadia->id, $rows[0]['customer_id']);
        $this->assertSame($this->banana->id, $rows[0]['product_id']);
        $this->assertNull($rows[0]['added_by']);
        $this->assertFalse($rows[0]['can_delete']);

        // A note staff typed in.
        $this->assertSame('01811111111', $rows[1]['customer_phone']);
        $this->assertSame('Wants the 20g jar', $rows[1]['note']);
        $this->assertSame('Cashier Nila', $rows[1]['added_by']);
        $this->assertTrue($rows[1]['can_delete']);
        $this->assertNull($rows[1]['customer_id']);
        $this->assertNull($rows[1]['product_id']);

        // Every row can be told apart, though a heart and a note may share an id.
        $this->assertCount(3, array_unique(array_column($rows, 'key')));
    }

    public function test_the_list_pages_across_both_kinds_of_wish(): void
    {
        $this->threeWishes();

        $first  = $this->getJson('/api/admin/wishlist-box?paginate=1&per_page=2&page=1')->assertOk();
        $second = $this->getJson('/api/admin/wishlist-box?paginate=1&per_page=2&page=2')->assertOk();

        $this->assertSame(['Sadia Islam', 'Mita'], array_column($first->json('data'), 'customer_name'));
        $this->assertSame(['Rima Akter'], array_column($second->json('data'), 'customer_name'));
        $this->assertSame(3, $second->json('meta.total'));
        $this->assertSame(2, $second->json('meta.last_page'));
    }

    public function test_search_finds_a_wish_by_customer_by_phone_or_by_product(): void
    {
        $this->threeWishes();

        $this->assertSame(['Rima Akter'], array_column($this->rows('&search=rima'), 'customer_name'));
        $this->assertSame(['Sadia Islam'], array_column($this->rows('&search=banana'), 'customer_name'));
        $this->assertSame(['Mita'], array_column($this->rows('&search=laneige'), 'customer_name'));
        $this->assertSame(['Mita'], array_column($this->rows('&search=0181111'), 'customer_name'));
        // Typed the way people say a number: with the leading 0 the account does not store.
        $this->assertSame(['Rima Akter'], array_column($this->rows('&search=01711111111'), 'customer_name'));
        $this->assertSame([], $this->rows('&search=nobody'));
    }

    public function test_the_list_can_show_only_website_hearts_or_only_staff_notes(): void
    {
        $this->threeWishes();

        $this->assertSame(['website', 'website'], array_column($this->rows('&source=website'), 'source'));
        $this->assertSame(['staff'], array_column($this->rows('&source=staff'), 'source'));
    }

    public function test_a_heart_for_a_deleted_product_or_from_a_deleted_customer_is_not_listed(): void
    {
        $this->threeWishes();
        $this->aloe->delete();
        $this->sadia->delete();

        $this->assertSame(['Mita'], array_column($this->rows(), 'customer_name'));
    }

    // ------------------------------------------------------------- adding by hand

    public function test_staff_can_note_a_wish_for_a_customer_and_a_product_picked_from_the_lists(): void
    {
        $response = $this->postJson('/api/admin/wishlist-box', [
            'user_id' => $this->rima->id, 'product_id' => $this->aloe->id, 'note' => 'Call when it is back',
        ])->assertSuccessful();

        $wish = ManualWish::firstOrFail();
        $this->assertSame($this->rima->id, $wish->user_id);
        $this->assertSame('Rima Akter', $wish->customer_name);
        $this->assertSame('+8801711111111', $wish->customer_phone);
        $this->assertSame($this->aloe->id, $wish->product_id);
        $this->assertSame('Aloe Gel', $wish->product_name);
        $this->assertSame('Call when it is back', $wish->note);
        $this->assertSame($this->staff->id, $wish->created_by);

        $this->assertSame('staff', $response->json('data.source'));
        $this->assertSame('Cashier Nila', $response->json('data.added_by'));
        $this->assertTrue($response->json('data.can_delete'));

        // The shop's note, not a heart pressed in the customer's own account.
        $this->assertSame(0, Wishlist::count());
    }

    public function test_staff_can_note_a_wish_for_a_walk_in_and_a_product_the_shop_does_not_stock(): void
    {
        $this->postJson('/api/admin/wishlist-box', [
            'customer_name' => 'Mita', 'customer_phone' => '01811111111', 'product_name' => 'Laneige Lip Mask',
        ])->assertSuccessful();

        $wish = ManualWish::firstOrFail();
        $this->assertNull($wish->user_id);
        $this->assertNull($wish->product_id);
        $this->assertSame(['Mita', '01811111111', 'Laneige Lip Mask'], [$wish->customer_name, $wish->customer_phone, $wish->product_name]);
        $this->assertNull($wish->note);
    }

    public function test_a_picked_customer_can_want_a_product_typed_by_hand(): void
    {
        $this->postJson('/api/admin/wishlist-box', [
            'user_id' => $this->rima->id, 'product_name' => 'Some Imported Serum',
        ])->assertSuccessful();

        $wish = ManualWish::firstOrFail();
        $this->assertSame($this->rima->id, $wish->user_id);
        $this->assertNull($wish->product_id);
        $this->assertSame('Some Imported Serum', $wish->product_name);
    }

    public function test_a_wish_needs_a_customer_and_a_product(): void
    {
        $response = $this->postJson('/api/admin/wishlist-box', ['note' => 'who? what?'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['customer_name', 'product_name']);

        // Said the way the form is used, not "required when user id is not present".
        $this->assertSame("Type the customer's name, or pick one from the list.", $response->json('errors.customer_name.0'));
        $this->assertSame('Type the product, or pick one from the list.', $response->json('errors.product_name.0'));

        $this->assertSame(0, ManualWish::count());
    }

    public function test_only_a_customer_can_be_picked_as_the_customer(): void
    {
        $this->postJson('/api/admin/wishlist-box', [
            'user_id' => $this->staff->id, 'product_name' => 'Anything',
        ])->assertStatus(422)->assertJsonValidationErrors(['user_id']);

        $this->assertSame(0, ManualWish::count());
    }

    public function test_a_deleted_product_cannot_be_picked(): void
    {
        $this->aloe->delete();

        $this->postJson('/api/admin/wishlist-box', [
            'customer_name' => 'Mita', 'product_id' => $this->aloe->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['product_id']);
    }

    public function test_a_phone_number_is_digits_only(): void
    {
        $this->postJson('/api/admin/wishlist-box', [
            'customer_name' => 'Mita', 'customer_phone' => 'call me maybe', 'product_name' => 'Lip Mask',
        ])->assertStatus(422)->assertJsonValidationErrors(['customer_phone']);
    }

    public function test_tags_typed_into_a_name_or_a_note_are_not_kept(): void
    {
        $this->postJson('/api/admin/wishlist-box', [
            'customer_name' => '<b>Mita</b>', 'product_name' => '<img src=x onerror=alert(1)>Lip Mask',
            'note' => '<script>alert(1)</script>call her',
        ])->assertSuccessful();

        $wish = ManualWish::firstOrFail();
        $this->assertSame('Mita', $wish->customer_name);
        $this->assertSame('Lip Mask', $wish->product_name);
        $this->assertSame('alert(1)call her', $wish->note);
    }

    // ------------------------------------------------------------- removing

    public function test_a_staff_note_can_be_deleted(): void
    {
        $wish = $this->note([], '2026-11-12 10:00:00');

        $this->deleteJson('/api/admin/wishlist-box/' . $wish->id)->assertSuccessful();

        $this->assertSame(0, ManualWish::count());
    }

    public function test_a_customers_own_heart_cannot_be_deleted_from_the_box(): void
    {
        $id = $this->heart($this->rima, $this->aloe, '2026-11-10 10:00:00');

        // The only delete there is takes a staff note's id.
        $this->deleteJson('/api/admin/wishlist-box/' . $id)->assertStatus(404);

        $this->assertSame(1, Wishlist::count());
    }

    // ------------------------------------------------------------- the add form's suggestions

    public function test_customer_suggestions_match_a_name_or_a_phone_and_offer_customers_only(): void
    {
        $this->makeUser(EnumRole::MANAGER, [], ['name' => 'Rimon Manager', 'phone' => '1711000000']);

        $byName = $this->getJson('/api/admin/wishlist-box/customers?search=rim')->assertOk()->json('data');
        $this->assertSame(['Rima Akter'], array_column($byName, 'name'));
        $this->assertSame('+8801711111111', $byName[0]['phone']);
        $this->assertSame($this->rima->id, $byName[0]['id']);

        $this->assertSame(['Rima Akter'], array_column(
            $this->getJson('/api/admin/wishlist-box/customers?search=0171111')->assertOk()->json('data'), 'name'
        ));
        $this->assertSame([], $this->getJson('/api/admin/wishlist-box/customers?search=r')->assertOk()->json('data'));
    }

    public function test_product_suggestions_match_a_name_or_a_sku(): void
    {
        $this->makeProduct('Aloe Deleted', 100)->delete();

        $byName = $this->getJson('/api/admin/wishlist-box/products?search=alo')->assertOk()->json('data');
        $this->assertSame(['Aloe Gel'], array_column($byName, 'name'));
        $this->assertSame($this->aloe->id, $byName[0]['id']);

        $this->assertSame(['Banana Cream'], array_column(
            $this->getJson('/api/admin/wishlist-box/products?search=' . $this->banana->sku)->assertOk()->json('data'), 'name'
        ));
    }
}
