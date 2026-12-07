<?php

declare(strict_types=1);

namespace App\Modules\Admin\Models\Ai;

use App\Modules\Shared\Concerns\HasUlidColumn;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One account/organisation at an AI vendor (an Anthropic organisation, an AWS account for Bedrock, an
 * Azure resource). Platform table (D6): written only behind the platform gate. `driver` is a laravel/ai
 * driver name; `options` only holds what is sent to the driver (Bedrock region, Azure api_version),
 * never a secret. A second organisation of a vendor carries the second_org_ack_* columns.
 *
 * @property int $id
 * @property string $ulid
 * @property string $name
 * @property string $vendor
 * @property string $driver
 * @property string $org_ref
 * @property string|null $base_url
 * @property array<string, mixed> $options
 * @property string $status active|paused|retired
 * @property bool $no_training
 * @property Carbon|null $dpa_signed_at
 * @property string $data_region
 * @property int|null $daily_budget_micro_usd
 * @property int|null $second_org_ack_by
 * @property Carbon|null $second_org_ack_at
 * @property int|null $second_org_ack_text_version
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
final class AiProvider extends Model
{
    use HasUlidColumn;

    public const array VENDORS = ['anthropic', 'openai', 'google', 'xai', 'groq', 'mistral', 'deepseek', 'aws', 'azure', 'openrouter', 'other'];

    /** laravel/ai v1.5 drivers. No Vertex: the SDK has no driver for it (deferred, owner 06/12/2026). */
    public const array DRIVERS = ['anthropic', 'openai', 'gemini', 'xai', 'groq', 'mistral', 'deepseek', 'openrouter', 'openai-compatible', 'bedrock', 'azure'];

    #[\Override]
    protected $table = 'ai_providers';

    #[\Override]
    protected $guarded = ['id'];

    /**
     * @return HasMany<AiProviderKey, $this>
     */
    public function keys(): HasMany
    {
        return $this->hasMany(AiProviderKey::class, 'provider_id');
    }

    /**
     * @return HasMany<AiModelChannel, $this>
     */
    public function channels(): HasMany
    {
        return $this->hasMany(AiModelChannel::class, 'provider_id');
    }

    /**
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'options' => 'array',
            'no_training' => 'boolean',
            'dpa_signed_at' => 'datetime',
            'daily_budget_micro_usd' => 'integer',
            'second_org_ack_at' => 'datetime',
            'second_org_ack_text_version' => 'integer',
        ];
    }
}
