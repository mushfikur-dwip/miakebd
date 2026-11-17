<?php

namespace App\Models;

use App\Enums\Ask;
use App\Enums\OrderStatus;
use App\Enums\Status;
use App\Models\Concerns\HasOutletStock;
use App\Models\Concerns\ResolvesMediaUrls;
use App\Support\Search\ProductSearchResult;
use App\Support\SpecialPrice;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\HasMedia;
use Illuminate\Support\Facades\Auth;
use Spatie\Image\Enums\CropPosition;
use Illuminate\Database\Eloquent\Model;
use Spatie\MediaLibrary\InteractsWithMedia;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Spatie\MediaLibrary\MediaCollections\Models\Media;

class Product extends Model implements HasMedia
{
    use HasFactory, InteractsWithMedia, SoftDeletes, HasOutletStock, ResolvesMediaUrls;

    protected $table = "products";
    protected $fillable = [
        'name',
        'slug',
        'sku',
        'product_category_id',
        'product_brand_id',
        'barcode_id',
        'unit_id',
        'buying_price',
        'selling_price',
        'variation_price',
        'status',
        'order',
        'can_purchasable',
        'pos_only',
        'show_stock_out',
        'maximum_purchase_quantity',
        'low_stock_quantity_warning',
        'weight',
        'warranty',
        'refundable',
        'description',
        // The admin's own "Search words" box (Task 9): other names
        // customers type for this product, read by ProductSearchIndex.
        'search_terms',
        'shipping_and_return',
        'add_to_flash_sale',
        'discount',
        // The amount typed in the Price Sheet's special price box; `discount`
        // is derived from it (App\Support\SpecialPrice). Null for a percent
        // offer and for a product with no offer.
        'special_price',
        'offer_start_date',
        'offer_end_date',
        'shipping_type',
        'shipping_cost',
        'is_product_quantity_multiply',
        // Derived from the name by seo:generate (App\Support\ProductTypes).
        'seo_type',
        'seo_concerns',
        'seo_origin',
    ];
    protected array $dates = ['deleted_at'];
    protected $casts = [
        'id'                           => 'integer',
        'name'                         => 'string',
        'slug'                         => 'string',
        'sku'                          => 'string',
        'product_category_id'          => 'integer',
        'product_brand_id'             => 'integer',
        'barcode_id'                   => 'integer',
        'unit_id'                      => 'integer',
        'buying_price'                 => 'decimal:6',
        'selling_price'                => 'decimal:6',
        'variation_price'              => 'decimal:6',
        'status'                       => 'integer',
        'order'                        => 'integer',
        'can_purchasable'              => 'integer',
        'show_stock_out'               => 'integer',
        'maximum_purchase_quantity'    => 'integer',
        'low_stock_quantity_warning'   => 'integer',
        'weight'                       => 'string',
        'warranty'                     => 'string',
        'refundable'                   => 'integer',
        'description'                  => 'string',
        'shipping_and_return'          => 'string',
        'add_to_flash_sale'            => 'integer',
        'discount'                     => 'decimal:6',
        'special_price'                => 'decimal:6',
        'offer_start_date'             => 'string',
        'offer_end_date'               => 'string',
        'shipping_type'                => 'integer',
        'shipping_cost'                => 'string',
        'is_product_quantity_multiply' => 'integer',

    ];

    /**
     * Two prices that follow the selling price, kept right on every save -
     * the product form, the Excel import, anything written later.
     *
     * variation_price is the price the storefront sorts and filters by. For a
     * product without variations it is the selling price, but only the "add
     * product" form wrote it: an edit left the old price behind and an import
     * left 0, so "Price low to high" was out of order on the live site. A
     * caller that writes variation_price itself is respected, and a product
     * with variations keeps its lowest variation (ProductVariationService).
     *
     * A special price typed as an amount stands when the selling price moves
     * (App\Support\SpecialPrice).
     */
    protected static function booted(): void
    {
        static::saving(function (Product $product) {
            if ($product->isDirty('selling_price') && !$product->isDirty('variation_price') && !$product->hasVariationRows()) {
                $product->variation_price = $product->selling_price;
            }

            SpecialPrice::keepInStep($product);
        });
    }

    /** Whether this product is sold in variations. One small query, asked only when its price changes. */
    public function hasVariationRows(): bool
    {
        return $this->exists && ProductVariation::where('product_id', $this->id)->exists();
    }

    /**
     * Products the website may show.
     *
     * A product marked "POS only" is stocked in the shop and sellable at the
     * till, but must not appear anywhere the public can reach: listings,
     * search, category and brand pages, flash sale, campaigns, promotions,
     * sections, related products, the sitemap, or its own URL.
     *
     * Written as "anything that is not explicitly YES", so a row that predates
     * the column, or one a bulk import left NULL, stays public. Hiding is
     * always the deliberate choice.
     */
    public function scopeStorefront($query)
    {
        return $query->where(function ($query) {
            $query->where('pos_only', '!=', Ask::YES)->orWhereNull('pos_only');
        });
    }

    public function scopeActive($query, $col = 'status')
    {
        return $query->where($col, Status::ACTIVE);
    }

    /**
     * Products that have a photo before products that do not.
     *
     * More than half the catalogue (650 of 1,146 in September 2026) had no
     * photo yet, and the default A-Z order put rows of "No Image Available"
     * tiles at the top of category pages - the first thing an ad click saw.
     * Applied ahead of the chosen order, so within each group that order still
     * holds. Callers use it only where the shopper did not ask for a specific
     * sort: a price sort must stay strictly by price.
     */
    public function scopePhotosFirst($query)
    {
        return $query->orderByRaw(
            'CASE WHEN EXISTS (SELECT 1 FROM media WHERE media.model_type = ? AND media.model_id = products.id AND media.collection_name = ?) THEN 0 ELSE 1 END',
            [$this->getMorphClass(), 'product']
        );
    }

    /** Only the products a ProductSearchResult matched. */
    public function scopeSearchMatched($query, ProductSearchResult $result)
    {
        return $query->whereIn('products.id', $result->ids);
    }

    /**
     * Closest-matching first, by a ProductSearchResult's dense ranks - one
     * `products.id IN (...)` clause per rank, database-agnostic (no JSON, no
     * FIELD()/array_position) so it runs the same on sqlite in tests and
     * MySQL in production. Applied ahead of any other order (photosFirst,
     * for example) so ties within a rank still fall back to that order.
     * Adds no order at all when there is nothing to rank.
     */
    public function scopeSearchRanked($query, ProductSearchResult $result)
    {
        if ($result->ids === []) {
            return $query;
        }

        $byRank = [];
        foreach ($result->ids as $id) {
            $byRank[$result->ranks[$id]][] = $id;
        }
        ksort($byRank);

        $cases = [];
        $bindings = [];

        foreach ($byRank as $rank => $ids) {
            $placeholders = implode(', ', array_fill(0, count($ids), '?'));
            $cases[] = "WHEN products.id IN ({$placeholders}) THEN {$rank}";
            array_push($bindings, ...$ids);
        }

        $sql = 'CASE '.implode(' ', $cases).' ELSE '.count($byRank).' END';

        return $query->orderByRaw($sql, $bindings);
    }

    public function scopeRandAndLimitOrOrderBy($query, $rand = 0, $orderColumn = 'id', $orderType = 'asc')
    {
        if ($rand > 0) {
            return $query->inRandomOrder()->limit($rand);
        }
        return $query->orderBy($orderColumn, $orderType);
    }

    public function getImageAttribute(): string
    {
        if (!empty($this->getFirstMediaUrl('product'))) {
            return asset($this->getFirstMediaUrl('product'));
        }
        return asset('images/default/product/thumb.png');
    }

    public function getImagesAttribute(): array
    {
        $response = [];
        if (!empty($this->getFirstMediaUrl('product'))) {
            $images = $this->getMedia('product');
            foreach ($images as $image) {
                $response[] = $image['original_url'];
            }
        }
        return $response;
    }

    public function getThumbAttribute(): string
    {
        return $this->conversionUrl(
            $this->getMedia('product')->first(),
            'thumb',
            'images/default/product/thumb.png'
        );
    }

    public function getCoverAttribute(): string
    {
        return $this->conversionUrl(
            $this->getMedia('product')->first(),
            'cover',
            'images/default/product/cover.png'
        );
    }

    public function getPreviewAttribute(): string
    {
        return $this->conversionUrl(
            $this->getMedia('product')->first(),
            'preview',
            'images/default/product/preview.png'
        );
    }

    public function getPreviewsAttribute(): array
    {
        $response = [];
        foreach ($this->getMedia('product') as $image) {
            $response[] = $this->conversionUrl($image, 'preview', 'images/default/product/preview.png');
        }
        return $response;
    }

    /**
     * The same photos as `previews`, in the same order, as phones should get
     * them: the 600px `phone` conversion where it is on disk, otherwise the
     * preview - so a photo whose phone copy was never generated shows exactly
     * what it showed before.
     */
    public function getPhonePreviewsAttribute(): array
    {
        $response = [];
        foreach ($this->getMedia('product') as $image) {
            $response[] = $this->firstConversionUrl($image, ['phone', 'preview'], 'images/default/product/preview.png');
        }
        return $response;
    }

    /**
     * The admin gallery: same images as `previews`, but carrying the media id so
     * the order can be changed. Media order_column drives which image is the
     * hero — every accessor above, and the storefront, take ->first().
     */
    public function getGalleryAttribute(): array
    {
        $response = [];
        foreach ($this->getMedia('product') as $index => $image) {
            $response[] = [
                'id' => $image->id,
                // 'cover' (372x405), NOT 'preview' (1536x1536). Two reasons:
                //
                // 1. The preview files are missing from disk for much of the
                //    catalogue — generated_conversions still flags them as
                //    present, so hasGeneratedConversion() cannot detect it, and
                //    the admin gallery 404'd while the storefront rendered fine
                //    because the storefront only ever asks for cover/thumb.
                // 2. Even when present, a 1536px file for a 480px pane is ~15x
                //    the bytes for no visible gain.
                'url'     => $this->conversionUrl($image, 'cover', 'images/default/product/cover.png'),
                'thumb'   => $this->conversionUrl($image, 'thumb', 'images/default/product/thumb.png'),
                'is_hero' => $index === 0,
            ];
        }
        return $response;
    }

    public function getBarcodeImageAttribute(): string
    {
        if (!empty($this->getFirstMediaUrl('product-barcode'))) {
            return asset($this->getFirstMediaUrl('product-barcode'));
        }
        return '';
    }

    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')->width(168)->height(180)->keepOriginalImageFormat()->sharpen(10);
        $this->addMediaConversion('cover')->width(372)->height(405)->keepOriginalImageFormat()->sharpen(10);
        $this->addMediaConversion('preview')->width(1536)->height(1536)->keepOriginalImageFormat()->sharpen(10);
        // The product gallery's photo on phones (see phonePreviews). Width
        // only, so every shape fills the ~366px-wide gallery the way the
        // preview does today, at ~1.6x density instead of the CDN's 800px copy
        // of the preview: about a third fewer bytes for the page's largest
        // picture, and the same look at phone size. Tap-to-zoom still opens
        // the preview. Existing photos need
        // `php artisan media-library:regenerate "App\Models\Product" --only=phone --only-missing --force`
        // once; until then phonePreviews falls back to the preview.
        $this->addMediaConversion('phone')->width(600)->keepOriginalImageFormat()->sharpen(10)
            ->performOnCollections('product');
        // The link-preview card. WhatsApp, Messenger and RCS lay out the WIDE
        // card only for an image at roughly 1.91:1; the 372x405 `cover` they
        // were given renders as a 60px square beside the text, on the shop's
        // main acquisition channel. Fill pads the photo onto a white
        // 1200x630 canvas rather than cropping it (a cropped cosmetics bottle
        // loses its label), as a jpeg at q80 - about 50 KB, well under the
        // size WhatsApp silently skips.
        // Existing photos need
        // `php artisan media-library:regenerate "App\Models\Product" --only=social --only-missing --force`
        // once; until then every page keeps exactly the image it has today
        // (see socialImage).
        $this->addMediaConversion('social')->fit(Fit::Fill, 1200, 630)->background('ffffff')
            ->format('jpg')->quality(80)->performOnCollections('product');
    }

    /**
     * The 1200x630 card for this product's first photo, or null when that
     * file is not on disk - in which case the caller keeps the image it used
     * before. Deliberately NOT firstConversionUrl(): its fallback is the
     * original upload, which here can be a 3 MB PNG.
     */
    public function getSocialImageAttribute(): ?string
    {
        $media = $this->getMedia('product')->first();

        if (!$media) {
            return null;
        }

        return $media->hasGeneratedConversion('social') && self::conversionFileExists($media, 'social')
            ? self::encodeMediaUrl($media->getUrl('social'))
            : null;
    }

    public function category(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id', 'id');
    }

    public function brand(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ProductBrand::class, 'product_brand_id', 'id');
    }

    public function barcode(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Barcode::class, 'barcode_id', 'id');
    }

    public function unit(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Unit::class, 'unit_id', 'id');
    }

    public function variations(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductVariation::class)->with('productAttribute');
    }

    public function orders(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(Stock::class, 'model');
    }

    public function orderCountable(): HasMany
    {
        return $this->hasMany(Stock::class, 'product_id', 'id');
    }

    public function tags(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductTag::class, 'product_id', 'id');
    }

    public function reviews(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductReview::class, 'product_id', 'id');
    }

    public function videos(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductVideo::class, 'product_id', 'id');
    }

    public function seo(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(ProductSeo::class, 'product_id', 'id');
    }

    public function scopeWithReviewRating($query)
    {
        $reviewsStar      = ProductReview::selectRaw('sum(star)')->whereColumn('product_id', 'products.id')->getQuery();
        $reviewsStarCount = ProductReview::selectRaw('count(product_id)')->whereColumn('product_id', 'products.id')->getQuery();
        $base             = $query->getQuery();
        if (is_null($base->columns)) {
            $query->select([$base->from . '.*']);
        }
        return $query->selectSub($reviewsStar, 'rating_star')->selectSub($reviewsStarCount, 'rating_star_count');
    }

    public function wishlist()
    {
        return $this->hasOne(Wishlist::class);
    }

    public function averageRating()
    {
        return $this->reviews()->avg('star');
    }

    public function reviewCount(): int
    {
        return $this->reviews()->count();
    }

    public function stocks(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->morphMany(Stock::class, 'item');
    }

    public function stockItems(): \Illuminate\Database\Eloquent\Relations\MorphMany
    {
        return $this->stocks()->where('status', Status::ACTIVE);
    }

    public function taxes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductTax::class, 'product_id', 'id');
    }

    public function productTaxes(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(ProductTax::class);
    }

    /**
     * The units sold: lines of placed orders that still stand. A cancelled or
     * rejected order sold nothing - even one cancelled before cancelling gave
     * its stock back - and neither did an online order still waiting for its
     * payment, whose lines stay inactive until it is paid.
     */
    public function productOrders(): HasMany
    {
        return $this->hasMany(Stock::class, 'product_id', 'id')
            ->where('stocks.model_type', Order::class)
            ->where('stocks.status', Status::ACTIVE)
            ->whereNotIn('stocks.model_id', Order::select('id')->whereIn('status', [OrderStatus::CANCELED, OrderStatus::REJECTED]));
    }

    public function userReview(): \Illuminate\Database\Eloquent\Relations\hasOne
    {
        // Auth::user() is null for guests; guard so loading this relation on a
        // public page can't fatal on ->id of null.
        return $this->hasOne(ProductReview::class, 'product_id', 'id')->where('user_id', Auth::check() ? Auth::user()->id : 0);
    }
}
