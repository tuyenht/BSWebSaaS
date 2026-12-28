<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\EntryCap;
use App\Modules\Cms\Support\EntryReviewReach;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Support\SectionWrites;
use App\Modules\Identity\Models\User;
use App\Modules\Rbac\Support\PlatformAccess;
use App\Modules\Shared\Ai\AiGateway;
use App\Modules\Shared\Ai\AiTask;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Tenancy\Entitlement\PlanWrites;
use App\Modules\Tenancy\Entitlement\TrialRules;
use App\Modules\Tenancy\Registry\FeatureRegistry;
use Illuminate\Support\Facades\Gate;

/**
 * Whether AI may write or edit the text of a post or page for a person: the one rule of the writer
 * (AiPostDrafts) and of the runs over a text (AiTextRuns), asked at the start, before every step and before a
 * text goes into the form. Answers are closed codes, null for yes. Runs in the current site's tenant context.
 * Holds no state.
 */
final readonly class AiEntryRights
{
    /** The feature of the plan that gives both. */
    public const string FEATURE = 'ai.write_post';

    public function __construct(
        private Entitlement $entitlement,
        private SectionResolver $sections,
        private SiteLocale $locales,
        private SectionWrites $writes,
        private EntryCap $cap,
        private TrialRules $trial,
        private SaveEntryDraft $saves,
        private CategoryScopes $scopes,
    ) {}

    /**
     * Drop what this request or job remembers of the website's plan, sections, languages and people, so that the
     * next AiEntryRights the container makes reads it again: a job asks once more after a call of some minutes.
     */
    public static function forgetWhatIsRemembered(): void
    {
        app(PlatformAccess::class)->forgetMemo();
        foreach ([Entitlement::class, PlanWrites::class, SiteLocale::class, SectionResolver::class, CategoryScopes::class, EntryReviewReach::class] as $remembers) {
            app()->forgetInstance($remembers);
        }
    }

    /**
     * Why $user may not have AI do $task on the entry (null $entryId: a post not saved yet) in $locale.
     *
     * @param  list<string>  $types  the entry types the caller takes
     */
    public function refusal(AiTask $task, User $user, ?int $entryId, ?string $locale = null, array $types = ['post']): ?string
    {
        $why = $this->siteRefusal($task);
        if ($why !== null) {
            return $why;
        }
        $entry = self::entry($entryId);

        return $entryId !== null && $entry === null ? 'right' : $this->entryRefusal($user, $entry, $locale, $types);
    }

    /** The part of refusal() that is the same for every entry of the website; no entry is read. */
    public function siteRefusal(AiTask $task): ?string
    {
        return match (true) {
            ! AiGateway::enabled($task) => 'off',
            $this->entitlement->siteStatus() !== 'active' => 'site',
            ! $this->entitlement->featureEnabled(self::FEATURE) => 'plan',
            default => null,
        };
    }

    /**
     * The rest of refusal(), for the entry a screen has read already (null: a post not saved yet).
     *
     * @param  list<string>  $types
     */
    public function entryRefusal(User $user, ?Entry $entry, ?string $locale = null, array $types = ['post']): ?string
    {
        return $this->editRefusalOf($user, $entry, $types)
            ?? ($locale !== null && ! $this->locales->isEnabled($locale) ? 'language' : $this->textRefusal($user, $entry));
    }

    /**
     * Why what AI made for the entry is not shown to the person: the entry's own rights and section only.
     *
     * @param  list<string>  $types
     */
    public function editRefusal(User $user, ?int $entryId, array $types = ['post']): ?string
    {
        $entry = self::entry($entryId);

        return $entryId !== null && $entry === null ? 'right' : $this->editRefusalOf($user, $entry, $types);
    }

    /** editRefusal(), for the post a screen has read already (null: a post not saved yet). */
    public function entryEditRefusal(User $user, ?Entry $entry): ?string
    {
        return $this->editRefusalOf($user, $entry, ['post']);
    }

    /**
     * Why the category (its ulid) a form holds now, not stored yet, takes no text of the writer, as a sentence:
     * outside the person's categories, gone, the legal documents', or in a section the plan does not give. Null:
     * it takes it, or $entry, saved already, is filed anew nowhere.
     */
    public function filingRefusal(User $user, ?Entry $entry, ?string $category): ?string
    {
        if ($category === null) {
            return $entry !== null || $this->scopes->coversId($user, null) ? null : $this->scopes->refusal($user);
        }
        $chosen = Taxonomy::query()->where('vocabulary', 'post_cat')->where('ulid', $category)->first();
        if ($chosen === null) {
            return AiPostDrafts::sentence('category');
        }
        if (! $this->scopes->coversId($user, $chosen->id)) {
            return $this->scopes->refusal($user);
        }
        if (($this->sections->forCategory($chosen)['key'] ?? null) === LegalDocumentSection::KEY) {
            return AiPostDrafts::sentence('legal');
        }

        return $this->writes->filingRefusal($entry, [$chosen->id]);
    }

    /**
     * Why the post takes no text now: a new one has no place left in the plan; a saved one is locked by its
     * schedule, is in a section the plan lets be read only, or its change waits for review. Asked before words
     * are spent and before a text goes into the form, never to show or clear a draft.
     */
    private function textRefusal(User $user, ?Entry $entry): ?string
    {
        if ($entry === null) {
            $most = $this->trial->entriesMax();

            // no lock: the save that takes the place counts again under it
            return $most < FeatureRegistry::LIMIT_MAX && $this->cap->held($most) >= $most ? 'room' : null;
        }

        return $this->saves->scheduleLock($entry, $user) ?? match (true) {
            $this->writes->refusal($entry) !== null => 'section',
            $this->saves->changeLocked($entry, $user) => 'change_locked',
            default => null,
        };
    }

    /** @param  list<string>  $types */
    private function editRefusalOf(User $user, ?Entry $entry, array $types): ?string
    {
        if ($entry === null) {
            return Gate::forUser($user)->allows('create', Entry::class) ? null : 'right';
        }
        if (! in_array($entry->type, $types, true) || ! Gate::forUser($user)->allows('update', $entry)) {
            return 'right';
        }

        return ($this->sections->forEntry($entry)['key'] ?? null) === LegalDocumentSection::KEY ? 'legal' : null;
    }

    private static function entry(?int $id): ?Entry
    {
        return $id === null ? null : Entry::query()->whereKey($id)->first();   // none in the Trash
    }
}
