<?php

namespace Tests\Feature;

use App\Enums\Ask;
use App\Enums\Role as EnumRole;
use App\Enums\Status;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\User;
use App\Services\ProductReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Concerns\MakesTestImages;
use Tests\TestCase;

/**
 * A review may carry five photos - the write-review form has always said so.
 * The add-a-photo endpoint beside it counted nothing, so the same review id
 * posted in a loop took 20 x 2 MB a minute of the shared disk (every one of
 * them with a conversion) and a product page then tried to render them all.
 */
class ProductReviewPhotoLimitTest extends TestCase
{
    use MakesTestImages, RefreshDatabase;

    private ProductReview $review;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['Admin', 'Customer', 'Manager', 'POS Operator', 'Stuff'] as $name) {
            Role::create(['name' => $name, 'guard_name' => 'sanctum']);
        }
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['app.api_key' => 'test-key']);
        Storage::fake('public');

        $product = Product::create([
            'name' => 'Serum', 'slug' => 'serum', 'sku' => 'SERUM1', 'status' => Status::ACTIVE, 'can_purchasable' => Ask::YES,
            'buying_price' => 100, 'selling_price' => 500, 'variation_price' => 500,
        ]);

        $customer = User::create([
            'name' => 'Rima', 'username' => 'rima', 'email' => 'rima@example.com', 'password' => bcrypt('secret123'),
            'phone' => '1711111111', 'country_code' => '+880', 'is_guest' => Ask::NO, 'status' => Status::ACTIVE,
        ]);
        $customer->assignRole(EnumRole::CUSTOMER);
        Sanctum::actingAs($customer);

        $this->review = ProductReview::create([
            'user_id' => $customer->id, 'product_id' => $product->id, 'star' => 5, 'review' => 'Lovely',
        ]);
    }

    private function addPhoto(): TestResponse
    {
        return $this->post("/api/frontend/product-review/upload-image/{$this->review->id}", [
            'image' => $this->upload('photo.png', self::png()),
        ], ['Accept' => 'application/json', 'x-api-key' => 'test-key']);
    }

    private function photos(): int
    {
        return $this->review->fresh()->getMedia('product-review')->count();
    }

    public function test_a_sixth_photo_is_refused(): void
    {
        for ($i = 1; $i <= ProductReviewService::MAX_PHOTOS; $i++) {
            $this->addPhoto()->assertSuccessful();
        }

        $this->addPhoto()
            ->assertStatus(422)
            ->assertJsonPath('message', trans('all.message.review_photo_limit', ['count' => ProductReviewService::MAX_PHOTOS]));

        $this->assertSame(ProductReviewService::MAX_PHOTOS, $this->photos());
    }

    /** Deleting one makes room again: the count is read from the photos that are there. */
    public function test_deleting_one_makes_room_for_another(): void
    {
        for ($i = 1; $i <= ProductReviewService::MAX_PHOTOS; $i++) {
            $this->addPhoto()->assertSuccessful();
        }

        $this->get("/api/frontend/product-review/delete-image/{$this->review->id}/0", ['Accept' => 'application/json', 'x-api-key' => 'test-key'])
            ->assertSuccessful();
        $this->assertSame(ProductReviewService::MAX_PHOTOS - 1, $this->photos());

        $this->addPhoto()->assertSuccessful();
        $this->assertSame(ProductReviewService::MAX_PHOTOS, $this->photos());
    }
}
