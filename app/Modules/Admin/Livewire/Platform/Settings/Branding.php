<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Settings;

use App\Modules\Admin\Livewire\Concerns\ConsoleOnly;
use App\Modules\Admin\Livewire\Concerns\ShowsSettingsToast;
use App\Modules\Admin\Livewire\Concerns\TracksSavedState;
use App\Modules\Admin\Support\PlatformBrandSettings;
use App\Modules\Admin\Support\PlatformLogo;
use App\Modules\Admin\Theme\AdminBrandColor;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Support\Bytes;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlatformBrand;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Livewire\Features\SupportEvents\Event;
use Livewire\Features\SupportFileUploads\FileUploadConfiguration;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\Features\SupportFileUploads\WithFileUploads;

/**
 * The platform's «Thương hiệu trắng» on the console: its logo, the colour of its admin and the footer's
 * «Phát triển bởi» line. The form shows the values in force (what staff saved, else the server's
 * configuration) and saves only the fields that were changed (PlatformBrandSettings). A colour picked
 * is previewed in the browser from the table's own values; it reaches everyone once saved.
 *
 * A chosen logo waits as a temporary upload, read through PlatformLogo as it arrives and again when it is
 * saved: the page shows a sample the server drew, and only the server's own drawing of it is stored, before
 * the row names it. Nothing the browser sends can name a stored file: the draft's key is locked. super_admin
 * only, checked on every request and again in each action: a Livewire update does not pass the route's
 * own middleware.
 */
#[Layout('admin::layouts.platform')]
final class Branding extends Component
{
    use ConsoleOnly;
    use ShowsSettingsToast;
    use TracksSavedState;
    use WithFileUploads {
        _startUpload as private uploadStart;
        _finishUpload as private uploadFinish;
        _uploadErrored as private uploadErrored;
        _removeUpload as private uploadRemove;
    }

    /** The colours offered, in the page's order. */
    public const array COLORS = ['bao-son', 'cyan', 'green', 'indigo', 'plum', 'graphite'];

    /** @var array<string, string> field → the draft being chosen or typed */
    public array $form = [];

    /** The colour in force when the form was loaded: offered too when it is not one of COLORS. */
    #[Locked]
    public string $inForce = '';

    /** The file chosen, kept until it is saved, dropped or replaced by another good one. */
    public ?TemporaryUploadedFile $logoFile = null;

    /** The logo of the draft: the key in force, the key the chosen file will have, '' for the server's logo. */
    #[Locked]
    public string $logo = '';

    /** The logo in force when the form was loaded. */
    #[Locked]
    public string $logoInForce = '';

    /** The chosen file as the page shows it: a small sample drawn by the server (a data: address). */
    #[Locked]
    public string $logoSample = '';

    /** The chosen file's size in pixels and in bytes, in words. */
    #[Locked]
    public string $logoMeta = '';

    /** Why the last chosen file was not taken; it stays until the next choice. */
    #[Locked]
    public string $logoError = '';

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

    /** @param  array<mixed>  $fileInfo */
    #[Renderless]
    public function _startUpload(string $name, array $fileInfo, bool $isMultiple): void
    {
        $this->authorizeStaff();
        abort_unless($name === 'logoFile' && ! $isMultiple, 403);
        $this->uploadStart($name, $fileInfo, $isMultiple);
    }

    /**
     * $tmpPath: the signed reference of the stored file, passed on untouched (Livewire checks it). A good
     * file takes the earlier one's place, which is deleted; after a refused one the earlier one stays.
     */
    public function _finishUpload(string $name, mixed $tmpPath, bool $isMultiple, bool $append = true): void
    {
        $this->authorizeStaff();
        abort_unless($name === 'logoFile' && ! $isMultiple && is_countable($tmpPath) && count($tmpPath) === 1 && is_string(data_get($tmpPath, 0)), 403);
        $before = $this->logoFile;
        $this->uploadFinish($name, $tmpPath, $isMultiple, $append);
        if (! $before instanceof TemporaryUploadedFile) {
            return;
        }
        $now = $this->logoFileName();
        if ($now === null) {
            $this->logoFile = $before;
        } elseif ($before->getFilename() !== $now) {
            self::deleteUpload($before);
        }
    }

    /**
     * The upload did not arrive. With the endpoint's reasons the file is over the 1 MB it takes
     * (config/livewire.php); without them it was cut off, or too many were sent in a short time.
     */
    public function _uploadErrored(string $name, mixed $errorsInJson, bool $isMultiple): void
    {
        $this->authorizeStaff();
        abort_unless($name === 'logoFile' && ! $isMultiple, 403);
        $event = $this->dispatch('upload:errored', name: $name);
        if ($event instanceof Event) {
            $event->self();
        }
        $sent = is_string($errorsInJson) ? json_decode($errorsInJson, true) : null;
        $this->refuseLogo(is_array($sent) && is_array($sent['errors'] ?? null) && $sent['errors'] !== []
            ? 'admin.whitelabel.logo.err_weight' : 'admin.whitelabel.logo.err_upload');
        $this->dispatch('branding-logo-focus');
    }

    public function _removeUpload(string $name, mixed $tmpFilename): void
    {
        $this->authorizeStaff();
        abort_unless($name === 'logoFile', 403);
        if ($this->logoFile instanceof TemporaryUploadedFile && $this->logoFile->getFilename() === $tmpFilename) {
            $this->draftLogo($this->logoInForce);
        }
        $this->uploadRemove($name, $tmpFilename);
    }

    /** A file arrived: take it into the draft with its sample, or say why it cannot be the logo. */
    public function updatedLogoFile(): void
    {
        $this->authorizeStaff();
        $file = $this->logoFile;
        if (! $file instanceof TemporaryUploadedFile) {
            return;
        }
        $bytes = Cast::string($file->get());
        $png = PlatformLogo::redraw($bytes);
        if ($png === null) {
            self::deleteUpload($file);
            $this->logoFile = null;
            $this->refuseLogo(PlatformLogo::problem($bytes) ?? 'admin.whitelabel.logo.err_kind');
            $this->dispatch('branding-logo-focus');

            return;
        }
        [$width, $height] = PlatformLogo::size($bytes);
        $this->logoError = '';
        $this->logo = PlatformLogo::key($png);
        $this->logoSample = PlatformLogo::sample($png);
        $this->logoMeta = 'PNG · '.$width.' × '.$height.' px · '.Bytes::size(strlen($bytes));
        $this->dispatch('branding-logo-focus');
    }

    /** «Gỡ ảnh»: back to the server's logo, once saved. */
    public function removeLogo(): void
    {
        $this->authorizeStaff();
        $this->draftLogo('');
        $this->dispatch('branding-logo-focus');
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
        // the picture first: the row never names a file that is not stored
        if (($changes['logo'] ?? '') !== '' && ! $this->storeLogo()) {
            $this->notify(__('admin.whitelabel.logo.not_saved'), 'error');
            $this->dispatch('branding-first-error');

            return false;
        }
        app(PlatformBrandSettings::class)->save($changes, 'platform.brand.look_changed');

        $this->load();
        $this->dispatch('brand-saved', color: $this->inForce, at: now()->getTimestampMs());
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
            'logoSrc' => $this->logoSample !== '' ? $this->logoSample : ($this->logo === '' ? null : PlatformLogo::address($this->logo)),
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
            'logo' => $this->logo,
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
            if ($field === 'logo') {
                continue; // locked: only a file the server drew can have set it
            }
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

    /** @return array<string, list<string>> */
    protected function storedFields(): array
    {
        return [
            'logo' => ['logo', 'logoInForce'],
            'color' => ['form.color', 'inForce'],
            'built_by_show' => ['form.built_by_show'],
            'built_by_name' => ['form.built_by_name'],
        ];
    }

    protected function loadStored(): void
    {
        $this->logoFile = null; // the file chosen is the page's own: loading would delete it
        $this->load();
    }

    /** The values in force, and the save bar's baseline with them. */
    private function load(): void
    {
        $look = app(PlatformBrandSettings::class)->look();
        $this->logoInForce = $look['logo'];
        $this->draftLogo($look['logo']);
        unset($look['logo']);
        $this->form = $look;
        $this->inForce = $look['color'];
        $this->rememberSaved();
    }

    /** Puts a logo that needs no file into the draft and forgets the chosen file and what was said of it. */
    private function draftLogo(string $key): void
    {
        if ($this->logoFile instanceof TemporaryUploadedFile) {
            self::deleteUpload($this->logoFile);
        }
        $this->logoFile = null;
        $this->logo = $key;
        $this->logoSample = '';
        $this->logoMeta = '';
        $this->logoError = '';
    }

    /**
     * Draws the chosen file again and stores that; false, with the reason on the field, when the file is no
     * longer there, is not the one the page showed, or storage did not take it.
     */
    private function storeLogo(): bool
    {
        $png = $this->logoFile instanceof TemporaryUploadedFile ? PlatformLogo::redraw(Cast::string($this->logoFile->get())) : null;
        if ($png === null || PlatformLogo::key($png) !== $this->logo) {
            $this->draftLogo($this->logoInForce);
            $this->refuseLogo('admin.whitelabel.logo.err_gone');

            return false;
        }
        if (PlatformLogo::store($png) === null) {
            $this->refuseLogo('admin.whitelabel.logo.err_store');

            return false;
        }

        return true;
    }

    /** The chosen file's name on the temporary disk, read afresh (a Livewire call may have replaced it). */
    private function logoFileName(): ?string
    {
        return $this->logoFile?->getFilename();
    }

    private function refuseLogo(string $key): void
    {
        $this->logoError = (string) __($key, ['min' => PlatformLogo::MIN_HEIGHT, 'max' => PlatformLogo::MAX_HEIGHT, 'width' => PlatformLogo::MAX_WIDTH]);
    }

    /** The temporary file and the note Livewire keeps beside it (the file's own name and type). */
    private static function deleteUpload(TemporaryUploadedFile $file): void
    {
        $file->delete();
        $storage = FileUploadConfiguration::storage();
        if ($storage instanceof Filesystem) {
            $storage->delete(Cast::string(FileUploadConfiguration::path($file->getFilename().'.json')));
        }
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
