<?php

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Storefront\Tracking\Leads\LeadAttribution;
use App\Modules\Tenancy\Context\Tenancy;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/*
 * lead_attributions: where each lead came from. Row-level security forced and fail closed, the one
 * policy reading app.current_site_id, the app role's four rights, CHECKs that keep a click id to
 * letters, digits, `_`, `-` and `.` (≤ 255) and a touch to a small object, one row per lead, gone
 * with its lead. down() drops the table; up() builds it again on top of that, and twice in a row.
 */

const LAM_EVENT = '6f1c2a5e-8d3b-5f0a-9c4e-1b2d3e4f5a6b';

beforeEach(function (): void {
    seedTenancy();
});

/** A lead of $siteId, written inside the website as the storefront does. */
function lamLead(int $siteId): FormSubmission
{
    return app(Tenancy::class)->enter($siteId, function (): FormSubmission {
        $form = Form::query()->create(['key' => 'contact', 'name' => ['vi' => 'Liên hệ'], 'notify_emails' => [], 'status' => 'active']);

        return $form->submissions()->create(['data' => ['name' => 'Khách'], 'name' => 'Khách', 'status' => 'new', 'is_spam' => false]);
    });
}

/** @return array<string, mixed> */
function lamShape(): array
{
    $db = DB::connection('pgsql_admin');
    $names = fn (string $sql): array => array_map(fn (object $r): string => (string) $r->n, $db->select($sql));

    return [
        'exists' => $db->selectOne("select to_regclass('public.lead_attributions') is not null as e")->e,
        'rls' => $names("select relrowsecurity || ':' || relforcerowsecurity as n from pg_class where relname = 'lead_attributions' and relkind = 'r'"),
        'policies' => $names("select policyname || ':' || permissive || ':' || cmd as n from pg_policies where tablename = 'lead_attributions' order by 1"),
        'grants' => $names("select privilege_type as n from information_schema.role_table_grants where table_name = 'lead_attributions' and grantee = 'app_user' order by 1"),
        'constraints' => $names("select conname || ':' || contype::text as n from pg_constraint where conrelid = to_regclass('public.lead_attributions') order by 1"),
        'foreign_keys' => $names("select pg_get_constraintdef(oid) as n from pg_constraint where conrelid = to_regclass('public.lead_attributions') and contype = 'f' order by 1"),
        'indexes' => $names("select indexdef as n from pg_indexes where tablename = 'lead_attributions' order by indexname"),
        'columns' => $names("select column_name || ':' || data_type || ':' || is_nullable || ':' || coalesce(column_default, '') as n from information_schema.columns where table_name = 'lead_attributions' order by ordinal_position"),
    ];
}

it('has the shape it was designed with, and rolls back and forward twice on a real database', function (): void {
    $migration = require base_path('database/migrations/2119_01_01_000000_create_lead_attributions.php');
    $previous = DB::getDefaultConnection();
    DB::setDefaultConnection('pgsql_admin');

    try {
        $shape = lamShape();
        expect($shape['exists'])->toBeTrue()
            ->and($shape['rls'])->toBe(['true:true'])
            ->and($shape['policies'])->toBe(['lead_attributions_site_isolation:PERMISSIVE:ALL'])
            ->and($shape['grants'])->toBe(['DELETE', 'INSERT', 'SELECT'])
            ->and($shape['constraints'])->toBe([
                'lead_attributions_fbclid_check:c', 'lead_attributions_first_touch_check:c',
                'lead_attributions_form_submission_id_fkey:f', 'lead_attributions_form_submission_unique:u',
                'lead_attributions_gclid_check:c', 'lead_attributions_last_touch_check:c', 'lead_attributions_pkey:p',
                'lead_attributions_site_id_fkey:f', 'lead_attributions_ttclid_check:c',
            ])
            ->and($shape['foreign_keys'])->toBe([
                'FOREIGN KEY (form_submission_id) REFERENCES form_submissions(id) ON DELETE CASCADE',
                'FOREIGN KEY (site_id) REFERENCES sites(id) ON DELETE CASCADE',
            ])
            // the unique key on the lead (its lookup, and the one a deleted lead's cascade runs) and the website's index
            ->and($shape['indexes'])->toBe([
                'CREATE UNIQUE INDEX lead_attributions_form_submission_unique ON public.lead_attributions USING btree (form_submission_id)',
                'CREATE UNIQUE INDEX lead_attributions_pkey ON public.lead_attributions USING btree (id)',
                'CREATE INDEX lead_attributions_site_created_idx ON public.lead_attributions USING btree (site_id, created_at, id)',
            ])
            ->and($shape['columns'])->toBe([
                'id:bigint:NO:', 'site_id:bigint:NO:', 'form_submission_id:bigint:NO:',
                'gclid:character varying:YES:', 'fbclid:character varying:YES:', 'ttclid:character varying:YES:',
                'first_touch:jsonb:YES:', 'last_touch:jsonb:YES:', 'consent_ads:boolean:NO:false',
                'event_id:uuid:NO:', 'created_at:timestamp with time zone:NO:now()',
            ]);

        $migration->down();
        expect(lamShape()['exists'])->toBeFalse();
        $migration->down();     // twice is harmless

        $migration->up();
        $migration->up();       // twice is harmless too
        expect(lamShape())->toEqual($shape);
    } finally {
        DB::setDefaultConnection($previous);
    }
});

it('refuses a click id, touch, lead or event id the writer would never store', function (): void {
    $lead = lamLead(1);
    $db = DB::connection('pgsql_admin');
    $row = ['site_id' => 1, 'form_submission_id' => $lead->id, 'event_id' => LAM_EVENT];

    foreach ([
        ['gclid' => ''], ['gclid' => 'Cj0 KCQ'], ['gclid' => 'a<b'], ['gclid' => "abc\n"], ['gclid' => str_repeat('a', 256)],
        ['fbclid' => 'IwAR/2x'], ['fbclid' => 'Iw%41R'], ['ttclid' => 'é'], ['ttclid' => 'a;b'],
        ['last_touch' => '[]'], ['last_touch' => '"x"'], ['first_touch' => '1'],
        ['last_touch' => json_encode(['utm_source' => str_repeat('a', 8200)])],
        ['event_id' => 'not-a-uuid'],
        ['form_submission_id' => $lead->id + 1000],                    // no such lead
    ] as $bad) {
        expect(fn () => $db->table('lead_attributions')->insert([...$row, ...$bad]))->toThrow(QueryException::class);
    }

    $db->table('lead_attributions')->insert([...$row, 'gclid' => 'Cj0KCQiA_abc-1.2', 'fbclid' => str_repeat('a', 255), 'ttclid' => 'E.C.P.x', 'last_touch' => '{"utm_source":"google"}']);
    expect(fn () => $db->table('lead_attributions')->insert($row))->toThrow(QueryException::class);   // one row per lead
});

it('keeps each website’s rows to itself, shows none outside a website, and refuses a row for another website', function (): void {
    $leadA = lamLead(1);
    $leadB = lamLead(2);
    $secondA = lamLead2(1);
    $tenancy = app(Tenancy::class);
    $tenancy->enter(1, fn () => DB::table('lead_attributions')->insert(['site_id' => 1, 'form_submission_id' => $leadA->id, 'gclid' => 'gclid-a', 'event_id' => LAM_EVENT]));
    $tenancy->enter(2, fn () => DB::table('lead_attributions')->insert(['site_id' => 2, 'form_submission_id' => $leadB->id, 'gclid' => 'gclid-b', 'event_id' => LAM_EVENT]));

    expect($tenancy->enter(1, fn () => DB::table('lead_attributions')->pluck('gclid')->all()))->toBe(['gclid-a'])
        ->and($tenancy->enter(2, fn () => DB::table('lead_attributions')->pluck('gclid')->all()))->toBe(['gclid-b'])
        // the model's own scope, and the database with no website in context
        ->and($tenancy->enter(2, fn () => LeadAttribution::query()->pluck('gclid')->all()))->toBe(['gclid-b'])
        ->and(DB::table('lead_attributions')->count())->toBe(0);

    // site B writing a row of site A's lead, or naming site A: the policy refuses both
    expect(fn () => $tenancy->enter(2, fn () => DB::table('lead_attributions')->insert(['site_id' => 1, 'form_submission_id' => $secondA, 'event_id' => LAM_EVENT])))
        ->toThrow(QueryException::class, 'row-level security');
    // cannot remove site A's row (it does not see it), and no website may change a row at all
    expect($tenancy->enter(2, fn () => DB::table('lead_attributions')->where('site_id', 1)->delete()))->toBe(0)
        ->and(fn () => $tenancy->enter(1, fn () => DB::table('lead_attributions')->update(['gclid' => 'changed'])))
        ->toThrow(QueryException::class, 'permission denied')
        ->and(DB::connection('pgsql_admin')->table('lead_attributions')->where('site_id', 1)->value('gclid'))->toBe('gclid-a');
});

it('goes with its lead, and with its website', function (): void {
    $lead = lamLead(1);
    $other = lamLead2(1);
    $db = DB::connection('pgsql_admin');
    $db->table('lead_attributions')->insert([
        ['site_id' => 1, 'form_submission_id' => $lead->id, 'gclid' => 'gone', 'event_id' => LAM_EVENT],
        ['site_id' => 1, 'form_submission_id' => $other, 'gclid' => 'kept', 'event_id' => LAM_EVENT],
    ]);

    // deleted for good inside the website, as the purges do
    app(Tenancy::class)->enter(1, fn () => FormSubmission::query()->whereKey($lead->id)->delete());
    expect($db->table('lead_attributions')->pluck('gclid')->all())->toBe(['kept']);

    $db->table('sites')->where('id', 1)->delete();
    expect($db->table('lead_attributions')->count())->toBe(0);
});

it('holds row-level security for the table’s owner too (FORCE)', function (): void {
    $lead = lamLead(1);
    $admin = DB::connection('pgsql_admin');
    $admin->table('lead_attributions')->insert(['site_id' => 1, 'form_submission_id' => $lead->id, 'gclid' => 'a', 'event_id' => LAM_EVENT]);

    // hand the table to a plain, non-superuser owner for one rolled-back transaction and read as it
    $admin->beginTransaction();
    try {
        $admin->statement('CREATE ROLE lead_attributions_force_probe NOLOGIN NOSUPERUSER NOBYPASSRLS');
        $admin->statement('ALTER TABLE lead_attributions OWNER TO lead_attributions_force_probe');
        $admin->statement('SET LOCAL ROLE lead_attributions_force_probe');
        $seen = $admin->scalar('select count(*) from lead_attributions');
        $admin->statement("select set_config('app.current_site_id', '1', true)");
        $seenInSite = $admin->scalar('select count(*) from lead_attributions');
    } finally {
        $admin->rollBack();
    }

    expect($seen)->toBe(0)->and($seenInSite)->toBe(1);
});

/** A second lead of $siteId on its existing contact form; returns its id. */
function lamLead2(int $siteId): int
{
    return app(Tenancy::class)->enter($siteId, fn (): int => (int) Form::query()->where('key', 'contact')->firstOrFail()
        ->submissions()->create(['data' => ['name' => 'Khách 2'], 'name' => 'Khách 2', 'status' => 'new', 'is_spam' => false])->id);
}
