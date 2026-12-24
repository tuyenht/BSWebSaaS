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

    /** @return list<array{key: string, name: string, fields: int}> */
    public function options(string $locale): array
    {
        $memo = $this->current->id().'|'.$locale;
        if (isset($this->memo[$memo])) {
            return $this->memo[$memo];
        }

        $options = [];
        $forms = Form::query()->where('status', 'active')->withCount('fields')->orderBy('id')->limit(self::LIMIT)->get(['id', 'key', 'name', 'site_id']);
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
