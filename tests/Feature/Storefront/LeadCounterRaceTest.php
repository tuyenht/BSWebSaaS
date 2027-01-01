<?php

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\LimiterGiveBack;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\RateLimiter as Limiter;
use Illuminate\Cache\RedisStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/*
 * The lead form's counters hold when two posts land at once. The per-address bound counts a post
 * before comparing (one atomic increment), so two posts cannot both take the last place; a file
 * counted toward the website's hour and then not kept is given back in one atomic step that never
 * takes the counter below zero and never wipes a count another post just added.
 */

beforeEach(function (): void {
    seedTenancy();
    Notification::fake();
    DB::connection('pgsql_admin')->statement('truncate site_settings, platform_settings restart identity cascade');
    config(['services.turnstile.secret_key' => '', 'services.turnstile.site_key' => '', 'forms.file_kinds' => ['cad', 'cv', 'img']]);
    enableFormAttachments(1);
    Storage::fake('leads');
});

/** Site 1's quote form: a name, a phone and a drawings field taking two files. */
function lcrForm(): Form
{
    return app(Tenancy::class)->enter(1, function (): Form {
        $form = Form::query()->create(['key' => 'quote', 'name' => ['vi' => 'Báo giá'], 'status' => 'active', 'notify_emails' => ['sales@site1.test']]);
        $form->fields()->createMany([
            ['key' => 'name', 'type' => 'text', 'label' => ['vi' => 'Họ tên'], 'is_required' => true, 'sort_order' => 1],
            ['key' => 'phone', 'type' => 'tel', 'label' => ['vi' => 'Điện thoại'], 'is_required' => true, 'sort_order' => 2],
            ['key' => 'drawing', 'type' => 'file', 'label' => ['vi' => 'Bản vẽ'], 'is_required' => false, 'sort_order' => 3,
                'options' => ['accept' => 'cad'], 'validation' => ['max_files' => 2]],
        ]);

        return $form;
    });
}

/** @param  list<UploadedFile>  $files */
function lcrSend(array $files = []): TestResponse
{
    return test()->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])->from('http://a.test/bao-gia')
        ->post('http://a.test/forms/quote', ['name' => 'Bình', 'phone' => '0900000000', 'drawing' => $files]);
}

function lcrLeads(): int
{
    return app(Tenancy::class)->enter(1, fn (): int => FormSubmission::query()->count());
}

/** Makes $store the limiter's counter store (what RateLimiter and the give-back both read). */
function lcrUseLimiterStore(string $name, Closure $store): void
{
    Cache::extend($name, fn () => Cache::repository($store()));
    config(['cache.stores.'.$name => ['driver' => $name], 'cache.limiter' => $name]);
    app()->forgetInstance(Limiter::class);
    RateLimiter::clearResolvedInstance();
}

// --- The per-address bound ----------------------------------------------------------------------------

it('takes the twentieth post of the minute from one address and refuses the twenty-first', function (): void {
    $form = lcrForm();
    foreach (range(1, 19) as $i) {
        RateLimiter::hit('lead-sends:'.$form->id.'|203.0.113.10', 60);
    }

    lcrSend()->assertSessionHasNoErrors();
    lcrSend()->assertSessionHasErrors('form');

    expect(lcrLeads())->toBe(1);
});

it('refuses the post that finds the last place taken by another post landing at the same moment', function (): void {
    $form = lcrForm();
    $key = 'lead-sends:'.$form->id.'|203.0.113.10';
    // Another post from the same address counts itself right after this one first touches the counter.
    $store = new class($key) extends ArrayStore
    {
        public bool $armed = false;

        public function __construct(private string $racedKey)
        {
            parent::__construct();
        }

        public function get($key)
        {
            $value = parent::get($key);
            $this->race($key);

            return $value;
        }

        public function increment($key, $value = 1)
        {
            $this->race($key);

            return parent::increment($key, $value);
        }

        private function race(string $key): void
        {
            if ($this->armed && $key === $this->racedKey) {
                $this->armed = false;
                parent::increment($key, 1);
            }
        }
    };
    lcrUseLimiterStore('racing-counters', fn () => $store);
    foreach (range(1, 19) as $i) {
        RateLimiter::hit($key, 60);
    }
    $store->armed = true;

    lcrSend()->assertSessionHasErrors('form');

    expect(lcrLeads())->toBe(0);
});

// --- The give-back of the website's hour --------------------------------------------------------------

/** A store on the real Valkey under a prefix of its own (the give-back's atomic step runs there). */
function lcrRedisStore(): RedisStore
{
    return new class(app('redis'), 'lcr-'.Str::lower(Str::random(10)).':', 'cache') extends RedisStore
    {
        /** 'count': the hour ends right after the website's next count; 'give-back': another post counts inside the give-back. */
        public string $race = 'off';

        public bool $raced = false;

        public function increment($key, $value = 1)
        {
            $result = parent::increment($key, $value);
            if ($key === 'lead-site:1' && $this->race === 'count' && $value > 0) {
                $this->forget($key);
                $this->race = 'give-back';
            } elseif ($key === 'lead-site:1' && $this->race === 'give-back' && $value < 0) {
                parent::increment($key, 1);
                $this->race = 'off';
                $this->raced = true;
            }

            return $result;
        }
    };
}

it('gives a refused file back without wiping the count of a post that lands in the new hour', function (): void {
    config(['forms.lead_ceilings.submissions_per_site_per_hour' => 60]);
    lcrForm();
    $store = lcrRedisStore();
    lcrUseLimiterStore('racing-redis', fn () => $store);
    $store->race = 'count';

    // The lead and its two files count 3; the hour ends there; the refused file is given back.
    lcrSend([
        UploadedFile::fake()->createWithContent('a.step', "ISO-10303-21;\nHEADER;\n".str_repeat('x', 64)),
        UploadedFile::fake()->createWithContent('x.exe', "%PDF-1.4\n".str_repeat('x', 64)),
    ])->assertSessionHas('form_success');
    if (! $store->raced) {
        RateLimiter::increment('lead-site:1', 3600); // the new hour's post, after the give-back
    }

    expect(Cast::int(RateLimiter::attempts('lead-site:1')))->toBe(1);
    $store->forget('lead-site:1');
    $store->forget('lead-site:1:timer');
});

it('gives back on the real counter store without ever going below zero or creating a counter', function (): void {
    $store = lcrRedisStore();
    lcrUseLimiterStore('plain-redis', fn () => $store);
    $ttl = fn (string $key): int => (int) $store->connection()->ttl($store->getPrefix().$key);

    RateLimiter::increment('gb-five', 3600, 5);
    RateLimiter::increment('gb-two', 3600, 2);

    expect(LimiterGiveBack::apply('gb-five', 2))->toBe(3)
        ->and(Cast::int(RateLimiter::attempts('gb-five')))->toBe(3)
        ->and(LimiterGiveBack::apply('gb-two', 3))->toBe(0)
        ->and(Cast::int(RateLimiter::attempts('gb-two')))->toBe(0)
        ->and($ttl('gb-two'))->toBeGreaterThan(3500)        // the hour keeps its end
        ->and(LimiterGiveBack::apply('gb-gone', 4))->toBe(0)
        ->and($store->connection()->exists($store->getPrefix().'gb-gone'))->toBe(0); // expired stays expired

    foreach (['gb-five', 'gb-two'] as $key) {
        $store->forget($key);
        $store->forget($key.':timer');
    }
});

it('gives back on the array store of one process the same way', function (): void {
    RateLimiter::increment('gb-five', 3600, 5);
    RateLimiter::increment('gb-two', 3600, 2);

    expect(LimiterGiveBack::apply('gb-five', 2))->toBe(3)
        ->and(LimiterGiveBack::apply('gb-two', 3))->toBe(0)
        ->and(Cast::int(RateLimiter::attempts('gb-two')))->toBe(0)
        ->and(LimiterGiveBack::apply('gb-gone', 4))->toBe(0)
        ->and(Cache::has('gb-gone'))->toBeFalse();
});

/** The counters on the database store, on the connection the requests use. */
function lcrUseDatabase(): void
{
    config(['cache.limiter' => 'database']);
    app()->forgetInstance(Limiter::class);
    RateLimiter::clearResolvedInstance();
    foreach (['gb-five', 'gb-two', 'gb-hour', 'gb-gone'] as $key) {
        RateLimiter::clear($key);
    }
}

it('gives back on the database store in one update, never below zero, never creating a counter', function (): void {
    lcrUseDatabase();
    $ends = fn (string $key): int => Cast::int(DB::table('cache')->where('key', 'like', '%'.$key)->value('expiration'));
    RateLimiter::increment('gb-five', 3600, 5);
    RateLimiter::increment('gb-two', 3600, 2);
    $end = $ends('gb-two');
    DB::enableQueryLog();

    expect(LimiterGiveBack::apply('gb-five', 2))->toBe(3)
        ->and(LimiterGiveBack::apply('gb-two', 3))->toBe(0);
    $asked = array_column(DB::getQueryLog(), 'query');
    $written = array_filter($asked, fn (string $sql): bool => ! str_starts_with($sql, 'select'));
    DB::disableQueryLog();

    expect($written)->toHaveCount(2)->each->toStartWith('update')
        // not read under a lock first, which would take a transaction of its own
        ->and(implode(' ', $asked))->not->toContain('for update')
        ->and(Cast::int(RateLimiter::attempts('gb-five')))->toBe(3)
        ->and($ends('gb-two'))->toBe($end)        // the hour keeps its end
        // the next count goes on from what is left
        ->and(RateLimiter::hit('gb-five', 3600))->toBe(4)
        ->and(LimiterGiveBack::apply('gb-gone', 4))->toBe(0)
        ->and(Cache::store('database')->has('gb-gone'))->toBeFalse();
    lcrUseDatabase();
});

it('takes a count back once when the transaction it was counted in rolls back', function (string $limiter): void {
    if ($limiter === 'database') {
        lcrUseDatabase();
    }
    RateLimiter::increment('gb-five', 3600, 3); // three that stand
    $count = function (): void {
        RateLimiter::hit('gb-five', 3600);
        LimiterGiveBack::onRollBack('gb-five', LimiterGiveBack::endsBy(3600));
        throw new RuntimeException('broken');
    };

    expect(fn () => DB::transaction($count))->toThrow(RuntimeException::class, 'broken')
        ->and(Cast::int(RateLimiter::attempts('gb-five')))->toBe(3);

    // inside a request's transaction, which goes on
    DB::transaction(function () use ($count): void {
        rescue(fn () => DB::transaction($count), report: false);
        expect(Cast::int(RateLimiter::attempts('gb-five')))->toBe(3)->and(DB::transactionLevel())->toBe(1);
    });
    expect(Cast::int(RateLimiter::attempts('gb-five')))->toBe(3)->and(DB::transactionLevel())->toBe(0);
    RateLimiter::clear('gb-five');
})->with(['database', 'array']);

it('leaves a new hour\'s count alone when the hour that counted has ended', function (string $limiter): void {
    if ($limiter === 'database') {
        lcrUseDatabase();
    }
    if ($limiter === 'redis') {
        $store = lcrRedisStore();
        lcrUseLimiterStore('hour-redis', fn () => $store);
    }
    RateLimiter::increment('gb-hour', 3600, 5);
    $endsBy = LimiterGiveBack::endsBy(3600);
    expect(LimiterGiveBack::apply('gb-hour', 2, $endsBy))->toBe(3);

    RateLimiter::clear('gb-hour'); // the hour ends
    test()->travel(2)->hours();
    RateLimiter::increment('gb-hour', 3600, 4);

    expect(LimiterGiveBack::apply('gb-hour', 2, $endsBy))->toBe(4)
        ->and(Cast::int(RateLimiter::attempts('gb-hour')))->toBe(4);
    RateLimiter::clear('gb-hour');
})->with(['redis', 'database', 'array']);
