<?php

namespace Tests\Feature;

use App\Http\Requests\ProductReviewRequest;
use App\Services\ProductReviewService;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * Two places count review photos: this form rule, and the per-photo check in
 * ProductReviewService (which the add-a-photo endpoint beside the form also
 * goes through). The rule carried the number 5 written out, so raising the
 * service's limit would have left the form refusing at the old one.
 */
class ReviewPhotoLimitRuleTest extends TestCase
{
    private function imagesRule(): array
    {
        return (array) (new ProductReviewRequest())->rules()['images'];
    }

    public function test_the_form_rule_is_the_services_own_limit(): void
    {
        $this->assertContains('max:' . ProductReviewService::MAX_PHOTOS, $this->imagesRule());

        // Written out, the two could drift apart without a test noticing.
        $source = file_get_contents(app_path('Http/Requests/ProductReviewRequest.php'));
        $this->assertStringContainsString('ProductReviewService::MAX_PHOTOS', $source);
    }

    public function test_one_photo_past_the_limit_is_refused_and_the_limit_itself_passes(): void
    {
        $rule  = ['images' => $this->imagesRule()];
        $limit = ProductReviewService::MAX_PHOTOS;

        $this->assertTrue(Validator::make(['images' => array_fill(0, $limit, 'x')], $rule)->passes());
        $this->assertFalse(Validator::make(['images' => array_fill(0, $limit + 1, 'x')], $rule)->passes());
    }
}
