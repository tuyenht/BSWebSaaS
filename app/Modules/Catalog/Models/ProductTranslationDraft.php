<?php

declare(strict_types=1);

namespace App\Modules\Catalog\Models;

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

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
