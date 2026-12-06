<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models\Ai;

use App\Modules\Shared\Concerns\HasUlidColumn;
use App\Modules\Shared\Support\Cast;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A logical AI model (no provider): reached through one or more channels (AiModelChannel), each with
 * its own dated prices. Platform table (D6). `capabilities` is a varchar[] checked against CAPABILITIES.
 *
 * @property int $id
 * @property string $ulid
 * @property string $model_key
 * @property string $display_name
 * @property string $lab
 * @property string $capabilities the Postgres array literal, read through capabilities()
 * @property int $quality_tier 1–5
 * @property string $status active|paused|retired
 * @property string|null $notes
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class AiModel extends Model
{
    use HasUlidColumn;

    public const array CAPABILITIES = ['text', 'text_long', 'web_search', 'image_gen'];

    #[\Override]
    protected $table = 'ai_models';

    #[\Override]
    protected $guarded = ['id'];

    /** @return list<string> */
    public function capabilities(): array
    {
        $raw = trim(Cast::string($this->getAttribute('capabilities')), '{}');

        return $raw === '' ? [] : array_values(array_map(fn (string $c): string => trim($c, '"'), explode(',', $raw)));
    }

    /** @param  list<string>  $capabilities */
    public static function capabilitiesLiteral(array $capabilities): string
    {
        return '{'.implode(',', $capabilities).'}';
    }

    /**
     * @return HasMany<AiModelChannel, $this>
     */
    public function channels(): HasMany
    {
        return $this->hasMany(AiModelChannel::class, 'model_id');
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return ['quality_tier' => 'integer'];
    }
}
