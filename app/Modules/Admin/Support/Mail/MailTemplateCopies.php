<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Mail;

use App\Modules\Admin\Models\MailTemplate;
use App\Modules\Admin\Models\PlatformMailTemplate;
use App\Modules\Tenancy\Context\SiteLocale;

/**
 * Which templates are worded in which language, as read at one moment: the website's own copies, the
 * platform's, and the wording in code (one query for each of the first two, no text read).
 */
final readonly class MailTemplateCopies
{
    /**
     * @param  array<string, array<string, true>>  $site
     * @param  array<string, array<string, true>>  $platform
     */
    private function __construct(
        private array $site,
        private array $platform,
        private string $default,
        private MailTemplateDefaults $defaults,
    ) {}

    /** The copies of every template, or of one, for the current website. */
    public static function read(?string $key = null): self
    {
        $site = [];
        foreach (MailTemplate::query()->when($key !== null, fn ($q) => $q->where('template_key', $key))->get(['template_key', 'locale']) as $row) {
            $site[$row->template_key][$row->locale] = true;
        }
        $platform = [];
        foreach (PlatformMailTemplate::query()->when($key !== null, fn ($q) => $q->where('template_key', $key))->get(['template_key', 'locale']) as $row) {
            $platform[$row->template_key][$row->locale] = true;
        }

        return new self($site, $platform, app(SiteLocale::class)->default(), app(MailTemplateDefaults::class));
    }

    /** The website holds a copy of its own of this template in this language. */
    public function own(string $key, string $code): bool
    {
        return MailTemplateCatalog::editable($key) && isset($this->site[$key][$code]);
    }

    /** The website holds a copy of its own of this template, in any language. */
    public function edited(string $key): bool
    {
        return MailTemplateCatalog::editable($key) && isset($this->site[$key]);
    }

    /**
     * Whether a template's mail in a language is worded in that language: a copy in it, or the wording
     * in code while no copy in the website's default language goes before it (MailTemplates::stored).
     */
    public function has(string $key, string $code): bool
    {
        $siteTier = MailTemplateCatalog::editable($key);
        if (($siteTier && isset($this->site[$key][$code])) || isset($this->platform[$key][$code])) {
            return true;
        }
        $fallback = $code !== $this->default
            && (($siteTier && isset($this->site[$key][$this->default])) || isset($this->platform[$key][$this->default]));

        return ! $fallback && $this->defaults->has($key, $code);
    }
}
