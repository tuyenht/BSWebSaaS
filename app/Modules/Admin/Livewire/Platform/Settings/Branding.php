<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Settings;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\ShowsSettingsToast;
use App\Modules\Admin\Livewire\Concerns\TracksSavedState;
use App\Modules\Admin\Support\PlatformBrandSettings;
use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The platform's «Thương hiệu trắng» on the console: the colour of its admin and the footer's «Phát
 * triển bởi» line. The form shows the values in force (what staff saved, else the server's
 * configuration) and saves only the fields that were changed (PlatformBrandSettings). A colour picked
 * is previewed in the browser from the table's own values; it reaches everyone once saved. super_admin
 * only, checked on every request and again in each action: a Livewire update does not pass the route's
 * own middleware.
 */
#[Layout('admin::layouts.platform')]
final class Branding extends Component
{
    use ConsoleOnly;
    use ShowsSettingsToast;
    use TracksSavedState;

    /** The colours offered, in the page's order. */
    public const array COLORS = ['bao-son', 'cyan', 'green', 'indigo', 'plum', 'graphite'];

    /** @var array<string, string> field → the draft being chosen or typed */
    public array $form = [];

    /** The colour in force when the form was loaded: offered too when it is not one of COLORS. */
    #[Locked]
    public string $inForce = '';

    public function boot(): void
    {
        $this->authorizeStaff();
    }

    public function mount(): void
    {
        $this->load();
    }

    /** A colour was picked or the name was left: check it now, so the error shows at once. */
    public function updated(string $name): void
    {
        $this->authorizeStaff();
        if (! str_starts_with($name, 'form.')) {
            return;
        }
        $this->resetErrorBag($name);
        $problem = $this->problems()[$name] ?? null;
        if ($problem !== null) {
            $this->addError($name, $problem);
        }
    }

    /** The switch of the «Phát triển bởi» line. */
    public function toggleBuiltBy(): void
    {
        $this->authorizeStaff();
        $on = ($this->sent()['built_by_show'] ?? null) !== '1';
        $this->form['built_by_show'] = $on ? '1' : '0';
        if (! $on) {
            // the name's field goes away with the line: nothing unseen stays in the draft
            $this->form['built_by_name'] = app(PlatformBrandSettings::class)->look()['built_by_name'];
            $this->resetErrorBag('form.built_by_name');
        }
    }

    /** Saves the changed fields; false when a field is not valid or nothing was changed. */
    public function save(): bool
    {
        $this->authorizeStaff();
        $this->resetErrorBag();
        $problems = $this->problems();
        foreach ($problems as $field => $message) {
            $this->addError($field, $message);
        }
        if ($problems !== []) {
            $this->notify(__('admin.gs.toast_invalid', ['count' => count($problems)]), 'error');
            $this->dispatch('branding-first-error');

            return false;
        }

        $changes = array_intersect_key($this->trackedState(), array_flip($this->unsavedFields()));
        if ($changes === []) {
            return false;
        }
        app(PlatformBrandSettings::class)->save($changes, 'platform.brand.look_changed');

        $this->load();
        $this->notify(__('admin.whitelabel.saved'));

        return true;
    }

    /** Back to the values in force (the save bar's «Bỏ thay đổi»). */
    public function resetChanges(): void
    {
        $this->authorizeStaff();
        $this->load();
        $this->resetErrorBag();
        $this->notify(__('admin.gs.toast_reset'));
    }

    public function render(): View
    {
        $choices = [];
        $tokens = [];
        $table = AdminBrandColor::table();
        foreach ($this->offered() as $key) {
            if (isset($table[$key])) {
                $choices[$key] = $table[$key]['solid'];
                $tokens[$key] = AdminBrandColor::cssVariables($key);
            }
        }

        $view = view('admin::livewire.platform.settings.branding', [
            'choices' => $choices,
            'tokens' => $tokens,
            // the colour whose block the layout printed in this page's head
            'printed' => AdminBrandColor::pick(app(PlatformBrand::class)->color())['key'] ?? '',
            'showsBuiltBy' => ($this->sent()['built_by_show'] ?? null) === '1',
            'changes' => $this->unsavedCount(),
        ]);
        $view->title(__('admin.system_branding'));

        return $view;
    }

    /**
     * The draft as it would be stored: the known fields only.
     *
     * @return array<string, string>
     */
    protected function trackedState(): array
    {
        $sent = $this->sent();

        return [
            'color' => Cast::string($sent['color'] ?? null),
            'built_by_show' => Cast::string($sent['built_by_show'] ?? null),
            'built_by_name' => PlatformBrandSettings::clean(Cast::string($sent['built_by_name'] ?? null)),
        ];
    }

    /**
     * What is wrong with the draft, error-bag key → plain message. A value nobody touched is not
     * checked: the server's own configuration may hold one written otherwise.
     *
     * @return array<string, string>
     */
    private function problems(): array
    {
        $changed = $this->unsavedFields();
        $out = [];
        foreach ($this->trackedState() as $field => $value) {
            $raw = $this->sent()[$field] ?? null;
            $impossible = ($raw !== null && ! is_string($raw)) || (in_array($field, $changed, true) && match ($field) {
                'color' => ! in_array($value, $this->offered(), true),
                'built_by_show' => ! in_array($value, ['0', '1'], true),
                default => false,
            });
            if ($impossible) {
                $out['form.'.$field] = __('admin.gs.err_tampered');
            } elseif ($field === 'built_by_name' && in_array($field, $changed, true)
                && ($key = PlatformBrandSettings::problem($field, $value)) !== null) {
                $out['form.'.$field] = __($key, ['max' => PlatformBrandSettings::MAX[$field]]);
            }
        }

        return $out;
    }

    /**
     * The page's colours, after any other one that is in force or that the server is set to: whoever
     * tries another colour can always go back.
     *
     * @return list<string>
     */
    private function offered(): array
    {
        $server = AdminBrandColor::pick(PlatformBrand::resolveLook([])['color'])['key'] ?? $this->inForce;

        return array_values(array_unique([...array_diff([$this->inForce, $server], self::COLORS), ...self::COLORS]));
    }

    /** The values in force, and the save bar's baseline with them. */
    private function load(): void
    {
        $this->form = app(PlatformBrandSettings::class)->look();
        $this->inForce = $this->form['color'];
        $this->rememberSaved();
    }

    /**
     * The draft as the browser sent it: a tampered request can put anything there.
     *
     * @return array<mixed>
     */
    private function sent(): array
    {
        return $this->form;
    }

    private function authorizeStaff(): void
    {
        $user = auth()->user();
        abort_unless($user !== null && app(PlatformAccess::class)->isSuperAdmin($user), 403);
    }
}
