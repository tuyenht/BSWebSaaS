<?php

declare(strict_types=1);

use App\Modules\Admin\Livewire\Platform\Ai\Index;
use App\Modules\Admin\Models\Ai\AiModelChannel;
use App\Modules\Admin\Models\Ai\AiModelPrice;
use App\Modules\Admin\Support\Ai\Console\AiConsoleData;
use App\Modules\Admin\Support\Ai\Console\AiPriceEditor;
use App\Modules\Admin\Support\AuditEntryView;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Rbac\Context\TeamContext;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Rbac\Support\PlatformStaffRoster;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiReserve;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Tenancy\Context\Tenancy;
use Database\Seeders\AiCatalogSeeder;
use Dom\HTMLDocument;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/*
 * The «Giá vốn» dialog of the AI console's «Model» tab: who may add a price, what is stored, from when it counts,
 * and what the next call is charged. No provider is ever called.
 */

const APX_NOW = '2026-12-20 05:00:00'; // 12:00 on 20/12/2026 in Vietnam

beforeEach(function (): void {
    seedTenancy();
    apxWipe();
    DB::connection('pgsql_admin')->statement('truncate users, audit_logs restart identity cascade');
    $this->artisan('rbac:sync')->assertSuccessful();
    app(TeamContext::class)->forget();
    app()->setLocale('vi');
    Http::preventStrayRequests();
    $this->travelTo(APX_NOW);
    $this->seed(AiCatalogSeeder::class);
    $this->admin = apxPerson('super_admin');
    $this->haiku = apxChannel('claude-haiku-4-5-20251001'); // 1 / 5 USD, no prompt cache price
});

afterEach(function (): void {
    apxWipe();
});

function apxWipe(): void
{
    DB::connection('pgsql_admin')->statement('truncate ai_usage_holds, ai_usage_events, ai_usage_monthly, ai_usage_daily, ai_eval_runs, ai_task_routes, ai_model_prices, ai_model_channels, ai_models, ai_provider_keys, ai_providers restart identity cascade');
}

function apxPerson(string $role): User
{
    $user = User::factory()->withAuthenticatorApp()->create();
    app(PlatformStaffRoster::class)->setRole($user, $role);
    app(PlatformAccess::class)->forgetMemo();

    return $user;
}

function apxChannel(string $ref): AiModelChannel
{
    return AiModelChannel::query()->where('model_ref', $ref)->sole();
}

function apxScreen(User $as): Testable
{
    return Livewire::actingAs($as)->withQueryParams(['tab' => 'models'])->test(Index::class);
}

/** The dialog of $channel with these typed in it, by the keys of AiPriceEditor::COLUMNS. */
function apxTyped(User $as, AiModelChannel $channel, array $typed, string $day = '2026-12-20'): Testable
{
    $screen = apxScreen($as)->call('openPrice', $channel->ulid)->set('prFrom', $day);
    foreach ($typed as $kind => $text) {
        $screen->set('prTyped.'.$kind, $text);
    }

    return $screen;
}

/** @return list<array<string, mixed>> the channel's prices by date: the moment in UTC, then the amounts of AiPriceEditor::COLUMNS */
function apxPrices(AiModelChannel $channel): array
{
    return AiModelPrice::query()->where('channel_id', $channel->id)->orderBy('effective_from')->get()
        ->map(fn (AiModelPrice $price): array => [$price->effective_from->utc()->format('Y-m-d H:i:s'), ...array_values($price->only(array_values(AiPriceEditor::COLUMNS)))])->all();
}

/** What a million input tokens of a translation cost now, in a request of its own. */
function apxInput(): int
{
    app()->forgetScopedInstances();

    return AiGateway::costMicroUsd(AiTask::Translate, 1_000_000, 0);
}

function apxAudit(): array
{
    return DB::connection('pgsql_admin')->table('audit_logs')->where('action', 'platform.ai_price.added')->orderBy('id')->get()
        ->map(fn (object $row): array => ['actor' => $row->actor_id] + (array) json_decode((string) $row->meta, true))->all();
}

it('lets only the administrators read or add a price, whatever is asked', function (string $method, string $role): void {
    apxScreen(apxPerson($role))->call($method, ...($method === 'openPrice' ? [$this->haiku->ulid] : []))->assertForbidden();
    expect(AiModelPrice::query()->count())->toBe(7);
})->with(['openPrice', 'savePrice'])->with(['billing', 'support']);

it('gives no amounts to somebody who lost the right while the dialog was open', function (): void {
    $person = apxPerson('super_admin');
    $screen = apxScreen($person)->call('openPrice', $this->haiku->ulid);
    app(PlatformStaffRoster::class)->setRole($person, 'support');
    app(PlatformAccess::class)->forgetMemo();
    $screen->set('prFrom', '2026-12-20')->assertForbidden();
});

it('sends no button and no dialog to whoever has no models tab', function (string $role, bool $cost): void {
    $screen = apxScreen(apxPerson($role))->assertDontSee('openPrice')->assertDontSee('ai-g-');
    expect($screen->get('tab'))->not->toBe('models')
        // the overview names a price to come, for whoever may read what the AI costs
        ->and(str_contains($screen->html(), 'USD mỗi triệu token'))->toBe($cost);
})->with([['billing', true], ['support', false]]);

it('adds nothing while signed in for support', function (): void {
    $screen = apxTyped($this->admin, $this->haiku, ['in' => '2', 'out' => '10']);
    $session = app('session')->driver();
    request()->setLaravelSession($session);
    auth()->login($this->admin);
    app(SupportSession::class)->start($this->admin, $this->admin, 1, 'Kiểm tra', now()->addMinutes(30));
    // Livewire's test requests skip the middleware, so nothing starts the session on them
    app()->rebinding('request', function ($app, $request) use ($session): void {
        if (! $request->hasSession()) {
            $request->setLaravelSession($session);
        }
    });
    $screen->call('savePrice')->assertForbidden();
    expect(apxPrices($this->haiku))->toHaveCount(1);
});

it('takes from the browser nothing it decides by', function (string $property, mixed $value): void {
    apxScreen($this->admin)->call('openPrice', $this->haiku->ulid)->set($property, $value);
})->with([['prUlid', 'X'], ['prName', 'X'], ['prKinds', ['image']], ['prHistory', []], ['prKnown', 9], ['prFilled', ['in' => '9']]])->throws(CannotUpdateLockedPropertyException::class);

it('saves nothing that is not open', function (): void {
    apxScreen($this->admin)->call('savePrice')->assertNotFound();
});

it('does not open or price what is retired, nor a number for a channel', function (Closure $retire): void {
    $screen = apxTyped($this->admin, $this->haiku, ['in' => '2']);
    $retire($this->haiku);
    $screen->call('savePrice')->assertNotFound();
    apxScreen($this->admin)->call('openPrice', $this->haiku->ulid)->assertNotFound();
    apxScreen($this->admin)->call('openPrice', (string) $this->haiku->id)->assertNotFound();
    expect(apxPrices($this->haiku))->toHaveCount(1);
})->with([
    'channel' => [fn (AiModelChannel $channel) => $channel->update(['status' => 'retired'])],
    'model' => [fn (AiModelChannel $channel) => $channel->model?->update(['status' => 'retired'])],
    'provider' => [fn (AiModelChannel $channel) => $channel->provider?->update(['status' => 'retired'])],
]);

it('says the prompt cache prices beside the price, and which of them are estimated', function (int $write, int $read, string $words): void {
    AiModelPrice::query()->create(['channel_id' => $this->haiku->id, 'input_micro_usd_per_mtok' => 1_500_000, 'output_micro_usd_per_mtok' => 5_000_000,
        'cache_write_micro_usd_per_mtok' => $write, 'cache_read_micro_usd_per_mtok' => $read, 'effective_from' => '2026-12-19 00:00:00+00']);
    apxScreen($this->admin)->assertSee('1,5 / 5 USD mỗi triệu token vào / ra · '.$words)
        // a model priced by image has none
        ->assertDontSee('USD mỗi ảnh · Bộ nhớ đệm');
})->with([
    [1_875_000, 150_000, 'Bộ nhớ đệm ghi 1,875 / đọc 0,15 USD mỗi triệu token'],
    [0, 150_000, 'Bộ nhớ đệm ghi tạm tính / đọc 0,15 USD mỗi triệu token'],
    [1_875_000, 0, 'Bộ nhớ đệm ghi 1,875 / đọc tạm tính USD mỗi triệu token'],
    [0, 0, 'Bộ nhớ đệm: chưa nhập, đang tạm tính'],
]);

it('opens with the price to start from and asks only for what the channel is priced by', function (string $ref, array $typed): void {
    $screen = apxScreen($this->admin)->call('openPrice', apxChannel($ref)->ulid)
        ->assertSet('prOpen', true)->assertSet('prFrom', '')->assertSet('prTyped', $typed);
    $page = HTMLDocument::createFromString($screen->html(), LIBXML_NOERROR);
    $ids = ['in' => 'ai-g-in', 'out' => 'ai-g-out', 'image' => 'ai-g-img', 'search' => 'ai-g-srch', 'write' => 'ai-g-cw', 'read' => 'ai-g-cr'];
    foreach ($ids as $kind => $id) {
        expect($page->getElementById($id) !== null)->toBe(array_key_exists($kind, $typed), $id)
            ->and($page->querySelector("label[for={$id}]") !== null)->toBe(array_key_exists($kind, $typed), $id);
    }
    expect($page->querySelector('label[for=ai-g-from]'))->not->toBeNull()
        ->and($page->getElementById('ai-g-from')?->getAttribute('min'))->toBe('2026-12-20');
})->with([
    'tokens' => ['claude-haiku-4-5-20251001', ['in' => '1', 'out' => '5', 'write' => '', 'read' => '']],
    'the price to come' => ['gemini-3.6-flash', ['in' => '1,5', 'out' => '7,5', 'write' => '', 'read' => '']],
    'images' => ['gpt-image-2', ['image' => '0,0530']],
    'no price yet' => ['global.anthropic.claude-sonnet-5-5', ['in' => '', 'out' => '', 'write' => '', 'read' => '']],
]);

it('lists the prices with the state of each, no more than a few, read only as the dialog opens', function (): void {
    $flash = apxChannel('gemini-3.6-flash');
    foreach (range(1, 9) as $day) {
        AiModelPrice::query()->create(['channel_id' => $flash->id, 'input_micro_usd_per_mtok' => $day * 100_000, 'output_micro_usd_per_mtok' => 1, 'effective_from' => "2026-12-0{$day} 05:00:00+00"]);
    }
    $screen = apxScreen($this->admin)->call('openPrice', $flash->ulid);
    $rows = HTMLDocument::createFromString($screen->html(), LIBXML_NOERROR)->querySelectorAll('[role=dialog] tbody tr');
    $words = array_map(fn ($row): string => trim((string) preg_replace('/\s+/u', ' ', (string) $row->textContent)), iterator_to_array($rows));
    expect($words)->toHaveCount(7)
        ->and($words[0])->toStartWith('05/12/2026')->toEndWith(__('admin.aic.pr_old'))
        ->and($words[5])->toStartWith('09/12/2026 0,9 / 0,000001 USD')->toEndWith(__('admin.aic.pr_now'))
        ->and($words[6])->toStartWith('01/01/2027 1,5 / 7,5 USD')->toEndWith(__('admin.aic.pr_next'));

    $reads = 0;
    DB::listen(function ($query) use (&$reads): void {
        $reads += str_contains($query->sql, 'from "ai_model_prices" where "channel_id"') ? 1 : 0;
    });
    $screen->set('prFrom', '')->call('savePrice')->assertHasErrors('prFrom');
    expect($reads)->toBe(0);
});

it('adds the price as a new row from now on, charges the next call at it and says so', function (): void {
    expect(apxInput())->toBe(1_000_000);
    apxTyped($this->admin, $this->haiku, ['in' => '2,5', 'out' => '12.5', 'write' => '3,125', 'read' => ' 0,25 '])
        ->call('savePrice')->assertHasNoErrors()->assertSet('prOpen', false)->assertSet('prTyped', [])
        ->assertSet('toast', __('admin.aic.pr_added', ['name' => 'Claude Haiku 4.5', 'date' => '20/12/2026']))->assertSee(__('admin.aic.pr_added', ['name' => 'Claude Haiku 4.5', 'date' => '20/12/2026']))
        ->assertSee('2,5 / 12,5 USD mỗi triệu token vào / ra')->assertDontSee(__('admin.aic.price_next', ['date' => '20/12/2026']));

    expect(apxPrices($this->haiku))->toBe([
        ['2026-12-07 00:00:00', 1_000_000, 5_000_000, 0, 0, 0, 0],
        [APX_NOW, 2_500_000, 12_500_000, 0, 0, 3_125_000, 250_000],
    ])->and(AiModelPrice::query()->latest('id')->value('created_by'))->toBe($this->admin->id)
        ->and(apxInput())->toBe(2_500_000)
        ->and(apxAudit())->toHaveCount(1)->and(apxAudit()[0])->toMatchArray([
            'actor' => $this->admin->id, 'provider' => 'Anthropic', 'model' => 'Claude Haiku 4.5', 'model_ref' => 'claude-haiku-4-5-20251001',
            'effective_from' => '2026-12-20T05:00:00+00:00',
        ])->and(apxAudit()[0]['price']['input_micro_usd_per_mtok'])->toBe(2_500_000)
        ->and(apxAudit()[0]['price_before']['input_micro_usd_per_mtok'])->toBe(1_000_000);
    // the log names the model; the amounts stay out of it, for whoever may read the log but not what the AI costs
    $entry = AuditLog::on('pgsql_admin')->where('action', 'platform.ai_price.added')->sole();
    $view = new AuditEntryView([], 'Bảo Sơn');
    expect($view->target($entry))->toBe('Claude Haiku 4.5 · Anthropic')->and($view->details($entry))->toBe([]);
});

it('says from which day a price planned before takes the place of the one just added', function (): void {
    apxTyped($this->admin, $this->haiku, ['in' => '2'], '2027-02-01')->call('savePrice')->assertHasNoErrors()
        ->assertSet('toast', __('admin.aic.pr_added', ['name' => 'Claude Haiku 4.5', 'date' => '01/02/2027']));
    $words = ['name' => 'Claude Haiku 4.5', 'next' => '01/02/2027'];
    apxTyped($this->admin, $this->haiku, ['read' => '0,1'])->call('savePrice')->assertSet('toast', __('admin.aic.pr_added_until', [...$words, 'date' => '20/12/2026']));
    // also where more are planned than the list holds
    foreach (range(2, 8) as $day) {
        apxTyped($this->admin, $this->haiku, ['in' => (string) $day], "2027-01-0{$day}")->call('savePrice')->assertHasNoErrors();
    }
    expect(apxTyped($this->admin, $this->haiku, ['in' => '9'], '2027-01-08')->call('savePrice')->get('toast'))->toContain('01/02/2027');
    // a correction of the planned one has none after it
    apxTyped($this->admin, $this->haiku, ['read' => '0,1'], '2027-02-01')->call('savePrice')
        ->assertSet('toast', __('admin.aic.pr_added', ['name' => 'Claude Haiku 4.5', 'date' => '01/02/2027']));
});

it('uses a price for a later day only from midnight there, in Vietnam', function (): void {
    apxTyped($this->admin, $this->haiku, ['in' => '3'], '2026-12-25')->call('savePrice')->assertHasNoErrors()
        ->assertSee(__('admin.aic.price_next', ['date' => '25/12/2026']));
    expect(apxPrices($this->haiku)[1][0])->toBe('2026-12-24 17:00:00')->and(apxInput())->toBe(1_000_000);

    $this->travelTo('2026-12-24 16:59:59');
    expect(apxInput())->toBe(1_000_000);
    $this->travelTo('2026-12-24 17:00:00');
    expect(apxInput())->toBe(3_000_000);
});

it('takes today for the day it is in Vietnam', function (): void {
    $this->travelTo('2026-12-20 18:00:00'); // 01:00 on the 21st there
    apxTyped($this->admin, $this->haiku, ['in' => '3'], '2026-12-20')->call('savePrice')->assertHasErrors('prFrom');
    apxTyped($this->admin, $this->haiku, ['in' => '3'], '2026-12-21')->call('savePrice')->assertHasNoErrors();
    expect(apxPrices($this->haiku)[1][0])->toBe('2026-12-20 18:00:00');
});

it('lets a second price for a day correct the first, and shows the correction as the one to come', function (): void {
    foreach (['3', '4', '3,5'] as $typed) {
        apxTyped($this->admin, $this->haiku, ['in' => $typed], '2026-12-25')->call('savePrice')->assertHasNoErrors();
    }
    expect(array_column(apxPrices($this->haiku), 1, 0))->toBe([
        '2026-12-07 00:00:00' => 1_000_000, '2026-12-24 17:00:00' => 3_000_000, '2026-12-24 17:00:01' => 4_000_000, '2026-12-24 17:00:02' => 3_500_000,
    ])->and(app(AiConsoleData::class)->catalog()->next->get($this->haiku->id)?->input_micro_usd_per_mtok)->toBe(3_500_000);
    $states = apxScreen($this->admin)->call('openPrice', $this->haiku->ulid)->assertSet('prTyped.in', '3,5')->get('prHistory');
    expect(array_column($states, 'state'))->toBe(['now', 'next']); // what was corrected never counts

    $this->travelTo('2026-12-24 17:00:02');
    expect(apxInput())->toBe(3_500_000);
});

it('fills the fields nobody typed in with the amounts that count on the day chosen', function (): void {
    $flash = apxChannel('gemini-3.6-flash'); // 0.75 / 3.75, from 01/01/2027 1.5 / 7.5
    $screen = apxScreen($this->admin)->call('openPrice', $flash->ulid)->assertSet('prTyped.in', '1,5')
        ->set('prFrom', '2026-12-20')->assertSet('prTyped', ['in' => '0,75', 'out' => '3,75', 'write' => '', 'read' => ''])
        ->set('prTyped.in', '0,8')->set('prFrom', '2027-01-01')->assertSet('prTyped', ['in' => '0,8', 'out' => '7,5', 'write' => '', 'read' => ''])
        ->set('prFrom', '')->assertSet('prTyped.out', '7,5')
        ->set('prFrom', '2026-12-31')->set('prTyped.read', '0,1')->call('savePrice')->assertHasNoErrors();
    expect(array_column(apxPrices($flash), 2, 0)['2026-12-30 17:00:00'])->toBe(3_750_000);
});

it('never fills over what was typed or emptied, also where another day has the same amount', function (): void {
    $flash = apxChannel('gemini-3.6-flash');
    AiModelPrice::query()->create(['channel_id' => $flash->id, 'input_micro_usd_per_mtok' => 1_500_000, 'output_micro_usd_per_mtok' => 7_500_000, 'cache_read_micro_usd_per_mtok' => 150_000, 'effective_from' => '2027-01-01 00:00:01+00']);
    apxScreen($this->admin)->call('openPrice', $flash->ulid)->assertSet('prTyped.read', '0,15')
        ->set('prTyped.in', '0,75')->set('prTyped.read', '')
        ->set('prFrom', '2026-12-20')->assertSet('prTyped', ['in' => '0,75', 'out' => '3,75', 'write' => '', 'read' => ''])
        ->set('prFrom', '2027-01-01')->assertSet('prTyped', ['in' => '0,75', 'out' => '7,5', 'write' => '', 'read' => '']);
});

it('says that the amounts changed with the day, and saves none that was not on the screen yet', function (): void {
    $flash = apxChannel('gemini-3.6-flash');
    $line = fn (Testable $screen): string => (string) HTMLDocument::createFromString($screen->html(), LIBXML_NOERROR)->getElementById('ai-g-refilled')?->textContent;
    $said = fn (string $day): string => __('admin.aic.pr_refilled', ['date' => $day]);
    $screen = apxScreen($this->admin)->call('openPrice', $flash->ulid);
    $seen = $screen->get('prTyped');
    expect($line($screen))->toBe('')
        ->and($line($screen->set('prFrom', '2027-01-02')))->toBe('') // the amounts are those already there
        ->and($line($screen->set('prFrom', '2026-12-20')))->toBe($said('20/12/2026'))
        ->and($line($screen->set('prFrom', '2026-12-21')))->toBe($said('21/12/2026'))
        ->and(substr_count(strip_tags($screen->html()), $said('21/12/2026')))->toBe(2) // on the screen, and read out
        ->and($screen->html())->toContain('savePrice({ ...$wire.prTyped })');

    $screen->call('savePrice', $seen)->assertSet('prOpen', true)->assertHasErrors('prFrom')->assertSee(__('admin.aic.pr_wrong_seen'))->assertSet('prTyped.in', '0,75');
    expect(apxPrices($flash))->toHaveCount(2);
    $screen->call('savePrice', $screen->get('prTyped'))->assertSet('prOpen', false)->assertSet('prRefilled', '');
    expect(apxPrices($flash))->toHaveCount(3);

    // an amount typed on while the save was on its way, with no day changed
    apxTyped($this->admin, $this->haiku, ['in' => '25'])->call('savePrice', ['in' => '2', 'out' => '5', 'write' => '', 'read' => ''])
        ->assertHasErrors('prFrom')->assertSet('prTyped.in', '25')->assertSeeHtml('wire:loading.attr="readonly" wire:target="prFrom,savePrice"');
    expect(apxPrices($this->haiku))->toHaveCount(1);
});

it('adds nothing for a day that ends while it waits for its turn', function (): void {
    $this->travelTo('2026-12-20 16:59:59'); // the last second of 20/12 in Vietnam
    DB::listen(function ($query): void {
        if (str_contains($query->sql, 'for update')) {
            $this->travelTo('2026-12-20 17:00:00');
        }
    });
    expect(app(AiPriceEditor::class)->add($this->admin, $this->haiku->ulid, '2026-12-20', ['in' => 3_000_000, 'out' => 5_000_000], known: 1))->toBeNull()
        ->and(now()->toDateTimeString())->toBe('2026-12-20 17:00:00')
        ->and(apxPrices($this->haiku))->toHaveCount(1);
});

it('lists the nearest prices to come, however often one was corrected', function (): void {
    apxTyped($this->admin, $this->haiku, ['in' => '2'], '2026-12-22')->call('savePrice')->assertHasNoErrors();
    foreach (range(1, 6) as $time) {
        apxTyped($this->admin, $this->haiku, ['in' => "3,{$time}"], '2026-12-25')->call('savePrice')->assertHasNoErrors();
    }
    foreach (range(1, 6) as $day) {
        apxTyped($this->admin, $this->haiku, ['in' => "4,{$day}"], "2027-01-0{$day}")->call('savePrice')->assertHasNoErrors();
    }
    $screen = apxScreen($this->admin)->call('openPrice', $this->haiku->ulid)->assertSet('prTyped.in', '2');
    expect(array_map(fn (array $row): int => $row['price']['input_micro_usd_per_mtok'], $screen->get('prHistory')))
        ->toBe([1_000_000, 2_000_000, 3_600_000, 4_100_000, 4_200_000, 4_300_000, 4_400_000]);

    $this->travelTo('2026-12-25 05:00:00'); // the day the corrected one began: what was paid before is still listed
    $rows = apxScreen($this->admin)->call('openPrice', $this->haiku->ulid)->get('prHistory');
    expect(array_map(fn (array $row): array => [$row['state'], $row['price']['input_micro_usd_per_mtok']], array_slice($rows, 0, 4)))
        ->toBe([['old', 1_000_000], ['old', 2_000_000], ['now', 3_600_000], ['next', 4_100_000]]);
});

it('adds no correction that would begin the next day', function (): void {
    $this->travelTo('2026-12-31 16:59:59'); // the last second of 31/12 in Vietnam
    AiModelPrice::query()->create(['channel_id' => $this->haiku->id, 'input_micro_usd_per_mtok' => 9_000_000, 'output_micro_usd_per_mtok' => 5_000_000, 'effective_from' => '2026-12-31 17:00:00+00']);
    apxTyped($this->admin, $this->haiku, ['in' => '2'], '2026-12-31')->call('savePrice')->assertHasNoErrors();
    apxTyped($this->admin, $this->haiku, ['in' => '3'], '2026-12-31')->call('savePrice')->assertHasErrors('prFrom')->assertSet('prTyped.in', '3');
    expect(array_column(apxPrices($this->haiku), 1))->toBe([1_000_000, 2_000_000, 9_000_000]);
});

it('takes a day up to two years ahead', function (): void {
    apxTyped($this->admin, $this->haiku, ['in' => '2'], '2028-12-21')->call('savePrice')->assertHasErrors('prFrom');
    apxTyped($this->admin, $this->haiku, ['in' => '2'], '2028-12-20')->call('savePrice')->assertHasNoErrors();
    expect(apxPrices($this->haiku))->toHaveCount(2);
});

it('lets the first price of a model paid by its tokens leave out what its vendor does not charge for', function (): void {
    $bedrock = apxChannel('global.anthropic.claude-sonnet-5-5');
    DB::connection('pgsql_admin')->table('ai_models')->where('id', $bedrock->model_id)->update(['capabilities' => '{text,web_search}']);
    $screen = apxTyped($this->admin, $bedrock, ['in' => '2', 'out' => '10'])->assertSet('prKinds', ['in', 'out', 'search', 'write', 'read']);
    expect(HTMLDocument::createFromString($screen->html(), LIBXML_NOERROR)->getElementById('ai-g-srch')?->getAttribute('aria-required'))->toBeNull();
    $screen->assertSee(__('admin.aic.pr_free_ph'))->set('prTyped.search', '0')->call('savePrice')->assertHasErrors('prTyped.search')->assertSee(__('admin.aic.pr_wrong_optional'));
    $screen->set('prTyped.search', '')->call('savePrice')->assertHasNoErrors();
    expect(apxPrices($bedrock))->toBe([[APX_NOW, 2_000_000, 10_000_000, 0, 0, 0, 0]]);

    // the vendor begins to charge for it: it can still be entered, and from then on it is asked for
    apxTyped($this->admin, $bedrock, ['search' => '0,01'], '2026-12-21')->assertSet('prKinds', ['in', 'out', 'search', 'write', 'read'])->call('savePrice')->assertHasNoErrors();
    expect(AiModelPrice::query()->latest('id')->value('search_micro_usd'))->toBe(10_000);
    $this->travelTo('2026-12-21 05:00:00');
    apxTyped($this->admin, $bedrock, ['search' => ''], '2026-12-22')->call('savePrice')->assertHasErrors('prTyped.search')->assertSee(__('admin.aic.pr_wrong_price'));
});

it('asks for a search price only on a day that has one', function (): void {
    $bedrock = apxChannel('global.anthropic.claude-sonnet-5-5');
    DB::connection('pgsql_admin')->table('ai_models')->where('id', $bedrock->model_id)->update(['capabilities' => '{text,web_search}']);
    foreach (['2026-12-10' => 0, '2026-12-25' => 10_000] as $day => $search) {
        AiModelPrice::query()->create(['channel_id' => $bedrock->id, 'input_micro_usd_per_mtok' => 2_000_000, 'output_micro_usd_per_mtok' => 10_000_000, 'search_micro_usd' => $search, 'effective_from' => $day.' 05:00:00+00']);
    }
    $asked = fn (Testable $screen): ?string => HTMLDocument::createFromString($screen->html(), LIBXML_NOERROR)->getElementById('ai-g-srch')?->getAttribute('aria-required');
    $later = apxTyped($this->admin, $bedrock, ['search' => ''], '2026-12-25');
    expect($asked($later))->toBe('true');
    $later->call('savePrice')->assertHasErrors('prTyped.search');
    // what was wrong on that day is not on another; no day at all is asked about as today
    expect($asked($later->set('prFrom', '')))->toBeNull()
        ->and($asked($later->set('prFrom', '2027-02-30')))->toBeNull();
    $later->assertHasErrors('prTyped.search')->set('prFrom', '2026-12-24')->assertHasNoErrors();

    $today = apxTyped($this->admin, $bedrock, ['in' => '3'])->assertSet('prTyped.search', '');
    expect($asked($today))->toBeNull();
    $today->call('savePrice')->assertHasNoErrors();
    expect(AiModelPrice::query()->latest('id')->first()?->only(['input_micro_usd_per_mtok', 'search_micro_usd']))->toBe(['input_micro_usd_per_mtok' => 3_000_000, 'search_micro_usd' => 0]);
});

it('lets a price for today win over one that was to begin later today', function (): void {
    $this->travelTo('2026-12-31 20:00:00'); // 03:00 on 01/01/2027 in Vietnam, four hours before the price to come
    $flash = apxChannel('gemini-3.6-flash');
    apxTyped($this->admin, $flash, ['in' => '2'], '2027-01-01')->call('savePrice')->assertHasNoErrors()
        ->assertSet('toast', __('admin.aic.pr_added', ['name' => 'Gemini 3.6 Flash', 'date' => '07:00 01/01/2027']));
    expect(array_slice(array_column(apxPrices($flash), 1, 0), -2, null, true))->toBe(['2027-01-01 00:00:00' => 1_500_000, '2027-01-01 00:00:01' => 2_000_000]);
});

it('asks the second of two people to look again at the prices the first one changed, then adds theirs after it', function (): void {
    $first = apxTyped($this->admin, $this->haiku, ['in' => '2', 'out' => '9']);
    $second = apxTyped(apxPerson('super_admin'), $this->haiku, ['in' => '3']);
    $first->call('savePrice')->assertHasNoErrors()->assertSet('prOpen', false);
    // what was typed stays, the other fields and the list take the price of the first
    $second->call('savePrice')->assertHasErrors('prFrom')->assertSee(__('admin.aic.pr_wrong_stale'))->assertSet('prOpen', true)
        ->assertSet('prTyped', ['in' => '3', 'out' => '9', 'write' => '', 'read' => ''])->assertSet('prRefilled', '2026-12-20');
    expect(array_column($second->get('prHistory'), 'state'))->toBe(['old', 'now'])->and(apxPrices($this->haiku))->toHaveCount(2);
    $second->call('savePrice')->assertHasNoErrors()->assertSet('prOpen', false);
    expect(array_slice(array_column(apxPrices($this->haiku), 1, 0), 1, null, true))->toBe([APX_NOW => 2_000_000, '2026-12-20 05:00:01' => 3_000_000]);
    $this->travel(1)->seconds();
    expect(apxInput())->toBe(3_000_000);
});

it('starts again from the price to come after one added in the meantime, where none counts on the day chosen', function (): void {
    $bedrock = apxChannel('global.anthropic.claude-sonnet-5-5');
    expect(apxPrices($bedrock))->toBe([]);
    apxTyped($this->admin, $bedrock, ['in' => '3', 'out' => '15'], '2027-02-01')->call('savePrice')->assertHasNoErrors();
    $screen = apxScreen($this->admin)->call('openPrice', $bedrock->ulid)->set('prFrom', '2026-12-20')->assertSet('prTyped.in', '3');
    apxTyped(apxPerson('super_admin'), $bedrock, ['in' => '4', 'out' => '20'], '2027-02-01')->call('savePrice')->assertHasNoErrors();
    $screen->call('savePrice')->assertHasErrors('prFrom')->assertSet('prTyped.in', '4')->assertSet('prTyped.out', '20')
        ->assertSet('prRefilled', ''); // no price has these amounts on that day, so the line does not say so

    // nor does it go on naming a later day chosen before
    apxTyped($this->admin, $bedrock, ['in' => '6', 'out' => '30'], '2027-03-01')->call('savePrice')->assertHasNoErrors();
    $screen = apxScreen($this->admin)->call('openPrice', $bedrock->ulid)->set('prFrom', '2027-03-01')->assertSet('prTyped.in', '6')->assertSet('prRefilled', '2027-03-01')
        ->set('prTyped.out', '')->set('prFrom', '2026-12-20');
    apxTyped(apxPerson('super_admin'), $bedrock, ['in' => '5'], '2027-02-01')->call('savePrice')->assertHasNoErrors();
    // what the person typed stays
    $screen->call('savePrice')->assertHasErrors('prTyped.out')->set('prTyped.out', '25')->call('savePrice')->assertHasErrors('prFrom')
        ->assertSet('prTyped.in', '5')->assertSet('prTyped.out', '25')->assertSet('prRefilled', '');

    // also where the amounts stay the same: the price of that later day may be the one that was corrected
    $screen = apxScreen($this->admin)->call('openPrice', $bedrock->ulid)->set('prFrom', '2027-03-01')->set('prFrom', '2027-02-01')->assertSet('prRefilled', '2027-02-01')->set('prFrom', '2026-12-20');
    apxTyped(apxPerson('super_admin'), $bedrock, ['in' => '7'], '2027-03-01')->call('savePrice')->assertHasNoErrors();
    $screen->call('savePrice')->assertHasErrors('prFrom')->assertSet('prTyped.in', '5')->assertSet('prRefilled', '');
});

it('waits for a price of the same channel that is being added, then begins after it', function (): void {
    $add = fn () => app(AiPriceEditor::class)->add($this->admin, $this->haiku->ulid, '2026-12-20', ['in' => 3_000_000, 'out' => 5_000_000], known: 2);
    $other = DB::connection('pgsql_admin');
    $other->beginTransaction();
    try {
        // it begins an hour later, so the unique moment alone would make nobody wait
        $other->table('ai_model_prices')->insert(['channel_id' => $this->haiku->id, 'input_micro_usd_per_mtok' => 2_000_000, 'output_micro_usd_per_mtok' => 5_000_000, 'effective_from' => '2026-12-20 06:00:00+00']);
        $state = null;
        try {
            DB::transaction(function () use ($add): void {
                DB::statement("set local lock_timeout = '200ms'");
                $add();
            });
        } catch (QueryException $e) {
            $state = $e->getCode();
        }
        expect($state)->toBe('55P03');
        $other->commit();
    } finally {
        if ($other->transactionLevel() > 0) {
            $other->rollBack();
        }
    }
    expect($add()?->toDateTimeString())->toBe('2026-12-20 06:00:01')->and(apxPrices($this->haiku))->toHaveCount(3);
});

it('refuses what is no price, says so at the field and keeps what was typed', function (string $kind, string $typed, string $why): void {
    $screen = apxTyped($this->admin, $this->haiku, ['in' => '2', 'out' => '10', $kind => $typed])->call('savePrice')
        ->assertHasErrors('prTyped.'.$kind)->assertSee(__('admin.aic.pr_wrong_'.$why))->assertSet('prOpen', true)->assertSet('prTyped.'.$kind, $typed)->assertSet('prFrom', '2026-12-20');
    $page = HTMLDocument::createFromString($screen->html(), LIBXML_NOERROR);
    $field = $page->getElementById(['in' => 'ai-g-in', 'out' => 'ai-g-out', 'write' => 'ai-g-cw', 'read' => 'ai-g-cr'][$kind]);
    expect($field?->getAttribute('aria-invalid'))->toBe('true')
        ->and(trim((string) $page->getElementById((string) $field?->getAttribute('aria-describedby'))?->textContent))->toBe(__('admin.aic.pr_wrong_'.$why))
        ->and($page->querySelectorAll('[role=dialog] [aria-invalid=true]')->length)->toBe(1)
        ->and(apxPrices($this->haiku))->toHaveCount(1)->and(apxAudit())->toBe([]);
    // it stays said while something else is asked of the screen
    $screen->call('dismissToast')->assertSee(__('admin.aic.pr_wrong_'.$why));

    $screen->set('prTyped.'.$kind, '1')->call('savePrice')->assertHasNoErrors();
    expect(apxPrices($this->haiku))->toHaveCount(2);
})->with([
    ['in', '', 'price'], ['in', '0', 'price'], ['out', '-5', 'price'], ['out', 'mười', 'price'], ['in', '1000,000001', 'price'], ['in', '1001', 'price'],
    ['in', '1e2', 'price'], ['in', '1.000', 'two_ways'], ['read', '1,000', 'two_ways'], ['in', '0,1234567', 'digits'], ['write', '0.0000001', 'digits'],
    ['write', '0', 'cache'], ['read', '0,00', 'cache'], ['read', '-0,1', 'cache'], ['write', 'x', 'cache'], ['write', '1000,5', 'price'],
]);

it('names all there is to correct at once, each thing one time', function (): void {
    $screen = apxTyped($this->admin, $this->haiku, ['in' => '', 'out' => '0', 'write' => '0'], '')->call('savePrice')
        ->assertHasErrors(['prTyped.in', 'prTyped.out', 'prTyped.write', 'prFrom']);
    $lines = HTMLDocument::createFromString($screen->html(), LIBXML_NOERROR)->querySelectorAll('[role=dialog] [role=alert]');
    expect(array_map(fn ($line): string => trim((string) $line->textContent), iterator_to_array($lines)))
        ->toBe([__('admin.aic.pr_wrong_price'), __('admin.aic.pr_wrong_cache'), __('admin.aic.pr_wrong_from')]);
    // the focus goes to the first of them in the order they are in: the day stands before the prompt cache's fields
    expect(preg_match('/ai-g-in.{1,20}ai-g-out.{1,20}ai-g-img.{1,20}ai-g-srch.{1,20}ai-g-from.{1,20}ai-g-cw.{1,20}ai-g-cr/', $screen->html()))->toBe(1);
});

it('refuses a day that is over or is none', function (string $day): void {
    apxTyped($this->admin, $this->haiku, ['in' => '2'], $day)->call('savePrice')
        ->assertHasErrors('prFrom')->assertSee(__('admin.aic.pr_wrong_from'))->assertSet('prTyped.in', '2')->assertSet('prOpen', true);
    expect(apxPrices($this->haiku))->toHaveCount(1);
})->with(['', '2026-12-19', '2025-12-20', '2027-02-30', '20/12/2027', 'tomorrow', '2027-01-01 10:00', "2027-01-01\n"]);

it('takes no list for an amount', function (): void {
    apxTyped($this->admin, $this->haiku, [])->set('prTyped', ['in' => ['2'], 'image' => '5'])->call('savePrice')->assertHasErrors(['prTyped.in', 'prTyped.out']);
    expect(apxPrices($this->haiku))->toHaveCount(1);
});

it('takes the highest price the ledger uses, and the lowest', function (): void {
    apxTyped($this->admin, $this->haiku, ['in' => '1000', 'out' => '0,000001', 'write' => '999.999', 'read' => '1.0000'])->call('savePrice')->assertHasNoErrors();
    expect(array_slice(apxPrices($this->haiku)[1], 1))->toBe([1_000_000_000, 1, 0, 0, 999_999_000, 1_000_000])
        ->and(apxInput())->toBe(1_000_000_000);
});

it('keeps the prices the dialog does not ask for', function (): void {
    $image = apxChannel('gpt-image-2');
    apxTyped($this->admin, $image, ['image' => '0,06'])->call('savePrice')->assertHasNoErrors();
    expect(array_slice(apxPrices($image)[1], 1))->toBe([0, 0, 60_000, 0, 0, 0]);

    // a price to come that also charges a search, which today's does not
    AiModelPrice::query()->create(['channel_id' => $this->haiku->id, 'input_micro_usd_per_mtok' => 1_000_000, 'output_micro_usd_per_mtok' => 5_000_000, 'search_micro_usd' => 10_000, 'effective_from' => '2026-12-24 17:00:00+00']);
    foreach (['2026-12-20' => 0, '2026-12-26' => 10_000] as $day => $search) {
        apxTyped($this->admin, $this->haiku, ['in' => '2'], $day)->assertSet('prKinds', ['in', 'out', 'write', 'read'])->call('savePrice')->assertHasNoErrors();
        expect(AiModelPrice::query()->latest('id')->value('search_micro_usd'))->toBe($search);
    }
});

it('gives a model its first price', function (): void {
    $bedrock = apxChannel('global.anthropic.claude-sonnet-5-5');
    apxTyped($this->admin, $bedrock, ['in' => '2', 'out' => '10'])->call('savePrice')->assertHasNoErrors();
    expect(apxPrices($bedrock))->toBe([[APX_NOW, 2_000_000, 10_000_000, 0, 0, 0, 0]])->and(apxAudit()[0]['price_before'])->toBeNull();
});

it('records a call at the price added, its prompt cache part at the prices entered or at their estimates, and never touches it again', function (string $write, string $read, int $cost): void {
    // the ledger takes a call only in the month the database's own clock is in
    $this->travelBack();
    $this->travelTo(now()->startOfSecond());
    $today = now('Asia/Ho_Chi_Minh')->toDateString();
    config(['bs-ai.translate.provider' => 'anthropic', 'bs-ai.translate.model' => 'claude-haiku-4-5', 'bs-ai.translate.platform' => 3]);
    resetAiLedger();
    $call = function (): void {
        app()->forgetScopedInstances();
        $slot = app(AiGateway::class)->acquire(AiTask::Translate, 1) ?? throw new RuntimeException('No slot is free.');
        app(Tenancy::class)->enter(1, fn () => expect(app(AiGateway::class)->reserve($slot, 10, 1_000))->toBe(AiReserve::Held));
        $slot->begin();
        $slot->usage->add(10_000, 1_000, 4_000, 2_000);
        app(Tenancy::class)->enter(1, fn (): ?int => app(AiGateway::class)->settle($slot, 'ok', 10));
        $slot->release();
    };
    $costs = fn (): array => DB::connection('pgsql_admin')->table('ai_usage_events')->orderBy('id')->pluck('cost_micro_usd')->map(fn (mixed $micro): int => (int) $micro)->all();
    apxTyped($this->admin, $this->haiku, ['in' => '2', 'out' => '10', 'write' => $write, 'read' => $read], $today)->call('savePrice')->assertHasNoErrors();
    $call();
    expect($costs())->toBe([$cost]);

    $this->travel(2)->seconds();
    apxTyped($this->admin, $this->haiku, ['in' => '4', 'out' => '20', 'write' => '5', 'read' => '0,4'], $today)->call('savePrice')->assertHasNoErrors();
    $call();
    // 4,000 plain × 4 + 2,000 written × 5 + 4,000 read × 0.4 + 1,000 out × 20
    expect($costs())->toBe([$cost, 47_600]);
})->with([
    'both entered' => ['3', '0,2', 8_000 + 6_000 + 800 + 10_000],
    'both estimated' => ['', '', 8_000 + 5_000 + 8_000 + 10_000],
    'one of them' => ['', '0,2', 8_000 + 5_000 + 800 + 10_000],
]);

it('reads the estimate of the note as the ledger does', function (): void {
    $page = apxScreen($this->admin)->call('openPrice', $this->haiku->ulid)->html();
    expect($page)->toContain('Math.floor((input * 5 + 3) / 4)')->toContain('micro <= 1000000000 ? micro : 0');
    // no configured price for this model: a write is 1.25 times the input, a read the input itself
    config(['bs-ai.prices' => []]);
    app()->forgetScopedInstances();
    apxTyped($this->admin, $this->haiku, ['in' => '0,000003'])->call('savePrice')->assertHasNoErrors();
    app()->forgetScopedInstances();
    expect(AiGateway::costMicroUsd(AiTask::Translate, 1_000_000, 0, cacheWrite: 1_000_000))->toBe(4)
        ->and(AiGateway::costMicroUsd(AiTask::Translate, 1_000_000, 0, cacheRead: 1_000_000))->toBe(3);
});

it('names each button by its model and provider', function (): void {
    $page = html_entity_decode(apxScreen($this->admin)->html(), ENT_QUOTES);
    expect($page)->toContain("openPrice('{$this->haiku->ulid}')")
        ->toContain('aria-label="'.__('admin.aic.pr_open').' Claude Haiku 4.5 · Anthropic"')->toContain('aria-label="'.__('admin.aic.pr_open').' Claude Haiku 4.5 · AWS Bedrock"');
});
