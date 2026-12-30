<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

use App\Modules\Catalog\Casts\CleanDescription;
use App\Modules\Catalog\Support\ProductDescriptionUsage;
use App\Modules\Media\Support\MediaAddresses;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Concerns\BelongsToSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A product's language version waiting to be published: what «Dịch bằng AI» wrote for a language, and
 * what the editor saves there until «Đăng» copies it into the version visitors see (ProductTranslation)
 * and deletes it. One per product and language. Nothing on the website reads it. site_id → RLS.
 *
 * @property int $id
 * @property int $site_id
 * @property int $product_id
 * @property string $locale
 * @property string $name
 * @property string $slug a proposal, made free for the language when the draft is published
 * @property string|null $description
 * @property string|null $summary
 * @property string|null $seo_title
 * @property string|null $seo_description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
final class ProductTranslationDraft extends Model
{
    use BelongsToSite;

    #[\Override]
    protected $table = 'product_translation_drafts';

    #[\Override]
    protected $guarded = ['id', 'site_id'];

    /** @return array<string, string> */
    #[\Override]
    protected function casts(): array
    {
        return ['description' => CleanDescription::class];
    }

    /**
     * A draft's description counts toward the library's "in use" rows like the visible version's
     * (ProductDescriptionUsage reads both): a picture placed only in a draft is not unused, so it never
     * goes to the Trash before «Đăng» shows it. A save or delete that may change which pictures it shows
     * makes the product's rows again, in the same transaction.
     */
    #[\Override]
    protected static function booted(): void
    {
        self::created(static function (self $row): void {
            if (MediaAddresses::mayShowPictures($row->description)) {
                ProductDescriptionUsage::sync($row->site_id, $row->product_id);
            }
        });
        self::updated(static function (self $row): void {
            // a row read without its description may have shown pictures before
            if ($row->wasChanged('description')
                && (! array_key_exists('description', $row->getRawOriginal()) || MediaAddresses::mayShowPictures(Cast::stringOrNull($row->getOriginal('description'))) || MediaAddresses::mayShowPictures($row->description))) {
                ProductDescriptionUsage::sync($row->site_id, $row->product_id);
            }
        });
        self::deleted(static function (self $row): void {
            // a row read without its description may have shown pictures
            if (! array_key_exists('description', $row->getAttributes()) || MediaAddresses::mayShowPictures($row->description)) {
                ProductDescriptionUsage::sync($row->site_id, $row->product_id);
            }
        });
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
