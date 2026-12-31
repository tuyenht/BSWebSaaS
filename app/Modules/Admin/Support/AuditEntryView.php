<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support;

use App\Modules\Admin\Support\Plans\PlanFeatureText;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Support\AuditMonths;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Number;

/**
 * Turns one audit row into what the Audit log screen says about it, in plain words: who did it
 * (and the support staff member behind a member's account), on which device, to what, and the
 * details worth reading. Raw codes and internal ids never come out of here: details are an
 * allow-list of known keys, each with its own label, so ids, ulids and hashes stored in `meta`
 * stay unseen.
 */
final readonly class AuditEntryView
{
    /** What the platform writes as the person when it acted by itself; each reads «Hệ thống». */
    public const array SYSTEM_LABELS = ['console', 'system', 'scheduler'];

    /**
     * What Laravel gives a command's own request: this browser name together with this address. The
     * name alone proves nothing, because every visitor chooses their own.
     */
    public const string COMMAND_AGENT = 'Symfony';

    public const string COMMAND_ADDRESS = '127.0.0.1';

    /** The keys that name what the action was done to, the first one present wins. */
    private const array TARGET_KEYS = ['hostname', 'name', 'member', 'role'];

    /** The keys shown under "Chi tiết", in this order. */
    private const array DETAIL_KEYS = ['reason', 'minutes', 'why', 'factor', 'provider', 'context', 'hostname', 'role', 'name', 'member', 'was', 'was_status', 'value', 'rows', 'complete', 'confirmed', 'connections_ended', 'password_min', 'tries', 'idle_minutes'];

    /** Values of `why`, `factor`, `provider`, `context`, `confirmed` and `was_status` that have words; any other value is left out. */
    private const array WORDED = [
        'why' => ['left', 'expired', 'replaced', 'logged_out', 'member_ended', 'ended_by', 'another_site', 'another_host', 'staff_lost_right', 'staff_taken_back', 'switched_off', 'site_inactive', 'member_removed'],
        'factor' => ['email_otp', 'totp', 'recovery', 'social', 'passkey', 'passkey_primary'],
        'provider' => ['google', 'facebook', 'microsoft', 'yahoo'],
        'context' => ['after_sign_in'],
        'confirmed' => ['password'],
        'was_status' => ['draft', 'pending', 'rejected'],
    ];

    /** The numbers a change of the sign-in rules names with what each was and is: the words of its field and of its unit on that screen. */
    private const array SIGN_IN_NUMBERS = [
        'password_min' => ['password_min', 'password_unit'],
        'tries' => ['tries', 'tries_unit'],
        'idle_minutes' => ['idle', 'idle_unit'],
    ];

    /** Why an outside application's connection was stopped, in codes: its `reason` has words, where other actions keep what a person wrote. */
    private const array CONNECTION_STOPPED = ['command', 'console'];

    /**
     * @param  array<int, string>  $names  user id => name, for every actor and staff member on the page
     */
    public function __construct(private array $names, private string $brand) {}

    public function isSupport(AuditLog $row): bool
    {
        return $row->getAttribute('impersonator_id') !== null || str_starts_with($row->action, 'support.');
    }

    /** "Lê Hoàng Phúc (Bảo Sơn) thay mặt Nguyễn Ngọc Anh" during support, else the member alone. */
    public function who(AuditLog $row): string
    {
        $member = $this->person($row->getAttribute('actor_id'), $row->getAttribute('actor_label'));
        $staffId = $row->getAttribute('impersonator_id');
        if ($staffId === null) {
            return $member;
        }

        return __('admin.audit.on_behalf', [
            'staff' => $this->person($staffId, $row->getAttribute('impersonator_label')),
            'brand' => $this->brand,
            'member' => $member,
        ]);
    }

    /** The staff member behind a support row, or null. */
    public function staff(AuditLog $row): ?string
    {
        $staffId = $row->getAttribute('impersonator_id');

        return $staffId === null ? null : $this->person($staffId, $row->getAttribute('impersonator_label'));
    }

    public function member(AuditLog $row): string
    {
        return $this->person($row->getAttribute('actor_id'), $row->getAttribute('actor_label'));
    }

    /** The address the action came from, or null: none is known, or the platform did it by itself. */
    public function ip(AuditLog $row): ?string
    {
        $ip = Cast::string($row->getAttribute('ip_address'));

        return $ip === '' || $this->ownWork($row) || $this->byCommand($row) ? null : $ip;
    }

    /** "Chrome · Windows"; "Tự động" for work the system did by itself; "—" when nothing is known. */
    public function device(AuditLog $row): string
    {
        $agent = Cast::string($row->getAttribute('user_agent'));
        if ($agent === '' || $this->byCommand($row) || $this->ownWork($row)) {
            return $this->isSystem($row) ? __('admin.audit.automatic') : '—';
        }

        return DeviceLabel::of($agent) ?? __('admin.audit.device_other');
    }

    /** What the action was done to ("nhakhoatamduc.vn", a role's name, a plan feature…), or '' when the row does not say. */
    public function target(AuditLog $row): string
    {
        // a plan feature is stored by its key; only a known one staff may see is named (an internal plan
        // value never is: FeatureRegistry::listed()), in the reader's language; the key itself is never
        // shown. AuditLogFilter searches by this same name.
        $feature = $row->meta['feature'] ?? null;
        if (is_string($feature) && isset(FeatureRegistry::listed()[$feature])) {
            return PlanFeatureText::name($feature);
        }
        // a month of the log removed ('YYYY-MM'), named as the screen writes months
        $month = self::month($row);
        if ($month !== null) {
            return Cast::string(__('admin.audit.meta.month_target', ['month' => $month]));
        }

        foreach (self::TARGET_KEYS as $key) {
            $value = $row->meta[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return $value;
            }
        }

        // one action on a domain and its www twin; or the spelling chosen to run
        $names = $row->meta['hostnames'] ?? $row->meta['runs'] ?? [];

        return implode(', ', array_filter(is_array($names) ? $names : [$names], is_string(...)));
    }

    /**
     * @return list<array{label: string, value: string}>
     */
    public function details(AuditLog $row): array
    {
        $meta = $row->meta;
        $targetKey = null;
        foreach (self::TARGET_KEYS as $key) {
            if (is_string($meta[$key] ?? null) && trim($meta[$key]) !== '') {
                $targetKey = $key;
                break;
            }
        }

        $details = [];
        foreach (self::DETAIL_KEYS as $key) {
            if ($key === $targetKey || ! array_key_exists($key, $meta)) {
                continue;
            }
            if ($key === 'rows') {
                // the rows a removed month held, or the rows a downloaded file held (the closing row of
                // a download says whether the file is whole); other rows may use the word otherwise
                $label = match (true) {
                    self::month($row) !== null => 'admin.audit.meta.rows',
                    array_key_exists('complete', $meta) => 'admin.audit.meta.rows_file',
                    default => null,
                };
                if ($label !== null && is_int($meta['rows'])) {
                    $details[] = ['label' => Cast::string(__($label)), 'value' => Cast::string(Number::format($meta['rows'], locale: app()->getLocale()))];
                }

                continue;
            }
            if ($key === 'complete') {
                // whether a downloaded file is whole, beside the rows it held
                if (is_bool($meta['complete'])) {
                    $details[] = ['label' => Cast::string(__('admin.audit.meta.complete')), 'value' => Cast::string(__($meta['complete'] ? 'admin.audit.meta.complete_yes' : 'admin.audit.meta.complete_no'))];
                }

                continue;
            }
            if (isset(self::SIGN_IN_NUMBERS[$key])) {
                $was = is_array($meta[$key]) ? ($meta[$key]['from'] ?? null) : null;
                $now = is_array($meta[$key]) ? ($meta[$key]['to'] ?? null) : null;
                if ($row->action === 'platform.security.sign_in_rules' && is_int($was) && is_int($now)) {
                    [$label, $unit] = self::SIGN_IN_NUMBERS[$key];
                    $details[] = [
                        'label' => Cast::string(__('admin.sign_in_rules.'.$label)),
                        'value' => Cast::string(__('admin.audit.meta.from_to', ['from' => $was, 'to' => $now, 'unit' => Cast::string(__('admin.sign_in_rules.'.$unit))])),
                    ];
                }

                continue;
            }
            if ($key === 'reason' && $row->action === 'mcp.connection.stopped') {
                if (in_array($meta['reason'], self::CONNECTION_STOPPED, true)) {
                    $details[] = ['label' => Cast::string(__('admin.audit.meta.reason')), 'value' => Cast::string(__('admin.audit.meta.connection_stopped_'.$meta['reason']))];
                }

                continue;
            }
            $feature = $meta['feature'] ?? null;
            // a limit's number has its unit, as on the plan screens
            $value = in_array($key, ['value', 'was'], true) && is_int($meta[$key]) && is_string($feature)
                && isset(FeatureRegistry::listed()[$feature]) && PlanFeatureText::isLimit($feature)
                ? PlanFeatureText::value($feature, $meta[$key])
                : $this->worded($key, $meta[$key]);
            if ($value !== null) {
                $details[] = ['label' => __('admin.audit.meta.'.$key), 'value' => $value];
            }
        }

        return $details;
    }

    private function worded(string $key, mixed $value): ?string
    {
        if (isset(self::WORDED[$key])) {
            return is_string($value) && in_array($value, self::WORDED[$key], true) ? Cast::string(__('admin.audit.meta.'.$key.'_'.$value)) : null;
        }

        return match (true) {
            $key === 'minutes' && is_int($value) => Cast::string(__('admin.audit.meta.minutes_value', ['n' => $value])),
            is_bool($value) => Cast::string(__($value ? 'admin.audit.meta.on' : 'admin.audit.meta.off')),
            is_string($value) && trim($value) !== '' => $value,
            is_int($value), is_float($value) => (string) $value,
            default => null,
        };
    }

    /** The removed month a row names, as 'MM/YYYY', or null when it names none. */
    private static function month(AuditLog $row): ?string
    {
        $month = $row->meta['month'] ?? null;

        return is_string($month) && AuditMonths::isMonth($month) ? substr($month, 5, 2).'/'.substr($month, 0, 4) : null;
    }

    private function isSystem(AuditLog $row): bool
    {
        return $row->getAttribute('actor_id') === null
            && in_array($row->getAttribute('actor_label'), [null, '', ...self::SYSTEM_LABELS], true);
    }

    /** Written by the platform about its own work: no person, and a label that says so. */
    private function ownWork(AuditLog $row): bool
    {
        return $row->getAttribute('actor_id') === null && in_array($row->getAttribute('actor_label'), self::SYSTEM_LABELS, true);
    }

    /** Written by a command: the address and the browser are the ones Laravel makes up for it. */
    private function byCommand(AuditLog $row): bool
    {
        return $row->getAttribute('user_agent') === self::COMMAND_AGENT && $row->getAttribute('ip_address') === self::COMMAND_ADDRESS;
    }

    private function person(mixed $id, mixed $label): string
    {
        $name = $id === null ? '' : trim($this->names[Cast::int($id)] ?? '');
        if ($name !== '') {
            return $name;
        }
        $label = Cast::string($label);

        return $label === '' || in_array($label, self::SYSTEM_LABELS, true) ? __('admin.audit.system') : $label;
    }
}
