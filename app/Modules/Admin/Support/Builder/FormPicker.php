<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Forms\Components\FormComponent;
use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Support\Facades\Gate;

/**
 * The forms a form block may show (board 27): the website's switched-on forms by name, the ones the
 * storefront draws. Registered scoped (AdminServiceProvider): one query per request and language.
 */
final class FormPicker
{
    /** The read is bounded. */
    public const int LIMIT = 100;

    /** @var array<string, list<array{key: string, name: string, fields: int}>> */
    private array $memo = [];

    public function __construct(private readonly CurrentSite $current, private readonly Entitlement $entitlement) {}

    public static function picks(string $type, string $prop): bool
    {
        return $type === 'form' && $prop === 'form_key';
    }

    /** The key a block shows: an empty one means the website's contact form. */
    public static function keyOf(mixed $value): string
    {
        return is_string($value) && $value !== '' ? $value : FormComponent::DEFAULT_KEY;
    }

    /**
     * The switched-on forms, up to LIMIT, plus those the form blocks of $blocks show: a chosen form
     * is never missing for being past the limit.
     *
     * @param  array<array-key, mixed>  $blocks
     * @return list<array{key: string, name: string, fields: int}>
     */
    public function options(string $locale, array $blocks = []): array
    {
        $chosen = [];
        foreach ($blocks as $block) {
            if (is_array($block) && ($block['type'] ?? null) === 'form') {
                $chosen[] = self::keyOf(Cast::arr($block['props'] ?? null)['form_key'] ?? null);
            }
        }
        $chosen = array_values(array_unique($chosen));
        sort($chosen);
        $memo = $this->current->id().'|'.$locale.'|'.implode(',', $chosen);
        if (isset($this->memo[$memo])) {
            return $this->memo[$memo];
        }

        $query = Form::query()->where('status', 'active')->withCount('fields')->orderBy('id');
        $forms = (clone $query)->limit(self::LIMIT)->get(['id', 'key', 'name', 'site_id']);
        $past = array_values(array_diff($chosen, Cast::strings($forms->pluck('key')->all())));
        if ($past !== [] && $forms->count() === self::LIMIT) {
            $forms = $forms->concat($query->whereIn('key', $past)->get(['id', 'key', 'name', 'site_id']));
        }

        $options = [];
        foreach ($forms as $form) {
            $name = FormDraft::text($form->name, $locale);
            $options[] = [
                'key' => $form->key,
                'name' => $name !== '' ? $name : Cast::string(__('leads.form_untitled')),
                'fields' => Cast::int($form->getAttribute('fields_count')),
            ];
        }

        return $this->memo[$memo] = $options;
    }

    /** Whether the member may open the forms screen of this website. */
    public function mayManage(): bool
    {
        return in_array('contacts', $this->entitlement->entitledModuleKeys(), true) && Gate::allows('viewAny', Form::class);
    }
}
