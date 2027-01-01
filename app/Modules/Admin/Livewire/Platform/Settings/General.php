<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Settings;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\ShowsSettingsToast;
use App\Modules\Admin\Livewire\Concerns\TracksSavedState;
use App\Modules\Admin\Support\PlatformBrandSettings;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Cast;
use Illuminate\Support\MessageBag;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * The platform's «Thông tin» on the console: its name and tagline, and the support e-mail, phone and Zalo
 * every website's admin shows. The form shows the values in force (what staff saved, else the
 * server's configuration) and saves only the fields that were changed, so the others keep following the
 * server (PlatformBrandSettings). The root domain is shown, never taken from the browser: it is tied to
 * DNS and certificates and stays the server's. super_admin only, checked on every request and again
 * in each action: a Livewire update does not pass the route's own middleware.
 */
#[Layout('admin::layouts.platform')]
final class General extends Component
{
    use ConsoleOnly;
    use ShowsSettingsToast;
    use TracksSavedState;

    /** The groups of the page and the fields of each, in order. */
    public const array GROUPS = [
        'identity' => ['name', 'tagline'],
        'support' => ['support_email', 'support_phone', 'support_zalo'],
    ];

    /** @var array<string, string> field → the draft being typed */
    public array $form = [];

    public function boot(): void
    {
        $this->authorizeStaff();
    }

    public function mount(): void
    {
        $this->load();
    }

    /** A field was left: check it now, so the error shows at once. */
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
            $this->dispatch('system-info-first-error', group: self::groupOf((string) array_key_first($problems)));

            return false;
        }

        $changes = array_intersect_key($this->trackedState(), array_flip($this->unsavedFields()));
        if ($changes === []) {
            return false;
        }
        app(PlatformBrandSettings::class)->save($changes);

        $this->load();
        $this->notify(__('admin.sysinfo.saved'));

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
        $groupErrors = [];
        $bag = $this->getErrorBag();
        foreach ($bag instanceof MessageBag ? $bag->keys() : [] as $key) {
            $group = self::groupOf(Cast::string($key));
            $groupErrors[$group] = ($groupErrors[$group] ?? 0) + 1;
        }

        $view = view('admin::livewire.platform.settings.general', [
            'groupErrors' => $groupErrors,
            'changes' => $this->unsavedCount(),
            'rootDomain' => Cast::string(config('tenancy.primary_base')),
        ]);
        $view->title(__('admin.system_info'));

        return $view;
    }

    /**
     * The draft as it would be stored: the known fields only, each one clean line of text.
     *
     * @return array<string, string>
     */
    protected function trackedState(): array
    {
        $draft = [];
        foreach (array_merge(...array_values(self::GROUPS)) as $field) {
            $draft[$field] = PlatformBrandSettings::clean(Cast::string($this->sent()[$field] ?? null));
        }

        return $draft;
    }

    /**
     * What is wrong with the changed fields, error-bag key → plain message, in the page's order. A value
     * nobody touched is not checked: the server's own configuration may hold a number written otherwise,
     * and that must not stop another field from being saved.
     *
     * @return array<string, string>
     */
    private function problems(): array
    {
        $changed = $this->unsavedFields();
        $out = [];
        foreach ($this->trackedState() as $field => $value) {
            $raw = $this->sent()[$field] ?? null;
            if ($raw !== null && ! is_string($raw)) {
                $out['form.'.$field] = __('admin.gs.err_tampered');
            } elseif (in_array($field, $changed, true) && ($key = PlatformBrandSettings::problem($field, $value)) !== null) {
                $out['form.'.$field] = __($key, ['max' => PlatformBrandSettings::MAX[$field] ?? 0]);
            }
        }

        return $out;
    }

    /** @return array<string, list<string>> */
    protected function storedFields(): array
    {
        $fields = array_merge(...array_values(self::GROUPS));

        return array_combine($fields, array_map(static fn (string $field): array => ['form.'.$field], $fields));
    }

    protected function loadStored(): void
    {
        $this->load();
    }

    /** The values in force, and the save bar's baseline with them. */
    private function load(): void
    {
        $this->form = app(PlatformBrandSettings::class)->values();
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

    private static function groupOf(string $key): string
    {
        $field = str_replace('form.', '', $key);
        foreach (self::GROUPS as $group => $fields) {
            if (in_array($field, $fields, true)) {
                return $group;
            }
        }

        return 'identity';
    }

    private function authorizeStaff(): void
    {
        $user = auth()->user();
        abort_unless($user !== null && app(PlatformAccess::class)->isSuperAdmin($user), 403);
    }
}
