<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Platform\Ai;

use App\Modules\Admin\Livewire\Concerns\ShowsSettingsToast;
use App\Modules\Admin\Models\Ai\AiProvider;
use App\Modules\Admin\Models\Ai\AiProviderKey;
use App\Modules\Admin\Support\Ai\AiKeyVault;
use App\Modules\Admin\Support\Ai\Console\AiConsoleAccess;
use App\Modules\Admin\Support\Ai\Console\AiMoney;
use App\Modules\Admin\Support\Ai\Console\AiProviderEditor;
use App\Modules\Admin\Support\Ai\Console\AiProviderProbe;
use App\Modules\Admin\Support\Ai\Console\AiProviderResult;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Number;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;

/**
 * The «Nhà cung cấp» tab's changes: try, edit, pause and resume a provider. Every method asks for
 * platform.ai.manage again. The dialog is a draft until «Lưu»: turning keys on or off and deleting them
 * only change the draft, and a key added in it is stored at once but waits, unused, until then
 * (AiKeyVault). A key typed in the browser is an argument of one call, never a property, so it is in no
 * snapshot; after that only its last four characters are known here.
 *
 * @phpstan-import-type Seen from AiProviderEditor
 */
trait EditsAiProviders
{
    use ShowsSettingsToast;

    private const int KEY_NAME_MAX = 80;

    /** One «Kiểm tra» asks the vendor once for every key in use. */
    private const int KEYS_MAX = 10;

    private const int NAME_MAX = 100;

    private const int TESTS_PER_MINUTE = 6;

    public bool $pvOpen = false;

    #[Locked]
    public string $pvUlid = '';

    /** @var Seen|array{} the provider as the dialog opened with it */
    #[Locked]
    public array $pvSeen = [];

    /** «Bật» opened the dialog: saving it also lets the provider run. */
    #[Locked]
    public bool $pvTurnOn = false;

    /** Whose keys they must be: the provider's organisation, '' while it has no name of its own. */
    #[Locked]
    public string $pvOrg = '';

    /** No key was ever stored: the provider runs, once active, on the key of the server configuration. */
    #[Locked]
    public bool $pvServerKey = false;

    /** As the dialog opened, a daily ceiling would miss calls of this provider (AiProviderEditor::ceilingMissesCalls()). */
    #[Locked]
    public bool $pvCeilingMisses = false;

    public string $pvName = '';

    /** The daily ceiling in USD as it is typed (AiMoney::micro()); '' for none. */
    public string $pvCeiling = '';

    public bool $pvNoTrain = false;

    public bool $pvDpa = false;

    /** @var list<array{ulid: string, label: string, last4: string, on: bool, added: bool, checked: bool}> the draft */
    #[Locked]
    public array $pvKeys = [];

    #[Locked]
    public string $pvTest = '';

    /** The question before AI stops: open, and about which provider. */
    public bool $pauseOpen = false;

    #[Locked]
    public string $pauseUlid = '';

    #[Locked]
    public string $pauseName = '';

    /** @var list<string> the jobs that stop, keys of AiConsoleData::JOBS */
    #[Locked]
    public array $pauseJobs = [];

    /** «Kiểm tra» on a row: tries the keys in use. */
    public function testProvider(string $ulid): void
    {
        $this->mayEditProviders();
        $provider = $this->editor()->find($ulid);
        $keys = $this->editor()->keys($provider)->where('status', 'active');
        [$text, $tone] = $this->tryKeys($provider, $keys->all(), 'admin.aic.pv_tested_toast');
        $this->notify($text, $tone);
    }

    /** «Kiểm tra kết nối» in the dialog: tries the keys the draft has in use, those just added too. */
    public function testDraft(): void
    {
        $this->mayEditProviders();
        $provider = $this->editor()->find($this->pvUlid);
        $on = array_column(array_filter($this->pvKeys, fn (array $key): bool => $key['on']), 'ulid');
        $keys = AiProviderKey::query()->where('provider_id', $provider->id)->whereIn('ulid', $on)->orderBy('id')->get();
        [$this->pvTest] = $this->tryKeys($provider, $keys->all(), 'admin.aic.pv_tested');
        $checked = AiProviderKey::query()->whereIn('ulid', array_column($this->pvKeys, 'ulid'))->whereNotNull('last_verified_at')->pluck('ulid')->all();
        $this->pvKeys = array_map(fn (array $key): array => ['checked' => in_array($key['ulid'], $checked, true)] + $key, $this->pvKeys);
    }

    public function editProvider(string $ulid): void
    {
        $user = $this->mayEditProviders();
        $provider = $this->editor()->find($ulid);
        // «Mở lại» keeps what the dialog was opened for
        $this->openProvider($user, $provider, turnOn: $this->pvOpen && $this->pvTurnOn && $this->pvUlid === $provider->ulid && $provider->status === 'paused');
    }

    /** «Bật»: at once, or through the dialog while a commitment or a key is missing. */
    public function resumeProvider(string $ulid): void
    {
        $user = $this->mayEditProviders();
        $result = $this->editor()->resume($user, $ulid);
        $provider = $this->editor()->find($ulid);
        if ($result === AiProviderResult::Running) {
            $this->tellRunning($provider);

            return;
        }
        $this->openProvider($user, $provider, turnOn: true);
        if ($result === AiProviderResult::NoKey) {
            $this->addError('pvKeys', __('admin.aic.pv_key_needed'));
        } else {
            $this->notify(__('admin.aic.pv_commit_toast', ['name' => $provider->name]), 'info');
        }
    }

    /** «Tạm dừng»: asks first when AI calls use the provider now. */
    public function pauseProvider(string $ulid): void
    {
        $user = $this->mayEditProviders();
        $this->pause($user, $ulid, agreed: false);
    }

    /** The answer to the question. */
    public function confirmPause(): void
    {
        $user = $this->mayEditProviders();
        abort_if($this->pauseUlid === '', 404);
        $ulid = $this->pauseUlid;
        $this->cancelPause();
        $this->pause($user, $ulid, agreed: true);
    }

    #[Renderless]
    public function cancelPause(): void
    {
        $this->mayEditProviders();
        $this->reset('pauseOpen', 'pauseUlid', 'pauseName', 'pauseJobs');
    }

    /** «Hoàn tác» of a pause, while nothing changed since. */
    public function undoPause(): void
    {
        $user = $this->mayEditProviders();
        $undo = $this->undo;
        abort_if($undo === null, 404);
        /** @var array{ulid: string, seen: Seen} $undo */
        $result = $this->editor()->undoPause($user, $undo['ulid'], $undo['seen']);
        $result === AiProviderResult::Running
            ? $this->tellRunning($this->editor()->find($undo['ulid']))
            : $this->notify(__('admin.aic.pv_stale'), 'error');
    }

    /** Says that the provider runs, and when a daily ceiling now misses its calls: turned on so, no dialog tells it. */
    private function tellRunning(AiProvider $provider): void
    {
        $this->editor()->runsPastCeiling($provider)
            ? $this->notify(__('admin.aic.pv_on_cap_misses', ['name' => $provider->name]), 'warn')
            : $this->notify(__('admin.aic.pv_on_toast', ['name' => $provider->name]));
    }

    /** «Thêm khoá»: stores the key, waiting for «Lưu», and shows it in the draft as in use. False when it was refused. */
    public function addKey(string $label, #[\SensitiveParameter] string $secret): bool
    {
        $user = $this->mayEditProviders();
        $this->resetErrorBag(['pvNewKey', 'pvKeys']);
        if (count($this->pvKeys) >= self::KEYS_MAX) {
            $this->addError('pvNewKey', __('admin.aic.pv_keys_full', ['max' => self::KEYS_MAX]));

            return false;
        }
        $label = trim($label);
        $label = $label === '' ? __('admin.aic.pv_key_default', ['n' => count($this->pvKeys) + 1]) : $label;
        if (mb_strlen($label) > self::KEY_NAME_MAX) {
            $this->addError('pvNewKey', __('validation.regex', ['attribute' => __('admin.aic.pv_key_name')]));

            return false;
        }
        // a key goes into a header: printable characters without a space
        if (preg_match('/\A[\x21-\x7E]{8,500}\z/', trim($secret)) !== 1) {
            $this->addError('pvNewKey', __('validation.regex', ['attribute' => __('admin.aic.pv_key_new')]));

            return false;
        }
        $key = $this->editor()->addKey($user, $this->pvUlid, $label, $secret);
        if ($key === null) {
            $this->addError('pvNewKey', __('admin.aic.pv_key_twice'));

            return false;
        }
        // the same key added a moment ago gave way to this one
        $waiting = AiKeyVault::pending(AiProviderKey::query()->whereIn('ulid', $this->addedKeys()))->pluck('ulid')->all();
        $this->pvKeys = array_values(array_filter($this->pvKeys, fn (array $k): bool => ! $k['added'] || in_array($k['ulid'], $waiting, true)));
        $this->pvKeys[] = $this->drawn($key, on: true, added: true);
        $this->pvTest = '';

        return true;
    }

    /** «Tắt» or «Bật» a key, in the draft; the last one in use stays. */
    public function switchKey(string $ulid, bool $on): void
    {
        $this->mayEditProviders();
        if (! $on && $this->isLastInUse($ulid)) {
            return;
        }
        $this->pvKeys = array_map(fn (array $key): array => $key['ulid'] === $ulid ? ['on' => $on] + $key : $key, $this->pvKeys);
        $this->pvTest = '';
    }

    /**
     * «Xoá» a key, in the draft; one just added is deleted at once, as nothing uses it. The last one in use
     * stays, except the only key of a provider that has the server configuration's key.
     */
    public function dropKey(string $ulid): void
    {
        $user = $this->mayEditProviders();
        if ($this->isLastInUse($ulid) && ! ($this->pvServerKey && count($this->pvKeys) === 1)) {
            return;
        }
        $this->editor()->discard($user, array_values(array_intersect($this->addedKeys(), [$ulid])));
        $this->pvKeys = array_values(array_filter($this->pvKeys, fn (array $key): bool => $key['ulid'] !== $ulid));
        $this->pvTest = '';
    }

    public function saveProvider(): void
    {
        $user = $this->mayEditProviders();
        abort_if($this->pvUlid === '' || $this->pvSeen === [], 404);
        $this->resetErrorBag();
        $this->pvName = trim($this->pvName);
        $named = $this->pvName !== '' && mb_strlen($this->pvName) <= self::NAME_MAX;
        if (! $named) {
            $this->addError('pvName', __('admin.aic.pv_name_needed'));
        }
        // a ceiling of nothing would stop the provider for every website: that is what «Tạm dừng» is for
        $ceiling = AiMoney::micro($this->pvCeiling);
        if ($ceiling === false || $ceiling === 0) {
            $this->addError('pvCeiling', __('admin.aic.pv_cap_wrong'));

            return;
        }
        if (! $named) {
            return;
        }
        $result = $this->editor()->save($user, $this->pvUlid, $this->pvSeen, $this->pvName, $this->pvNoTrain, $this->pvDpa,
            array_column($this->pvKeys, 'on', 'ulid'), $this->addedKeys(), $this->pvTurnOn, $ceiling);
        switch ($result) {
            case AiProviderResult::NameTaken:
                $this->addError('pvName', __('validation.unique', ['attribute' => __('admin.aic.pv_name')]));

                return;
            case AiProviderResult::NoKey:
                $this->addError('pvKeys', __('admin.aic.pv_key_needed'));

                return;
            case AiProviderResult::Stale:
                $this->addError('pvSave', __('admin.aic.pv_stale'));

                return;
            default:
        }
        if ($result === AiProviderResult::Running) {
            $provider = $this->editor()->find($this->pvUlid);
            $this->closeDraft();
            $this->tellRunning($provider);

            return;
        }
        $name = ['name' => $this->pvName];
        $text = match (true) {
            $result === AiProviderResult::Paused => __('admin.aic.pv_saved_missing', $name),
            $this->pvSeen['status'] === 'active' && ! ($this->pvNoTrain && $this->pvDpa) => __('admin.aic.pv_saved_running', $name),
            $this->pvSeen['status'] === 'active' => __('admin.aic.pv_saved', $name),
            default => __('admin.aic.pv_saved_paused', $name),
        };
        $this->closeDraft();
        $this->notify($text);
    }

    /** «Hủy»: the keys added in the dialog go, nothing else was written. */
    #[Renderless]
    public function dropDraft(): void
    {
        $user = $this->mayEditProviders();
        $this->editor()->discard($user, $this->addedKeys());
        $this->closeDraft();
    }

    private function pause(User $user, string $ulid, bool $agreed): void
    {
        $result = $this->editor()->pause($user, $ulid, $agreed);
        $provider = $this->editor()->find($ulid);
        if ($result === AiProviderResult::AsksFirst) {
            $this->askPause($provider);

            return;
        }
        $this->notify(__('admin.aic.pv_paused_toast', ['name' => $provider->name]));
        if ($result === AiProviderResult::AlreadyPaused) {
            return; // somebody else's pause is not taken back here
        }
        $this->undo = ['ulid' => $provider->ulid, 'seen' => $this->editor()->seen($provider)];
    }

    private function askPause(AiProvider $provider): void
    {
        $this->pauseUlid = $provider->ulid;
        $this->pauseName = $provider->name;
        $this->pauseJobs = $this->editor()->jobsOf($provider);
        $this->pauseOpen = true;
    }

    private function openProvider(User $user, AiProvider $provider, bool $turnOn): void
    {
        $this->editor()->discard($user, $this->addedKeys());
        $this->editor()->discardForgotten($user, $provider);
        $this->resetErrorBag();
        $keys = $this->editor()->keys($provider);
        $this->pvUlid = $provider->ulid;
        $this->pvSeen = $this->editor()->seen($provider, $keys);
        $this->pvTurnOn = $turnOn;
        $this->pvOrg = $provider->org_ref === 'default' ? '' : $provider->org_ref;
        $this->pvServerKey = $keys->isEmpty() && $this->editor()->onServerKey($provider);
        $this->pvCeilingMisses = $this->editor()->ceilingMissesCalls($provider, $turnOn || $provider->status === 'active');
        $this->pvName = $provider->name;
        $this->pvCeiling = $this->pvSeen['ceiling'] === null ? '' : AiMoney::typed($this->pvSeen['ceiling']);
        $this->pvNoTrain = $this->pvSeen['no_training'];
        $this->pvDpa = $this->pvSeen['dpa'];
        $this->pvKeys = array_values($keys->map(fn (AiProviderKey $key): array => $this->drawn($key, $key->status === 'active', added: false))->all());
        $this->pvTest = '';
        $this->pvOpen = true;
    }

    private function closeDraft(): void
    {
        $this->reset('pvOpen', 'pvUlid', 'pvSeen', 'pvTurnOn', 'pvOrg', 'pvServerKey', 'pvCeilingMisses', 'pvName', 'pvCeiling', 'pvNoTrain', 'pvDpa', 'pvKeys', 'pvTest');
        $this->resetErrorBag();
    }

    /**
     * @param  array<array-key, AiProviderKey>  $keys
     * @return array{string, string} what to say and its tone
     */
    private function tryKeys(AiProvider $provider, array $keys, string $works): array
    {
        if ($keys === []) {
            return [__('admin.aic.pv_test_no_key'), 'info'];
        }
        $limit = 'ai-provider-test:'.$this->member()->id;
        if (! RateLimiter::attempt($limit, self::TESTS_PER_MINUTE, static fn (): bool => true)) {
            return [__('admin.aic.pv_test_often'), 'error'];
        }
        $ms = app(AiProviderProbe::class)->answers($provider, $keys);
        if ($ms === null) {
            return [__('admin.aic.pv_test_failed', ['name' => $provider->name]), 'error'];
        }

        return [__($works, ['name' => $provider->name, 'time' => (string) Number::format(ceil($ms / 100) / 10, maxPrecision: 1, locale: app()->getLocale())]), 'success'];
    }

    /** @return array{ulid: string, label: string, last4: string, on: bool, added: bool, checked: bool} */
    private function drawn(AiProviderKey $key, bool $on, bool $added): array
    {
        return ['ulid' => $key->ulid, 'label' => $key->label, 'last4' => $key->last4, 'on' => $on, 'added' => $added, 'checked' => $key->last_verified_at !== null];
    }

    /** @return list<string> the keys added in this dialog, which wait for «Lưu» */
    private function addedKeys(): array
    {
        return array_column(array_filter($this->pvKeys, fn (array $key): bool => $key['added']), 'ulid');
    }

    private function isLastInUse(string $ulid): bool
    {
        return array_column(array_filter($this->pvKeys, fn (array $key): bool => $key['on']), 'ulid') === [$ulid];
    }

    private function editor(): AiProviderEditor
    {
        return app(AiProviderEditor::class);
    }

    private function mayEditProviders(): User
    {
        app(SupportSession::class)->forbid();
        $user = $this->member();
        abort_unless(app(AiConsoleAccess::class)->mayManage($user), 403);

        return $user;
    }
}
