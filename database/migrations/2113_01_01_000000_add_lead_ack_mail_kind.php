<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A new kind of website mail, `lead_ack`: the confirmation a visitor gets after sending a form
 * («Xác nhận đã nhận liên hệ»). mail_logs.kind is varchar + CHECK (D13), so the kind CHECK is dropped
 * and added again with the new code (the way 2100_01_01_000000 says a new kind is added).
 *
 * mail_logs is split by month and owned by mail_log_owner, so the change runs as that role, inside one
 * transaction with a 5 s lock_timeout. The new list holds every old code, so the check that PostgreSQL
 * runs over the existing months cannot fail; the months are a few thousand rows. Needs the superuser
 * migration role (pgsql_admin) to switch role. down() puts the old list back and refuses while a row
 * of the new kind exists.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const array OLD = [
        'password_reset', 'email_otp', 'email_change_code', 'email_changed', 'support_sign_in',
        'owner_recovered', 'two_factor_disabled', 'email_verification', 'lead', 'invitation',
        'domain_notice', 'domain_help', 'other',
    ];

    public function up(): void
    {
        $this->replaceCheck([...self::OLD, 'lead_ack']);
    }

    public function down(): void
    {
        $this->replaceCheck(self::OLD);
    }

    /**
     * @param  list<string>  $kinds
     */
    private function replaceCheck(array $kinds): void
    {
        if (DB::getDriverName() !== 'pgsql' || DB::scalar("select to_regclass('public.mail_logs')") === null) {
            return;
        }

        $list = implode(', ', array_map(static fn (string $kind): string => "'".$kind."'", $kinds));

        DB::transaction(function () use ($list): void {
            DB::statement("SET LOCAL lock_timeout = '5s'");
            if (DB::scalar('SELECT rolsuper FROM pg_roles WHERE rolname = current_user') !== true) {
                throw new RuntimeException('The mail log kinds are changed as mail_log_owner: run this on the superuser migration connection (--database=pgsql_admin).');
            }
            DB::statement('SET LOCAL ROLE mail_log_owner');
            DB::statement('ALTER TABLE public.mail_logs DROP CONSTRAINT mail_logs_kind_check');
            DB::statement("ALTER TABLE public.mail_logs ADD CONSTRAINT mail_logs_kind_check CHECK (kind IN ({$list}))");
            DB::statement('RESET ROLE');
        });
    }
};
