<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

use App\Modules\Admin\Models\MailTemplate;
use App\Modules\Admin\Support\SettingsRepository;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Tenancy\Context\CurrentSite;

/**
 * Writes the current website's templates: its edited copies (mail_templates, one row per template and
 * language, through the website's scope and RLS), its on/off switches, and which copies an AI wrote that
 * nobody saved since. Each write of a copy sets or clears that mark with it (the copy first, then the
 * setting: every writer takes the two in this order). The caller has checked the template, the language
 * and the text (Livewire EmailTemplates); this keeps the rows' shape.
 */
final class MailTemplateStore
{
    public function __construct(
        private readonly CurrentSite $current,
        private readonly SettingsRepository $settings,
    ) {}

    /** One template in one language, cleaned already: written over what is stored (one statement). */
    public function put(string $key, string $locale, string $subject, string $body): void
    {
        $now = now();
        MailTemplate::query()->upsert(
            [['site_id' => $this->current->id(), 'template_key' => $key, 'locale' => $locale, 'subject' => $subject, 'body' => $body, 'created_at' => $now, 'updated_at' => $now]],
            ['site_id', 'template_key', 'locale'],
            ['subject', 'body', 'updated_at'],
        );
        $this->mark($key, $locale, false);
    }

    /**
     * One template in one language, only while the website has no copy of it: false when it has (left as it
     * is). $ai: an AI wrote words of it, so it is marked until someone saves it.
     */
    public function add(string $key, string $locale, string $subject, string $body, bool $ai): bool
    {
        $now = now();
        $added = MailTemplate::query()->insertOrIgnore(
            [['site_id' => $this->current->id(), 'template_key' => $key, 'locale' => $locale, 'subject' => $subject, 'body' => $body, 'created_at' => $now, 'updated_at' => $now]],
        ) === 1;
        if ($added) {
            $this->mark($key, $locale, $ai);
        }

        return $added;
    }

    /** «Về mẫu gốc»: the template's copies in every language go; the number removed. */
    public function forget(string $key): int
    {
        return $this->forgetAll([$key]);
    }

    /**
     * «Về mẫu gốc tất cả»: the copies of the templates the website sees (all of them without a list).
     *
     * Two statements, in the request's transaction: a translation being written holds its source's row
     * until it commits (MailTemplateAiRun::write), so taking the rows first waits for it, and the DELETE,
     * which reads anew, sees the copy it added. One DELETE alone would wait too, then leave that copy.
     *
     * @param  list<string>|null  $keys
     */
    public function forgetAll(?array $keys = null): int
    {
        $copies = fn () => MailTemplate::query()->when($keys !== null, fn ($q) => $q->whereIn('template_key', $keys));
        $copies()->orderBy('id')->lockForUpdate()->pluck('id');

        $removed = Cast::int($copies()->delete());
        $this->keepMarks(static fn (array $marks): array => $keys === null ? [] : array_diff_key($marks, array_flip($keys)));

        return $removed;
    }

    /** A switch: the template goes on the website's off list, or comes off it. */
    public function setOff(string $key, bool $off): void
    {
        $this->change(static function (?array $value) use ($key, $off): array {
            $list = array_values(array_filter(Cast::arr($value['off'] ?? null), static fn (mixed $k): bool => is_string($k) && $k !== $key && MailTemplateCatalog::switchable($k)));
            if ($off) {
                $list[] = $key;
            }

            return [...($value ?? []), 'off' => $list];
        });
    }

    /** The copy in this language was written by an AI ($ai), or by someone. */
    private function mark(string $key, string $locale, bool $ai): void
    {
        $this->keepMarks(static function (array $marks) use ($key, $locale, $ai): array {
            $codes = array_values(array_diff($marks[$key] ?? [], [$locale]));
            if ($ai) {
                $codes[] = $locale;
            }
            unset($marks[$key]);

            return $codes === [] ? $marks : [...$marks, $key => $codes];
        });
    }

    /**
     * Changes the marks, under the setting's row lock; writes nothing when they stay as they are.
     *
     * @param  callable(array<string, list<string>>): array<string, list<string>>  $change
     */
    private function keepMarks(callable $change): void
    {
        $this->change(static function (?array $value) use ($change): ?array {
            $before = MailTemplates::marks($value);
            $after = $change($before);

            return $after === $before ? null : [...($value ?? []), 'ai' => $after];
        });
    }

    /**
     * Every write of the setting. Only the admin and the mailer read it: no page a visitor sees changes, so
     * nothing is purged at the edge (site_settings is a public table to the purge hook).
     *
     * @param  callable(array<string, mixed>|null): (array<string, mixed>|null)  $change
     */
    private function change(callable $change): void
    {
        $written = app(EdgeCachePause::class)->during(fn (): ?array => $this->settings->change('email', 'templates', $change));
        if ($written !== null) {
            app(MailTemplates::class)->forgetFlags();
        }
    }
}
