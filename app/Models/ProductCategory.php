<?php

namespace App\Models;


use App\Enums\Status;
use App\Models\Concerns\ResolvesMediaUrls;
use Spatie\MediaLibrary\HasMedia;
use Illuminate\Database\Eloquent\Model;
use Spatie\Image\Enums\Fit;
use Spatie\MediaLibrary\InteractsWithMedia;
use Spatie\MediaLibrary\MediaCollections\Models\Media;
use Staudenmeir\LaravelAdjacencyList\Eloquent\HasRecursiveRelationships;


class ProductCategory extends Model implements HasMedia
{
    use InteractsWithMedia;
    use ResolvesMediaUrls;
    use HasRecursiveRelationships;

    protected $table = "product_categories";
    protected $fillable = ['name', 'slug', 'description', 'status', 'parent_id', 'is_featured', 'seo_title', 'seo_description', 'seo_content'];
    protected $casts = [
        'id'              => 'integer',
        'name'            => 'string',
        'slug'            => 'string',
        'description'     => 'string',
        'status'          => 'integer',
        'parent_id'       => 'integer',
        'is_featured'     => 'boolean',
        'seo_title'       => 'string',
        'seo_description' => 'string',
        'seo_content'     => 'string',
    ];
    protected $appends = array('cover');

    public function getThumbAttribute(): string
    {
        return $this->conversionUrl(
            $this->getMedia('product-category')->last(),
            'thumb',
            'images/default/category/thumb.png'
        );
    }

    public function getCoverAttribute(): string
    {
        return $this->conversionUrl(
            $this->getMedia('product-category')->last(),
            'cover',
            'images/default/category/cover.png'
        );
    }

    /**
     * Both are square because everything that shows a category picture is:
     * the homepage tile (aspect-square, ~94px on phones, ~180px on desktop)
     * and the mega-menu box, which object-covers a square. The old
     * ->width(252)->height(183) let the height win, so every tile was 183px
     * tall and blurry on phones, and the cover was upscaled to 1440px.
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        $this->addMediaConversion('thumb')->fit(Fit::Crop, 400, 400)->keepOriginalImageFormat()->sharpen(10);
        $this->addMediaConversion('cover')->fit(Fit::Crop, 720, 720)->keepOriginalImageFormat()->sharpen(10);
    }

    public function products(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(Product::class)->where(['status' => Status::ACTIVE]);
    }

    public function parent_category(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'parent_id');
    }

    public function scopeActive($query)
    {
        return $query->where('status', Status::ACTIVE);
    }
}
