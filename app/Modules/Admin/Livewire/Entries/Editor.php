<?php

namespace App\Modules\Admin\Livewire\Entries;

use App\Modules\Admin\Livewire\Concerns\AppliesPageTemplates;
use App\Modules\Admin\Livewire\Concerns\EditsBlockList;
use App\Modules\Admin\Livewire\Concerns\EditsButtonActions;
use App\Modules\Admin\Livewire\Concerns\EditsJobCard;
use App\Modules\Admin\Livewire\Concerns\EditsLegalDocument;
use App\Modules\Admin\Livewire\Concerns\EditsPageFrame;
use App\Modules\Admin\Livewire\Concerns\EditsPageOrder;
use App\Modules\Admin\Livewire\Concerns\EditsPendingChange;
use App\Modules\Admin\Livewire\Concerns\MovesPostToSection;
use App\Modules\Admin\Livewire\Concerns\PlacesSharedBlocks;
use App\Modules\Admin\Livewire\Concerns\PutsAiDraftIntoForm;
use App\Modules\Admin\Livewire\Concerns\SaysTryAgain;
use App\Modules\Admin\Livewire\Concerns\ShowsEntryRevisions;
use App\Modules\Admin\Livewire\Concerns\StartsPageFromTemplate;
use App\Modules\Admin\Livewire\Concerns\SuggestsSeoInWriter;
use App\Modules\Admin\Livewire\Concerns\SuggestsSeoPair;
use App\Modules\Admin\Livewire\Concerns\TranslatesPageCode;
use App\Modules\Admin\Livewire\Concerns\TranslatesWithAi;
use App\Modules\Admin\Livewire\Concerns\UpgradesTextWithAi;
use App\Modules\Admin\Livewire\Concerns\WithMediaLibraryPicker;
use App\Modules\Admin\Navigation\MenuPlace;
use App\Modules\Admin\Support\Ai\AiTranslatable;
use App\Modules\Admin\Support\Builder\ClientLayout;
use App\Modules\Admin\Support\Builder\PreflightPanel;
use App\Modules\Admin\Support\Categories\CategorySections;
use App\Modules\Admin\Support\Entries\EntryAiTranslation;
use App\Modules\Admin\Support\Entries\EntryLangStates;
use App\Modules\Admin\Support\Entries\EntryRefusal;
use App\Modules\Admin\Support\Entries\EntrySeoSource;
use App\Modules\Admin\Support\Entries\PageFrameNames;
use App\Modules\Admin\Support\Entries\PageKindNames;
use App\Modules\Admin\Support\Entries\PageMoveWords;
use App\Modules\Admin\Support\Entries\PageParentChoices;
use App\Modules\Admin\Support\Entries\PostCategoryChoices;
use App\Modules\Admin\Support\Entries\ScheduleInput;
use App\Modules\Admin\Support\Entries\SharedBlockPicker;
use App\Modules\Admin\Support\EntryProseBody;
use App\Modules\Admin\Support\Guide\EditorGuide;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Admin\Support\LangName;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\SectionWords;
use App\Modules\Admin\Support\SeoFields;
use App\Modules\Admin\Support\UpgradeInvitation;
use App\Modules\Cms\Actions\ApplyEntryWorkflowTransition;
use App\Modules\Cms\Actions\ApproveEntryForLater;
use App\Modules\Cms\Actions\ChangeEntryExpiry;
use App\Modules\Cms\Actions\MovePage;
use App\Modules\Cms\Actions\PublishEntry;
use App\Modules\Cms\Actions\RecordEntryRevision;
use App\Modules\Cms\Actions\SaveEntryDraft;
use App\Modules\Cms\Actions\Taxonomies\CreateTaxonomy;
use App\Modules\Cms\Actions\TransitionEntryStatus;
use App\Modules\Cms\Data\TaxonomyData;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Enums\PageKind;
use App\Modules\Cms\Enums\RevisionKind;
use App\Modules\Cms\Exceptions\EntryDraftRejectedException;
use App\Modules\Cms\Exceptions\EntryNotGovernedException;
use App\Modules\Cms\Exceptions\ExpiredContentException;
use App\Modules\Cms\Exceptions\HomePageLockedException;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\PageMoveRejectedException;
use App\Modules\Cms\Exceptions\PublishBlockedException;
use App\Modules\Cms\Exceptions\RouteConflictException;
use App\Modules\Cms\Exceptions\SchedulePastException;
use App\Modules\Cms\Exceptions\SectionReadOnlyException;
use App\Modules\Cms\Exceptions\TaxonomyChangeRejectedException;
use App\Modules\Cms\Exceptions\WorkflowGovernedException;
use App\Modules\Cms\Models\ContentBlock;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\EntryDraft;
use App\Modules\Cms\Models\EntryTranslation;
use App\Modules\Cms\Models\SiteRoute;
use App\Modules\Cms\Models\Taxonomy;
use App\Modules\Cms\Models\TaxonomyTranslation;
use App\Modules\Cms\Queries\EntryRevisions;
use App\Modules\Cms\Queries\PublishChecklist;
use App\Modules\Cms\Routing\PathBuilder;
use App\Modules\Cms\Routing\SectionResolver;
use App\Modules\Cms\Support\AnchorHost;
use App\Modules\Cms\Support\BlockIds;
use App\Modules\Cms\Support\CategoryItemCounts;
use App\Modules\Cms\Support\CategoryScopes;
use App\Modules\Cms\Support\DisplayDate;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\EntryBlockMediaReconciler;
use App\Modules\Cms\Support\EntryCap;
use App\Modules\Cms\Support\EntryCategoryWriter;
use App\Modules\Cms\Support\EntryCover;
use App\Modules\Cms\Support\EntryCoverWords;
use App\Modules\Cms\Support\EntryMark;
use App\Modules\Cms\Support\EntryShareImage;
use App\Modules\Cms\Support\EntryTags;
use App\Modules\Cms\Support\EntryWorkflowResolver;
use App\Modules\Cms\Support\HomePages;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Support\PageCap;
use App\Modules\Cms\Support\PageRules;
use App\Modules\Cms\Support\ScheduledSubPages;
use App\Modules\Cms\Support\SectionWrites;
use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Cms\Support\TranslationStatus;
use App\Modules\Cms\Taxonomy\TaxonomyRules;
use App\Modules\Cms\Validation\DisplayDateNotAfterToday;
use App\Modules\Cms\Validation\EntryContentRules;
use App\Modules\Cms\Validation\ExpiryTime;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Identity\Models\User;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Media\Support\MediaRefs;
use App\Modules\Shared\Ai\SeoSource;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Shared\Support\Slugger;
use App\Modules\Tenancy\Context\ContentSections;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Tenancy\Models\ContentSection;
use App\Modules\Theme\Components\BlockLists;
use App\Modules\Theme\Components\BlockReference;
use App\Modules\Theme\Components\ComponentRegistry;
use App\Modules\Theme\Components\HiddenBlocks;
use App\Modules\Theme\Components\SlideButtons;
use App\Modules\Theme\Rendering\PageFrame;
use App\Modules\Theme\Rendering\TemplateCatalog;
use App\Modules\Workflow\Exceptions\InvalidTransitionException;
use App\Modules\Workflow\Models\Workflow;
use App\Modules\Workflow\Models\WorkflowState;
use App\Modules\Workflow\Models\WorkflowTransition;
use App\Modules\Workflow\Services\WorkflowEngine;
use App\Modules\Workflow\Services\WorkflowTrail;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Js;
use Illuminate\Support\MessageBag;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;
use Throwable;

/**
 * The content editor for both entry types — a `page` (flat URL) and a `post` (URL prefixed by
 * its primary category, so posts need a category picker). The type is resolved server-side
 * (from the content_section on create, from the entry on edit) and #[Locked] so the client
 * can't flip it. One body, two editors (ADR-19, EntryProseBody): a body that is empty, ONE
 * formatted-text block or only text blocks of one look is written in the rich editor
 * («Soạn thảo», `bodyHtml`; several blocks are converted when it opens, and the first save
 * keeps a revision of the old body), a page's led by its page band kept as it is (`proseHead`);
 * any other body is a page layout edited block by block over
 * the shared ComponentRegistry («Trình dựng»: add / reorder / remove / edit props). Save
 * persists a draft + its Page-JSON body (validated against the registry allow-list —
 * ValidPageJson; every html prop sanitized by the body's cast); Publish runs the Tầng-1
 * workflow (PublishEntry). Every mutation authorizes through EntryPolicy. The entry is
 * addressed by ulid, never its raw id.
 *
 * Where an ACTIVE workflow governs the post's section (design.md §15.4 tier-2), the Publish
 * button gives way to the "Trạng thái duyệt" block: the flow's stages, the transitions the
 * engine allows this user, a mandatory-note hand-off, and the approval trail. Which flow
 * applies follows the PICKED category — so an unsaved post already shows the right block and
 * a transition persists it first, the same way Publish does.
 */
#[Layout('admin::layouts.app')]
final class Editor extends Component
{
    use AppliesPageTemplates;
    use AuthorizesRequests;
    use EditsBlockList;
    use EditsButtonActions;
    use EditsJobCard;
    use EditsLegalDocument;
    use EditsPageFrame;
    use EditsPageOrder;
    use EditsPendingChange;
    use MovesPostToSection;
    use PlacesSharedBlocks;
    use PutsAiDraftIntoForm;
    use SaysTryAgain;
    use ShowsEntryRevisions;
    use StartsPageFromTemplate;
    use SuggestsSeoInWriter;
    use SuggestsSeoPair;
    use TranslatesPageCode;
    use TranslatesWithAi;
    use UpgradesTextWithAi;
    use WithMediaLibraryPicker;

    /** How many trail rows the block shows before "Xem thêm" (design: 3, +3 per load). */
    private const int TRAIL_PAGE = 3;

    /** A ulid as the site writes one (Crockford base 32, any case): a cover named otherwise is never looked up. */
    private const string ULID_SHAPE = '/\A[0-9A-HJKMNP-TV-Z]{26}\z/i';

    /**
     * Cap on the "Giao cho" list. It rides inside the Livewire snapshot of every governed
     * render, so an unbounded team would grow the payload without bound (ADR-18: paginate
     * everything). A site whose approving team is larger than this needs a picker with search,
     * not a longer <select>.
     */
    private const int ASSIGNEE_LIMIT = 50;

    /**
     * The fields the save state and the leave dialog count against the saved entry. The block list
     * is counted apart (blocksChanged): the browser cannot write it the way the server does.
     */
    public const array TRACKED = ['title', 'slug', 'excerpt', 'bodyHtml', 'seoTitle', 'seoDescription', 'focusKeyword', 'categoryIds', 'coverUlid', 'coverAlt', 'shareUlid', 'parentUlid', 'pageOrder', 'pageKind', 'pageFrame', 'scheduleAt', 'statusTo', 'templateKey', 'displayDate', 'tags', 'expiresAt', 'jobFacts', 'jobDeadline', 'jobDeadlineAccent', 'jobBadge', 'legalNumber', 'legalIssued', 'legalEffective', 'legalIssuer', 'legalValidity', 'legalFiles'];

    /** Which entry is being edited — server-resolved (mount/persist); never client-set. */
    #[Locked]
    public ?string $ulid = null;

    /** Entry type (page|post); server-resolved, never client-set. */
    #[Locked]
    public string $type = 'page';

    /** Server-resolved from the site's default locale; never client-set. */
    #[Locked]
    public string $locale = 'vi';

    public string $title = '';

    public string $slug = '';

    /** The short excerpt of this language (news cards, category pages; the Google description's fallback). */
    public string $excerpt = '';

    /** The title Google shows for this language; empty = the page title. */
    public string $seoTitle = '';

    /** The description Google shows for this language; empty = the excerpt. */
    public string $seoDescription = '';

    /** Whether the site writes in more than one language (the per-language fields then carry its code). */
    #[Locked]
    public bool $multiLocale = false;

    /**
     * The language bar of a saved entry on a site with more than one language (LangBar): one item per
     * enabled language, read in one query when the editor opens and again after each save. Empty: no bar.
     *
     * @var list<array{code: string, label: string, kind: string, done: int, total: int, href: string, current: bool, source: bool, public: bool, live: bool}>
     */
    #[Locked]
    public array $langBar = [];

    /** No bar (a one-language site): the entry is published, its one version is not. */
    #[Locked]
    public bool $soleVersionOff = false;

    /**
     * Whether the full-screen builder is open (openBuilder / closeBuilder, or an address with ?builder=1):
     * only then is every block's form drawn a second time in its right panel, so an editor that never
     * opens it draws each form once.
     */
    #[Locked]
    public bool $builderOpen = false;

    /**
     * What the browser already shows under «Kiểm tra trước khi đăng» (a print of its items), so an answer
     * that changes none of them carries none of them; empty while no list is on the screen.
     */
    #[Locked]
    public string $preflightShown = '';

    private string $preflightDrawn = '';

    /**
     * How many changes of the layout were refused in «Trình dựng» (refuseBlocks): the reason shown over
     * the page is drawn anew for each, so a second refusal for the same reason shows again after the
     * first one was closed.
     */
    #[Locked]
    public int $blocksNote = 0;

    /**
     * Primary category id (posts only; index 0 of entry_taxonomies drives the URL): the first of
     * categoryIds, kept in step with it. Set on its own (the earlier one-category picker), it files
     * the post under that one category alone.
     */
    public ?int $categoryId = null;

    /**
     * Every category the post is filed under, its main one («Chuyên mục chính») first — the pivot's
     * positions 0..n-1. Changed only by the card's boxes, its «Chuyên mục chính» choice and its
     * «Thêm chuyên mục mới» (toggleCategory, setMainCategory, addCategory), never by the browser.
     * A section's own category at the front means no category is ticked: the post shows only on
     * the section's page.
     *
     * @var list<int>
     */
    #[Locked]
    public array $categoryIds = [];

    /**
     * The Google preview's address around the slug (SeoFields::address): built on mount and again
     * when the category changes, finished in the browser as the slug is typed. Server data.
     *
     * @var array{base: string, home: string|null, homeSlug: string}
     */
    #[Locked]
    public array $address = ['base' => '', 'home' => null, 'homeSlug' => PathBuilder::HOME_SLUG];

    /** The site's primary domain, kept from the first request for the address above. */
    #[Locked]
    public string $addressHost = '';

    /**
     * Featured/OG image: the ulid of the picked picture of this site's library, stored as the row's id
     * in entries.cover_media_id (the save resolves it, FOR KEY SHARE, and drops the old
     * meta.image_url). Locked: only a pick from this site's library (pickedSingleImage), «Bỏ ảnh», its
     * «Hoàn tác», a copy kept on this device (checked) and the server's own loads write it, so a value
     * typed into the wire never reaches the save. '' = no picture of the library (none, or a glyph,
     * an outside address or a file in the Trash, kept as stored while the form leaves the cover alone).
     */
    #[Locked]
    public string $coverUlid = '';

    /** The cover was changed in this form since it was loaded or saved (a pick, «Bỏ ảnh», «Hoàn tác», a kept copy). */
    #[Locked]
    public bool $coverTouched = false;

    /**
     * Set on every open: a form opened before covers were named by their row has it false and holds
     * its cover in coverImageKey (a storage key), taken once as its row's ulid (hydrate).
     */
    #[Locked]
    public bool $coverById = false;

    /** The old form's cover (a storage key); only a form opened before covers were named by their row holds one. */
    #[Locked]
    public string $coverImageKey = '';

    /** The cover's library row read in this request (the open reads it, the card draws it): one read. */
    private ?Media $coverRow = null;

    /** The stored entry «Dịch bằng AI» fills, read once per request (aiItem). */
    private ?Entry $aiEntry = null;

    /** Nobody else changed the stored cover since this form read it: set by persist(), read by the held save too. */
    private bool $coverStoredSame = true;

    /**
     * «Mô tả ảnh»: this language's words for the featured image (entry_translations.cover_alt), what
     * Google and a screen reader take from it; empty = the picture's own words, then the title.
     */
    public string $coverAlt = '';

    /**
     * «Ảnh chia sẻ» (the Google card, designs 07 and 05): the ulid of the picture of this site's library a link
     * shared on social networks shows in place of the cover, stored as the row's id in the default language's
     * entry_translations.og_image_id. One for every language: changed in the website's default language only;
     * another language shows the default language's (the storefront falls back to it too). Locked: only a pick
     * from this site's library (pickedSingleImage), «Dùng lại ảnh đại diện», a copy kept on this device
     * (checked) and the server's own loads write it. '' = none: the cover stands in.
     */
    #[Locked]
    public string $shareUlid = '';

    /** The share picture was changed in this form since it was loaded or saved: only then does a save write it. */
    #[Locked]
    public bool $shareTouched = false;

    /** The open «Chọn ảnh» picks the share picture (openSharePicker), not the cover. */
    #[Locked]
    public bool $sharePick = false;

    /** The share picture's library row read in this request (the open reads it, the card draws it): one read. */
    private ?Media $shareRow = null;

    /**
     * What this save writes of the share picture onto the default language's text (shareToStore), set before
     * the held save reads it: nothing, or og_image_id.
     *
     * @var array{og_image_id?: int|null}
     */
    private array $shareWrite = [];

    /**
     * «Từ khóa muốn lên top»: the words this language of the page should be found by
     * (entry_translations.focus_keyword). The editor's own note: the website never shows it.
     */
    public string $focusKeyword = '';

    /**
     * «Mẫu hiển thị» of a post (board 07 «Thuộc tính bài»): '' = the look its category gives it, else one
     * of the post variants (TemplateCatalog::ROLE_POST_VARIANT). One value for every language.
     */
    public string $templateKey = '';

    /**
     * «Loại trang» of a page (board 07 «Thuộc tính trang»): one of the PageKind values, the form's own
     * reading of a stored null being «Trang thường» (or «Trang chủ» on the Home page). '' on a post, and
     * on a form opened before the field existed: a save then leaves the stored kind as it is. One value
     * for every language. Client-set; judged as it arrives (updatedPageKind) and again by the save.
     */
    public string $pageKind = '';

    /** The kind the form opened with (the pending change's when it holds one): a save writes the kind only when the pick differs. */
    #[Locked]
    public string $pageKindLoaded = '';

    /** The kind before the pick being judged, in this request only (updatedPageKind puts a refused pick back). */
    private string $pageKindBefore = '';

    /**
     * «Ngày đăng hiện trên bài»: the day (Y-m-d, in the website's zone) the post shows as published on
     * its page and its cards; '' = the real publish day (DisplayDate). One value for every language.
     */
    public string $displayDate = '';

    /** The shown day as stored when the form opened: a save that leaves it as it is never has it refused. */
    #[Locked]
    public string $storedDisplayDate = '';

    /** «Gỡ khỏi website lúc» (board 07, the «Đăng» card): the end time in the website's clock (ExpiryTime::FORMAT); '' = it stays. */
    public string $expiresAt = '';

    /** The end time as stored when the form opened or last saved: an unchanged one is never judged again. */
    #[Locked]
    public string $expiresLoaded = '';

    /** The real publish day (d/m/Y, the website's clock) for the «Ngày đăng» line of the «Đăng» card; '' before a first publish. */
    #[Locked]
    public string $publishedDay = '';

    /** The «Đăng» card's own message («Đã bỏ giờ gỡ», «Đã dùng lại ngày đăng thật»); «Hoàn tác» puts formUndo back. */
    public string $formToast = '';

    public int $formToastSeq = 0;

    /** @var array{field: string, value: string}|null */
    #[Locked]
    public ?array $formUndo = null;

    /**
     * «Thẻ» (board 07): the post's tags named in this language, in order (EntryTags). Added with
     * addTag() and taken out with removeTag(); a name no tag has yet makes a tag on save. The tags
     * named in other languages only are not in the list and stay as they are.
     *
     * @var list<string>
     */
    public array $tags = [];

    /**
     * The post's tags in this language as this form last read them (mount, a save): what a save
     * compares the form's tags with, so it files only the tags the member added or took out since
     * (EntryTags::apply) and never undoes a tag another save filed meanwhile. Server-set only.
     *
     * @var list<string>
     */
    #[Locked]
    public array $tagsLoaded = [];

    /** What is typed in the «Thẻ» card's box, not added yet. */
    public string $tagDraft = '';

    /**
     * Whether this form loaded «Mẫu hiển thị» and «Ngày đăng hiện trên bài» (set on every mount). A form
     * opened before they existed comes back from its snapshot without them, its two fields empty: its
     * save then leaves both as stored instead of clearing a look or a day set since.
     */
    #[Locked]
    public bool $postPropsRead = false;

    /**
     * The message under the form after a cover pick or «Bỏ ảnh» (components/toast): its words and its
     * counter (a new number for every message, so a timer only closes its own).
     */
    #[Locked]
    public string $coverToast = '';

    #[Locked]
    public int $coverToastSeq = 0;

    /**
     * What «Hoàn tác» on «Đã gỡ ảnh đại diện» puts back: the picture and this language's words for it.
     *
     * A message shown before covers were named by their row holds the picture's `key` instead.
     *
     * @var array{ulid?: string, key?: string, alt: string}|null
     */
    #[Locked]
    public ?array $coverUndo = null;

    /** @var list<array<string, mixed>> */
    public array $blocks = [];

    /**
     * The «Soạn thảo» document while the body is written as one (`prose`): HTML in the editor's
     * form, pictures by address and never by id (EntryProseBody); '' for a layout body.
     */
    public string $bodyHtml = '';

    /**
     * The block id the written body has as a block, once the page turns from one into the other ('' for
     * none): the words being written meanwhile follow their text (admin-area-words.js). Never saved.
     */
    #[Locked]
    public string $proseId = '';

    /** The body is written as one document (rich editor); false for a page layout edited block by block. */
    #[Locked]
    public bool $prose = true;

    /**
     * The look props the document's block carries (kept as they are on save; the look panel is the builder's).
     *
     * @var array<string, mixed>
     */
    #[Locked]
    public array $proseLook = [];

    /**
     * The page band a text-only page's written body is led by (EntryProseBody `head`), kept as it is: the
     * first row of «Trình dựng», stored in front of the document; null when there is none.
     *
     * @var array<string, mixed>|null
     */
    #[Locked]
    public ?array $proseHead = null;

    /** This language's body was older plain-text blocks shown converted: the first save keeps a revision of it. */
    #[Locked]
    public bool $converted = false;

    #[Locked]
    public ?string $status = null;

    /**
     * The tracked values as last saved (Editor::tracked); the browser counts its changes against them.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $saved = [];

    /** 1 while the block list differs from the saved one (drawn by the server, added to the browser's count). */
    #[Locked]
    public int $blocksChanged = 0;

    /** When this entry was last saved (ISO, UTC); null for one never saved. */
    #[Locked]
    public ?string $savedAt = null;

    /**
     * What was stored, field by field, when this form was loaded or last saved: a fingerprint of
     * every value a save writes (this language's title, slug, body, excerpt and Google fields; the
     * shared cover; a post's main category). A save compares it with what is stored by then, after
     * taking the entry's row lock: a difference means someone else saved meanwhile, and the save
     * stops and asks (askBeforeOverwrite). Writes that change none of these values (a status
     * change, a category moved or renamed, a view count) bump `updated_at` but never this. Empty
     * for an entry not saved yet.
     *
     * @var array<string, string>
     */
    #[Locked]
    public array $storedPrint = [];

    /**
     * The mark of what was stored when this form was loaded or last saved (EntryMark): a beat that answers
     * another one means something was written since. Null for an entry not saved yet.
     */
    #[Locked]
    public ?string $storedMark = null;

    /** When the form was loaded or last saved (ISO, UTC): who saved after it is read off the history. */
    #[Locked]
    public ?string $loadedAt = null;

    /**
     * The question «… vừa được … lưu lúc …» while it is open: its words, the fields that differ (this
     * form's value and the one just saved), the save it stopped, and the stored fingerprint it showed.
     *
     * @var array{title: string, line: string, name: string|null, rows: list<array{label: string, mine: string, theirs: string}>, action: string, transition: string|null, print: array<string, string>}|null
     */
    #[Locked]
    public ?array $stale = null;

    /**
     * «Giữ bản của tôi»: the stored fingerprint the member saw in the question and chose to write
     * over. The next save may replace exactly that version; a newer one asks again.
     *
     * @var array<string, string>|null
     */
    #[Locked]
    public ?array $overwrite = null;

    /** The last save asked for was refused for a field to fix (the save state says so until the next one). */
    #[Locked]
    public bool $saveFailed = false;

    /** The content section whose list this entry belongs to (the crumb and "Quay lại" go there). */
    #[Locked]
    public ?string $sectionKey = null;

    /**
     * A stored post whose main category no section is built on: it is listed under the site's first
     * post section (sectionKey), and the categories no section is built on count as its own too, so
     * the card keeps offering what it was filed under.
     */
    #[Locked]
    public bool $looseHome = false;

    /** The member may publish this entry (the publish right and the right to edit it, inside their category limits), as of the last open or save. */
    #[Locked]
    public bool $mayPublish = false;

    /** The ⋮ offers «Chuyển vào thùng rác»: a saved entry the member may delete (EntryPolicy), as of the last open or save. */
    #[Locked]
    public bool $mayTrash = false;

    /** The ⋮ offers «Chuyển sang mục khác…»: a saved post the member may edit, on a website with another post section, as of the last open or save. */
    #[Locked]
    public bool $mayMove = false;

    /**
     * The name of the section a saved post is filed in when the plan does not give it, as of the last open or save:
     * the form is read only and carries no strip (closedSection, presence). A plan changed or a post filed elsewhere by somebody else while
     * the form is open shows here when it is opened again; what a save may do is always asked afresh (sectionClosed).
     */
    #[Locked]
    public ?string $sectionShut = null;

    /** @var EloquentCollection<int, ContentSection>|null the website's non-page sections, read once per request (never sent to the browser) */
    protected ?EloquentCollection $sectionRowsMemo = null;

    /** «Chuyển bài sang mục khác?» is open (the browser closes it at once; the server opens it in askMove). */
    public bool $moveOpen = false;

    /** The section key and main-category key the dialog has picked; judged again by the move itself, whatever the page sends. */
    public string $moveSection = '';

    public string $moveCategory = '';

    /**
     * What the move takes this post into, read once when the dialog opened (askMove).
     *
     * @var array{from?: ?string, status?: string, targets?: list<array{key: string, label: string, categories: list<array{ulid: string, label: string, root: bool}>}>}
     */
    #[Locked]
    public array $moveOffer = [];

    /** The sentence of the refusal «Chưa chuyển được» the open dialog shows instead of its choices (empty: none). */
    #[Locked]
    public string $moveWhy = '';

    /** The page is the website's Home page: the ⋮ shows the Trash item locked, with the reason. */
    #[Locked]
    public bool $isHome = false;

    /** The live page is the website's Home page (whoever edits it): its status stays «Công khai». Read only when it was opened live or the member may delete it. */
    #[Locked]
    public bool $homePage = false;

    /** «Xem trước» opens the saved version: a saved entry the member may preview (EntryPolicy). */
    #[Locked]
    public bool $mayPreview = false;

    /**
     * «Trang cha» (pages, board 07): the parent page picked, by ulid (null: a top page). Client-set; every
     * value is checked when it arrives (updatedParentUlid) and again by the save, under the page-tree lock.
     */
    public ?string $parentUlid = null;

    /** The parent the form was loaded with (a new page: the one «Thêm trang con» preset): a save moves the page only when the pick differs. */
    #[Locked]
    public ?string $parentLoaded = null;

    /** The picked parent's title, for the button (empty: «Không có (trang gốc)»). */
    #[Locked]
    public string $parentName = '';

    /** This page is the website's Home page: it has no «Trang cha» (it keeps its place in the tree). */
    #[Locked]
    public bool $pageHome = false;

    /** This page is the Home page in any written language (the list and the approval diff read it so): «Loại trang» is «Trang chủ» only. */
    #[Locked]
    public bool $kindHome = false;

    /**
     * «Hẹn giờ đăng» of a scheduled entry (board 07): when it goes live, in the website's clock (a
     * datetime-local value). Client-set; judged when the field is left (updatedScheduleAt) and again by
     * the save, which moves the time through TransitionEntryStatus.
     */
    public string $scheduleAt = '';

    /** The time the entry was scheduled for as the form opened, in the website's clock ('' when none): kept unchanged, it is not judged again. */
    #[Locked]
    public string $scheduleLoaded = '';

    /** Set while «Đăng» validates its save (this request only): the entry goes live now, whatever its schedule. */
    private bool $goingLive = false;

    /**
     * «Khi lưu, bài sẽ là» (board 07, the "Đăng" card when no approval workflow governs the entry): the status
     * the next save moves the entry to, '' for the saved one. Client-set; judged when it is picked
     * (updatedStatusTo) and again by the save, which moves it through PublishEntry or TransitionEntryStatus.
     */
    public string $statusTo = '';

    /** The last save of this visit was the draft's own (autosave): the save state reads «Đã lưu nháp …». */
    #[Locked]
    public bool $autoSaved = false;

    /** This language's version has never been saved, and this form has not saved: its link may follow the title. */
    #[Locked]
    public bool $slugFresh = false;

    /** The member typed this version's link: it no longer follows the title. */
    #[Locked]
    public bool $slugTouched = false;

    /** The parent picked before this round trip's change (updatingParentUlid), to put back a refused pick. */
    protected ?string $parentBefore = null;

    /** The guide is printed with the first draw only (the browser keeps it; later round trips skip it). */
    private bool $guideDue = false;

    /**
     * Where visitors reach this language's page (no scheme), read from its route as of the last open,
     * publish or workflow move; null while this language is not live. A save never moves it: only a
     * publish syncs the route, so a changed slug or category is not live until then.
     */
    #[Locked]
    public ?string $liveAddress = null;

    /** That list's name (the crumb), e.g. "Tin tức" or "Trang". */
    #[Locked]
    public string $listLabel = '';

    /** Reason for a return/retract — transitions flagged requires_note refuse without one. */
    public string $transitionNote = '';

    /** Member (users.id) to hand the post to on a note transition; must be able to act at the next stage. */
    public ?int $assignTo = null;

    /**
     * Approval trail rows shown so far (newest first) + the keyset cursor for the next page and
     * the per-entry total — held in state so "Xem thêm" appends instead of re-reading. Server
     * data, so #[Locked]: the client pages it, never edits it.
     *
     * @var list<array{id: int, at: string, actor: string|null, transition: string, from: string, to: string, note: string|null}>
     */
    #[Locked]
    public array $trail = [];

    #[Locked]
    public ?string $trailCursor = null;

    #[Locked]
    public int $trailTotal = 0;

    /**
     * Per-request memo of hand-off candidates by destination stage and entry (protected = not Livewire state).
     *
     * @var array<string, array<int, array{id: int, name: string}>> keyed "{workflow}:{stage}:{entry}"
     */
    protected array $memberMemo = [];

    /**
     * The form as the save under way found it once checked, for savedWhole() to put back (this request only).
     *
     * @var array<string, mixed>|null
     */
    private ?array $formChecked = null;

    /** Per-request memo of the governing workflow + the category it was resolved for. */
    protected ?Workflow $workflowMemo = null;

    protected ?int $workflowMemoFor = null;

    /** Per-request memo of the post categories the «Chuyên mục» card offers (protected = not Livewire state). */
    protected ?PostCategoryChoices $choicesMemo = null;

    /** Per-request memo: whether an approval workflow governs the post's section (null = not asked yet). */
    protected ?bool $homeGovernedMemo = null;

    /** The main category and section the memo above was answered for (a change inside the request asks again). */
    protected ?string $homeGovernedFor = null;

    public function mount(?string $ulid = null, ?string $section = null, ?string $locale = null, ?string $parent = null): void
    {
        $this->locale = $this->resolveLocale(app(SiteLocale::class), $locale ?? request()->query('locale'));
        $this->multiLocale = count(app(SiteLocale::class)->enabled()) > 1;
        $this->postPropsRead = true;
        $this->coverById = true;

        if ($ulid === null) {
            $this->authorize('create', Entry::class);

            // New entry: take the type (and a default category for posts) from the
            // content_section the admin came from (?section=…); default to a page.
            $asked = $section ?? request()->query('section');
            $asked = is_string($asked) && $asked !== '' ? $asked : null;
            $contentSection = $this->resolveSection($asked);
            app(MenuPlace::class)->put($asked, MenuPlace::CREATE);
            $this->type = $contentSection instanceof ContentSection ? ($contentSection->entry_type ?? 'page') : 'page';
            $this->categoryId = $this->type === 'post' && $contentSection instanceof ContentSection && $contentSection->taxonomy_id !== null
                ? $this->defaultCategory($contentSection)
                : null;
            $this->categoryIds = $this->categoryId !== null ? [$this->categoryId] : [];
            // Not saved yet: it will be this user's own once the first save persists it, so the
            // publish rule below (which needs the right to edit it) judges it as theirs. The
            // preview files a post under the pre-filled category, so that rule also reads the
            // member's category limits off that category, as it will once saved.
            $draft = new Entry(['type' => $this->type, 'author_id' => $this->user()->id]);
            $this->address = $this->previewAddress($draft);
            $this->placeInList($contentSection instanceof ContentSection && $this->type === 'post' ? $contentSection : null);
            $this->mayPublish = $this->user()->can('publish', $draft);
            // «Thêm trang con»: the parent named by the list (?parent=<ulid>), when it may hold one more level
            if ($this->type === 'page') {
                $this->presetParent($parent ?? request()->query('parent'));
                $this->placePageOrder($this->parentUlid === null ? null : $this->findPage($this->parentUlid)?->id);
                $this->loadPageKind(null);
                $this->loadPageFrame(null);
                // «Thêm trang pháp lý» of a list at its plan's number of pages (?kind=legal)
                if (request()->query('kind') === PageKind::Legal->value && ! $this->sharedLocked()) {
                    $this->pageKind = PageKind::Legal->value;
                }
            }
            $this->slugFresh = true;
            $this->loadJobCard(null);
            $this->loadLegal(null);
            $this->saved = $this->tracked();
            $this->guideDue = true;

            return;
        }

        $entry = $this->openEntry($ulid);
        // read before the text: a save landing between the two leaves an older mark, which only asks once more
        $this->storedMark = EntryMark::take($entry);
        $placeBefore = $entry->getAttribute('page_place_before');
        // read with the entry as the form opens (openEntry), never written back with it
        $entry->offsetUnset('page_place_before');
        $openHome = $entry->getAttribute('page_is_home');
        $entry->offsetUnset('page_is_home');
        $this->authorize('update', $entry);

        $this->ulid = $entry->ulid;
        $this->type = $entry->type;
        $this->status = $entry->status;

        $translation = $entry->translationFor($this->locale);
        if ($translation instanceof EntryTranslation) {
            $this->title = $translation->title;
            $this->slug = $translation->slug;
            $this->openBody($this->normalizeBlocks($translation->body['blocks'] ?? []));
            $this->excerpt = $translation->excerpt ?? '';
            $this->seoTitle = $translation->seo_title ?? '';
            $this->seoDescription = $translation->seo_description ?? '';
            $this->coverAlt = $translation->cover_alt ?? '';
            $this->focusKeyword = $translation->focus_keyword ?? '';
        }

        $this->loadCover($entry->cover_media_id);
        $shareStored = $this->openShare($entry, $translation);
        if ($this->type === 'post') {
            $this->templateKey = TemplateCatalog::variant($entry->template_override) ?? '';
            $this->displayDate = $this->storedDisplayDate = DisplayDate::of($entry->meta);
            $this->tags = app(EntryTags::class)->names($entry, $this->locale);
            $this->tagsLoaded = $this->tags;
            $this->loadJobCard($entry->meta);
        }

        // one read for the post's categories in order, the main one (position 0) among them
        $filed = $this->type === 'post'
            ? $entry->taxonomies()->wherePivot('position', '<', Entry::FACET_POSITION_BASE)->orderByPivot('position')->orderBy('taxonomies.id')->get()
            : null;
        $category = $filed?->first(static function (Taxonomy $taxonomy): bool {
            $pivot = $taxonomy->relationLoaded('pivot') ? $taxonomy->getRelation('pivot') : null;
            $position = $pivot instanceof Pivot ? $pivot->getAttribute('position') : null;

            return is_numeric($position) && (int) $position === 0;
        });
        $this->categoryIds = $filed !== null ? array_values($filed->map(static fn (Taxonomy $taxonomy): int => $taxonomy->id)->all()) : [];
        $this->categoryId = $category?->id;
        // a live entry with a pending change: the form edits the change (visitors keep the live version)
        $this->changeMemo = false;
        $change = $this->pendingChange($entry);
        $this->changeSeen = null;
        $liveCategories = $this->categoryIds;
        if ($change !== null && ($primary = $this->openPendingChange($entry, $change)) !== null && $primary !== $category?->id) {
            $category = $filed?->firstWhere('id', $primary) ?? Taxonomy::query()->find($primary);
        }
        $this->address = $this->previewAddress($entry, $category);
        $this->placeInList($this->type === 'post' ? $this->sectionOf($category) : null);
        app(MenuPlace::class)->put($this->type === 'post' ? (string) $this->sectionKey : null, MenuPlace::LISTING);
        $this->looseHome = $this->type === 'post' && $liveCategories !== [] && $this->sectionKeyOf($this->choices(), $liveCategories[0]) === null;
        // A save that changes no shared field leaves the entry row alone: this language's own row
        // carries when it was last saved.
        $this->savedAt = self::iso($translation?->updated_at);
        // what visitors see, also while the form edits a pending change: the overwrite check compares the website
        $this->storedPrint = self::printOf($translation, $this->coverPrint($entry->cover_media_id, $entry->meta), $entry->meta, $liveCategories, $entry->template_override, $entry->page_kind, $shareStored);
        $this->loadedAt = self::iso(CarbonImmutable::now());
        $this->mayPublish = $this->user()->can('publish', $entry);
        $this->frameRights($entry);
        $this->liveAddress = $this->routedAddress($entry->id);
        if ($this->type === 'page') {
            $this->loadParent($entry, $translation, is_numeric($placeBefore) ? (int) $placeBefore : null, is_bool($openHome) ? $openHome : null);
        }
        // a language not written yet takes its link from its title, as a new entry does (never the Home page);
        // one the pending change holds text for is written
        $written = $translation instanceof EntryTranslation || ($change !== null && is_array($change->content['locales'][$this->locale] ?? null));
        if ($this->pageHome && ! $written) {
            // the Home page's new language is the root too, never a link made from its title — unless another
            // page already holds the root in this language: then this page is an ordinary page here
            $this->pageHome = ! EntryTranslation::query()->where('locale', $this->locale)->where('entry_id', '!=', $entry->id)
                ->whereIn('entry_id', Entry::query()->select('id')->where('type', 'page'))   // a post's 'home' sits under its category, never the root
                ->whereIn('slug', [PathBuilder::HOME_SLUG, ''])->exists();
            $this->slug = $this->pageHome ? PathBuilder::HOME_SLUG : '';
        }
        $this->slugFresh = ! $written && ! $this->pageHome;
        if ($this->type === 'page') {
            // the kind the pending change holds, else the website's
            $held = $change?->content['shared'] ?? [];
            $this->loadPageKind(array_key_exists('page_kind', $held) ? $held['page_kind'] : $entry->page_kind?->value);
            // and the frame, in the meta the change holds
            $this->loadPageFrame(array_key_exists('meta', $held) ? $held['meta'] : $entry->meta);
        }
        $this->loadSchedule($entry);
        $this->loadDates($entry);
        $this->loadLegal($entry);
        $this->saved = $this->tracked();
        $this->guideDue = true;
        $this->aiEntry = $entry;   // as stored: the first draw asks its AI rules of this one, not of a second read
        $this->readLangBar($entry, $translation);
        // an address with ?builder=1 opens a saved entry in the builder (a new one is saved first: openBuilder);
        // a post of a section the plan does not give is read in the form, where nothing can be changed
        $this->builderOpen = $this->ulid !== null && $this->sectionShut === null && request()->query('builder') === '1';
        // a page band led text opens there as its layout, as openBuilder opens it: the band and the text
        // (design 07), so the first draw already holds the builder's forms
        if ($this->builderOpen && $this->prose && $this->proseHead !== null) {
            $this->switchEditor(toLayout: true);
        }
        if ($this->builderOpen) {
            $this->readClip();
        }

        if ($this->governingWorkflow() !== null) {
            $this->loadTrail($entry->id);
        }
    }

    /**
     * The main category set on its own (the earlier one-category picker): the post is filed under it
     * alone, as that picker did; the save judges it (exists, governed section, the member's limits).
     * A post's category is part of its address: the preview follows the pick (posts only).
     */
    public function updatedCategoryId(): void
    {
        if ($this->type === 'post') {
            $this->categoryIds = $this->categoryId !== null ? [$this->categoryId] : [];
            $this->address = $this->previewAddress();
            $this->jobFollowCategory();
        }
    }

    /**
     * A box in the «Chuyên mục» card: file the post under the category too, or take it out. The first
     * category ticked becomes the main one (a section's own category at the front — no category ticked
     * — gives way to it); when the main one is unticked the next one takes its place, and with none
     * left the post goes back to its section's own category. A member limited to some categories adds
     * or takes out only categories inside them, and a category of another section stays as it is while
     * an approval workflow governs this one (the card locks both rows and says why; asked anyway, one
     * outside the limits is a 403, the other's words come back in a toast and nothing changes).
     * Nothing is saved until the post is.
     */
    public function toggleCategory(string $ulid): void
    {
        $this->authorizeEditing();
        abort_unless($this->type === 'post', 404);
        $choices = $this->choices();
        $id = $choices->idOf($ulid);
        abort_unless($id !== null && ! $choices->isSectionRoot($id), 404);
        if ($this->refuseFiling($choices, $id)) {
            return;
        }
        $ids = $this->categoryIds;
        if (in_array($id, $ids, true)) {
            $ids = array_values(array_filter($ids, static fn (int $at): bool => $at !== $id));
        } elseif ($ids !== [] && $choices->isSectionRoot($ids[0])) {
            $ids = [$id, ...array_slice($ids, 1)];
        } else {
            $ids[] = $id;
        }
        $this->categoriesChanged($choices, $ids);
    }

    /** «Chuyên mục chính»: a ticked category moves to the front — the main one now, its address the post's. */
    public function setMainCategory(string $ulid): void
    {
        $this->authorizeEditing();
        abort_unless($this->type === 'post', 404);
        $choices = $this->choices();
        $id = $choices->idOf($ulid);
        abort_unless($id !== null && in_array($id, $this->categoryIds, true), 404);
        if ($id === $this->categoryId || $this->refuseFiling($choices, $id)) {
            return;
        }
        if (! $this->ownCategory($choices, $id)) {
            // an old filing in another section may stay, but it cannot lead: the main category decides the post's section
            $this->dispatch('bs-toast', text: $this->otherSectionWords($choices, $id), stay: true, close: Cast::string(__('admin.close')));

            return;
        }
        $this->categoriesChanged($choices, [$id, ...array_values(array_filter($this->categoryIds, static fn (int $at): bool => $at !== $id))]);
        $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.cat_main_set')));
    }

    /**
     * «Thêm chuyên mục mới» (who may manage categories): a category named $name, made at once through
     * the category screen's own write (CreateTaxonomy: the name rules, the depth limit, the member's
     * limits) and ticked for this post. It goes at the top of the post's section, or — for a member
     * limited to some categories — under the main category, which must lie inside their limits.
     * Returns whether it was made; a refusal is said on the name field.
     */
    public function addCategory(mixed $name): bool
    {
        $this->authorizeEditing();
        abort_unless($this->type === 'post', 404);
        Gate::authorize('create', Taxonomy::class);
        $this->resetErrorBag('catNew');
        $name = is_string($name) ? PlainText::line(trim($name)) : '';
        if ($name === '' || mb_strlen($name) > TaxonomyRules::NAME_MAX) {
            $this->addError('catNew', Cast::string(__('categories.reason_name_invalid')));

            return false;
        }
        $choices = $this->choices();
        $plan = $this->addPlan($choices);
        if ($plan['lock'] !== null || $plan['parent'] === null) {
            $this->addError('catNew', $plan['lock'] ?? Cast::string(__('categories.reason_parent_invalid')));

            return false;
        }
        try {
            $made = app(CreateTaxonomy::class)->handle('post_cat', Taxonomy::query()->find($plan['parent']),
                new TaxonomyData(names: [app(SiteLocale::class)->default() => $name]));
        } catch (TaxonomyChangeRejectedException $e) {
            $this->addError('catNew', Cast::string(__('categories.reason_'.$e->reason, ['depth' => TaxonomyRules::MAX_DEPTH])));

            return false;
        } catch (Throwable $e) {
            $this->addError('catNew', $this->conflict($e));

            return false;
        }
        $ids = $this->categoryIds;
        $ids = $ids !== [] && $choices->isSectionRoot($ids[0]) ? [$made->id, ...array_slice($ids, 1)] : [...$ids, $made->id];
        $this->choicesMemo = null;
        $this->categoriesChanged($this->choices(), $ids);
        $this->dispatch('bs-toast', text: Cast::string(__($plan['in'] !== null ? 'entries.ed.cat_added_in' : 'entries.ed.cat_added',
            ['name' => $name, 'in' => $plan['in'] ?? '', 'unit' => $this->unit()])));

        return true;
    }

    /**
     * Whether filing under $id (ticking, unticking or making it the main one) is refused. A category
     * outside the member's limits is never theirs to change (the card shows only the ticked ones,
     * locked): 403. One of another section while an approval workflow governs this one is refused
     * in a toast that stays, in the words under its locked row.
     */
    private function refuseFiling(PostCategoryChoices $choices, int $id): bool
    {
        abort_unless(app(CategoryScopes::class)->coversId($this->user(), $id), 403);
        // a category of another section is never newly filed under; one the post already has can be taken out
        if (! $this->ownCategory($choices, $id) && ! in_array($id, $this->categoryIds, true)) {
            $this->dispatch('bs-toast', text: $this->otherSectionToast($choices, $id), stay: true, close: Cast::string(__('admin.close')));

            return true;
        }
        if (! $this->homeGoverned() || $choices->sectionOf($id) === $this->sectionKey) {
            return false;
        }
        $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.cat_why_workflow', ['section' => $choices->sectionLabel($this->sectionKey) ?? $this->listLabel, 'unit' => $this->unit()])),
            stay: true, close: Cast::string(__('admin.close')));

        return true;
    }

    /**
     * Refuse a list that files under a category of another section, on every path that saves: only
     * a category the post is already stored under may stay (and never lead).
     *
     * @param  list<int>  $ids
     * @param  list<int>  $stored
     *
     * @throws ValidationException
     */
    private function assertOwnSection(PostCategoryChoices $choices, array $ids, array $stored): void
    {
        $this->readSections($choices, $ids);
        foreach ($ids as $at => $id) {
            if (! $this->ownCategory($choices, $id) && ($at === 0 || ! in_array($id, $stored, true))) {
                throw ValidationException::withMessages(['categoryId' => $this->otherSectionRefusal($choices, $id)]);
            }
        }
    }

    /**
     * The post is still in the section this form opened it in: moved to another one since (another tab,
     * another member, «Chuyển sang mục khác…»), a save of this form would file it back under the old
     * section's categories, keeping them over the move even after the overwrite question. Refused instead,
     * with the sentence that says to open it again. A form opened on a post under a category no section
     * is built on (looseHome) is refused once the post is stored under any section: a move into the
     * section it is listed under leaves the same key behind. A section with no entry type is no move's
     * target, so a post stored under one is judged by the rules on its field only. Judged by the stored
     * row and the locked section and looseHome only: the form's own category list is the client's.
     *
     * @param  list<int>  $stored  the post's categories as stored now, the main one first
     *
     * @throws ValidationException
     */
    private function assertStillInSection(PostCategoryChoices $choices, array $stored): void
    {
        $main = $stored[0] ?? null;
        if ($main === null) {
            return;
        }
        $section = $this->sectionKeyOf($choices, $main);
        if (! is_string($section)) {
            return;
        }
        // read only when the stored section is not the form's: an ordinary save asks nothing more
        $moved = $this->looseHome || ($section !== $this->sectionKey && in_array($section, app(ContentSections::class)->postSectionKeys(), true));
        if ($moved) {
            throw ValidationException::withMessages(['categoryId' => Cast::string(__('entries.move.err_moved_elsewhere'))]);
        }
    }

    /** Whether the post's card offers $id: a category of the post's section (those no section is built on too, for a post that is under one). */
    private function ownCategory(PostCategoryChoices $choices, int $id): bool
    {
        $section = $this->sectionKeyOf($choices, $id);
        if ($section === false) {
            return false;
        }

        return $section === $this->sectionKey || ($section === null && $this->looseHome);
    }

    /**
     * The section key a post category files under: from the card's read, or, for one the read never
     * reached (a very large website), from that one category itself. False when the id is no post
     * category of this website.
     */
    private function sectionKeyOf(PostCategoryChoices $choices, int $id): string|false|null
    {
        if ($choices->has($id)) {
            return $choices->sectionOf($id);
        }
        $this->readSections($choices, [$id]);

        return $this->unreadSections[$id];
    }

    /**
     * Read the sections of the categories the card's read never reached, all together: one query for
     * the categories and the resolver's few for their sections, whatever the number of ids.
     *
     * @param  list<int>  $ids
     */
    private function readSections(PostCategoryChoices $choices, array $ids): void
    {
        $todo = array_values(array_filter(array_unique($ids), fn (int $id): bool => ! $choices->has($id) && ! array_key_exists($id, $this->unreadSections)));
        if ($todo === []) {
            return;
        }
        $found = Taxonomy::query()->whereIn('id', $todo)->where('vocabulary', 'post_cat')->get(['id', 'parent_id', 'path'])->keyBy('id');
        $resolver = app(SectionResolver::class);
        $resolver->primeCategories($found->all());
        foreach ($todo as $id) {
            $category = $found->get($id);
            $this->unreadSections[$id] = $category instanceof Taxonomy ? ($resolver->forCategory($category)['key'] ?? null) : false;
        }
    }

    /** The category's name for a refusal: from the card's read, or, for one it never reached, in the editor's language or the default one. */
    private function categoryName(PostCategoryChoices $choices, int $id): string
    {
        $name = $choices->name($id);
        if ($name === null) {
            $category = Taxonomy::query()->whereKey($id)->first();
            $name = $category?->translationFor($this->locale)->name ?? $category?->translationFor(app(SiteLocale::class)->default())?->name;
        }

        return Cast::string($name ?? '');
    }

    /** The words under a row of another section, and the toast for ticking it anew or leading with it. */
    private function otherSectionWords(PostCategoryChoices $choices, int $id): string
    {
        return Cast::string(__('entries.ed.cat_other_section', [
            'other' => $this->otherSectionLabel($choices, $id),
            'section' => $choices->sectionLabel($this->sectionKey) ?? $this->listLabel,
        ]));
    }

    /** The toast for ticking a row of another section: the refusal, then the same reason as under the row. */
    private function otherSectionToast(PostCategoryChoices $choices, int $id): string
    {
        return Cast::string(__('entries.ed.cat_other_toast', [
            'other' => $this->otherSectionLabel($choices, $id),
            'section' => $choices->sectionLabel($this->sectionKey) ?? $this->listLabel,
        ]));
    }

    /** The red line in the card when a save is refused for a category of another section. */
    private function otherSectionRefusal(PostCategoryChoices $choices, int $id): string
    {
        return Cast::string(__('entries.ed.cat_other_refused', [
            'name' => $this->categoryName($choices, $id),
            'other' => $this->otherSectionLabel($choices, $id),
            'section' => $choices->sectionLabel($this->sectionKey) ?? $this->listLabel,
        ]));
    }

    private function otherSectionLabel(PostCategoryChoices $choices, int $id): string
    {
        $key = $this->sectionKeyOf($choices, $id);

        return ($key !== false && $key !== null ? $choices->sectionLabel($key) : null) ?? Cast::string(__('entries.ed.cat_other_unknown'));
    }

    /**
     * Take $ids as the post's categories: with none left, its section's own category (when the member
     * may write there); a main category outside a limited member's limits gives way to the first one
     * inside them. The address follows the main category.
     *
     * @param  list<int>  $ids
     */
    private function categoriesChanged(PostCategoryChoices $choices, array $ids): void
    {
        // a section's own category means «no category»: only ever the main one, whatever path the list came by
        $ids = array_values(array_filter(array_values(array_unique($ids)), static fn (int $id, int $at): bool => $at === 0 || ! $choices->isSectionRoot($id), ARRAY_FILTER_USE_BOTH));
        $user = $this->user();
        $scopes = app(CategoryScopes::class);
        $root = $choices->rootOf($this->sectionKey);
        if ($ids === [] && $root !== null && $scopes->coversId($user, $root)) {
            $ids = [$root];
        } elseif ($ids === [] && $root !== null && $this->categoryIds !== []) {
            // the last category taken out and the section's own one outside the member's limits:
            // the change is refused, the list stays as it was
            $this->addError('categoryIds', $scopes->refusal($user));

            return;
        }
        $previous = $this->categoryId;
        // a category the member may lead with: inside their limits, in this section (or one no section is built on, for a post under none) and, while an approval workflow
        // governs this section, in this section (the save refuses any other as the main one)
        $free = fn (int $id): bool => $scopes->coversId($user, $id) && $this->ownCategory($choices, $id) && (! $this->homeGoverned() || $choices->sectionOf($id) === $this->sectionKey);
        if ($ids !== [] && ! $scopes->coversId($user, $ids[0]) || $ids !== [] && $ids[0] !== $previous && ! $free($ids[0])) {
            $lead = null;
            foreach ($ids as $at => $id) {
                if ($free($id)) {
                    $lead = $at;
                    break;
                }
            }
            if ($lead !== null) {
                $id = $ids[$lead];
                array_splice($ids, $lead, 1);
                array_unshift($ids, $id);
            } elseif ($root !== null && $free($root)) {
                // none left to lead: the post goes back to its section's own category, the rest kept
                array_unshift($ids, $root);
            } else {
                // nothing the member may lead with: the change is refused, the list stays as it was
                $this->addError('categoryIds', $scopes->coversId($user, $ids[0])
                    ? Cast::string(__('entries.ed.cat_why_workflow', ['section' => $choices->sectionLabel($this->sectionKey) ?? $this->listLabel, 'unit' => $this->unit()]))
                    : $scopes->refusal($user));

                return;
            }
        }
        $this->categoryIds = $ids;
        $this->categoryId = $ids[0] ?? null;
        $this->resetErrorBag(['categoryId', 'categoryIds', 'categoryIds.*']);
        if ($previous !== $this->categoryId) {
            $this->address = $this->previewAddress();
            $this->jobFollowCategory();
        }
    }

    /**
     * The categories kept on this device put back: those that are still post categories of this
     * website; for a limited member only those inside their limits or the post already has.
     *
     * @param  array<array-key, mixed>  $kept
     */
    private function restoreCategories(array $kept): void
    {
        $choices = $this->choices();
        $user = $this->user();
        $scopes = app(CategoryScopes::class);
        $governed = $this->homeGoverned();
        $home = $choices->rootOf($this->sectionKey);
        $ids = [];
        foreach ($kept as $value) {
            $id = self::idOrNull($value);
            $mine = $id !== null && in_array($id, $this->categoryIds, true);
            if ($id === null || ! $choices->has($id)
                // a section's own category is no row: only this section's, as «no category ticked»
                || ($choices->isSectionRoot($id) && $id !== $home)
                || ! ($scopes->coversId($user, $id) || $mine)
                // another section's category only while the post is already under it
                || (! $this->ownCategory($choices, $id) && ! $mine)
                // another section's category stays as it is while a workflow governs this one
                || ($governed && $choices->sectionOf($id) !== $this->sectionKey && ! $mine)) {
                continue;
            }
            $ids[] = $id;
        }
        if ($governed) {
            // and one the post is under is not dropped either
            foreach ($this->categoryIds as $id) {
                if ($choices->sectionOf($id) !== $this->sectionKey && ! in_array($id, $ids, true)) {
                    $ids[] = $id;
                }
            }
        }
        if ($ids !== []) {
            $this->categoriesChanged($choices, $ids);
        }
    }

    /**
     * A new post's category: its section's own one, or — for a member limited to some categories who
     * may not write there — the first category of the section inside their limits (none: the
     * section's own one, which the save then refuses in words).
     */
    private function defaultCategory(ContentSection $section): int
    {
        $root = (int) $section->taxonomy_id;
        $user = $this->user();
        $scopes = app(CategoryScopes::class);
        if ($scopes->coversId($user, $root)) {
            return $root;
        }

        return $this->choices()->firstIn($section->key, static fn (int $id): bool => $scopes->coversId($user, $id)) ?? $root;
    }

    /**
     * A post's categories as stored, the main one first (facet terms left out).
     *
     * @return list<int>
     */
    private function storedCategories(Entry $entry): array
    {
        $relation = $entry->taxonomies();

        return array_values(array_map(Cast::int(...), $relation->newPivotQuery()
            ->where('position', '<', Entry::FACET_POSITION_BASE)
            ->orderBy('position')
            ->pluck($relation->getRelatedPivotKeyName())
            ->all()));
    }

    /**
     * The categories to store, decided under the post's row lock before anything is written. A member
     * not limited stores the card's list as it is. For a limited member the list is held against what
     * the post is stored under now (a change made elsewhere since the form opened counts): a category
     * outside their limits is kept only while the post is still under it — one taken out elsewhere is
     * not filed again — and EntryCategoryWriter keeps every stored one outside the limits (they never
     * take out one they cannot see). The main category is never dropped that way (it would move the
     * post's address): the save is refused on its field instead.
     *
     * @return list<int>
     *
     * @throws ValidationException
     */
    private function filedUnder(Entry $entry): array
    {
        $ids = array_values(array_unique($this->categoryIds));
        if ($entry->type !== 'post') {
            return $ids;
        }
        $choices = $this->choices();
        // a section's own category means «no category»: only ever the main one
        $ids = array_values(array_filter($ids, static fn (int $id, int $at): bool => $at === 0 || ! $choices->isSectionRoot($id), ARRAY_FILTER_USE_BOTH));
        // only the post's own section may be newly filed under; a category of another section the
        // post is stored under now stays (and can be taken out), the main one never leads there
        $stored = $this->storedCategories($entry);
        $this->assertStillInSection($choices, $stored);
        $this->assertOwnSection($choices, $ids, $stored);
        if ($this->homeGoverned()) {
            // while an approval workflow governs the post's section, its categories in other
            // sections stay exactly as stored (read now, under the save), whatever path the list
            // came by: one the form adds is dropped, one it lost is kept (the main one is held by
            // the rules on categoryId)
            $held = [];
            foreach ($ids as $id) {
                if ($choices->sectionOf($id) === $this->sectionKey || in_array($id, $stored, true)) {
                    $held[] = $id;
                }
            }
            foreach ($stored as $id) {
                if ($choices->sectionOf($id) !== $this->sectionKey && ! in_array($id, $held, true)) {
                    $held[] = $id;
                }
            }
            $ids = $held;
        }
        $user = $this->user();
        $scopes = app(CategoryScopes::class);
        if (! $scopes->isLimited($user)) {
            return $ids;
        }
        $form = array_values(array_filter($ids, static fn (int $id): bool => $scopes->coversId($user, $id) || in_array($id, $stored, true)));
        if ($ids !== [] && ($form[0] ?? null) !== $ids[0]) {
            throw ValidationException::withMessages(['categoryId' => $scopes->refusal($user)]);
        }

        return $form;
    }

    /** @var array<int, string|false|null> section keys of categories the card's read never reached, by id */
    private array $unreadSections = [];

    /**
     * Under the post's row lock: forget what this request read of the sections and categories before it waited for
     * the row. A category may have moved to another section since, and that section decides whether the save is held
     * back for an approval, whether the post is still where the form was opened, and what it may be filed under; the
     * checks after this read them anew. A member's category limits follow the tree too, so a limited member is
     * asked about again here; whether a member is limited at all is the answer from before the wait where it was no
     * (CategoryScopes::forgetReach), as asking again would cost every save a query.
     *
     * @throws ValidationException the post, or the category picked, is no longer inside the member's limits
     */
    private function askSectionsAgain(Entry $entry): void
    {
        app(SectionResolver::class)->flush();
        $this->choicesMemo = null;
        $this->unreadSections = [];
        $this->homeGovernedMemo = null;
        $this->workflowMemo = null;
        $this->workflowMemoFor = null;

        $user = $this->user();
        $scopes = app(CategoryScopes::class);
        $scopes->forgetReach();
        if (! $scopes->isLimited($user)) {
            return;
        }
        if (! $scopes->coversEntry($user, $entry) || ! $scopes->coversId($user, $this->categoryId)) {
            throw ValidationException::withMessages(['categoryId' => $scopes->refusal($user)]);
        }
    }

    /** The post categories of this website, read once per request (and once more by a save that waited: askSectionsAgain). */
    private function choices(): PostCategoryChoices
    {
        return $this->choicesMemo ??= PostCategoryChoices::read(app(CurrentSite::class)->id(), $this->locale, app(SiteLocale::class)->default(), app(CategorySections::class));
    }

    /** Whether an approval workflow is switched on for the post's section (the card then locks the other sections' categories). */
    private function homeGoverned(): bool
    {
        $for = ($this->categoryId ?? '').'|'.($this->sectionKey ?? '');
        if ($this->homeGovernedMemo !== null && $this->homeGovernedFor === $for) {
            return $this->homeGovernedMemo;
        }
        $this->homeGovernedFor = $for;
        if ($this->sectionKey === null) {
            return $this->homeGovernedMemo = false;
        }
        // the main category still in the post's section: the workflow the page already read for it
        if ($this->categoryId !== null && $this->choices()->sectionOf($this->categoryId) === $this->sectionKey) {
            return $this->homeGovernedMemo = $this->governingWorkflow() !== null;
        }

        // Otherwise the stored post decides, never the section the post is listed under: a post whose
        // main category no section is built on is listed under the site's first post section
        // (sectionOf), but no workflow of that section governs it. A main category emptied or moved out
        // of a governed section by the form (an older copy kept on the device, the one-category field)
        // leaves the post governed until a save, which keepsGovernedSection refuses.
        return $this->homeGovernedMemo = $this->ulid !== null
            && app(EntryWorkflowResolver::class)->forEntry($this->resolveOrFail($this->ulid)) !== null;
    }

    /**
     * Where «Thêm chuyên mục mới» makes the category: at the top of the post's section, or for a
     * limited member under the main category (which must be in this section and inside their limits,
     * and leave room for one more level). `lock` says why it cannot, `in` names the parent when it is
     * not the section's own category.
     *
     * @return array{parent: int|null, lock: string|null, in: string|null}
     */
    private function addPlan(PostCategoryChoices $choices): array
    {
        $root = $choices->rootOf($this->sectionKey);
        $user = $this->user();
        $scopes = app(CategoryScopes::class);
        if (! $scopes->isLimited($user)) {
            return ['parent' => $root, 'lock' => null, 'in' => null];
        }
        $main = $this->categoryId;
        if ($main === null || $choices->sectionOf($main) !== $this->sectionKey || ! $scopes->coversId($user, $main)) {
            return ['parent' => null, 'lock' => Cast::string(__('entries.ed.cat_add_lock_scope')), 'in' => null];
        }
        if ($choices->level($main) + 1 > TaxonomyRules::MAX_DEPTH) {
            return ['parent' => null, 'lock' => Cast::string(__('entries.ed.cat_add_lock_depth', ['depth' => TaxonomyRules::MAX_DEPTH])), 'in' => null];
        }

        return ['parent' => $main, 'lock' => null, 'in' => $main === $root ? null : $choices->name($main)];
    }

    /**
     * What the «Chuyên mục» card draws (posts only): its rows, the limits note, the «Chuyên mục chính»
     * choices (two or more ticked), «Thêm chuyên mục mới» (who may manage categories) with where it
     * makes the category or why it cannot, and the line naming the main category and the address.
     *
     * @return array<string, mixed>|null
     */
    private function categoryCard(): ?array
    {
        if ($this->type !== 'post') {
            return null;
        }
        $choices = $this->choices();
        $user = $this->user();
        $scopes = app(CategoryScopes::class);
        $limited = $scopes->isLimited($user);
        // the same answer the save gives (CategoryScopes::coversId), category by category
        $inside = $limited ? static fn (int $id): bool => $scopes->coversId($user, $id) : null;
        $rows = $choices->rows($this->sectionKey, $this->categoryIds, $inside, $this->homeGoverned(), $this->unit(), $this->looseHome, $this->listLabel);
        // «Chuyên mục chính» offers the ticked rows in the post's order, the main one first
        $byUlid = array_column($rows, null, 'ulid');
        $primary = [];
        foreach ($this->categoryIds as $id) {
            $row = $byUlid[$choices->ulidOf($id) ?? ''] ?? null;
            if ($row !== null && $row['on']) {
                $primary[] = ['ulid' => $row['ulid'], 'label' => $row['label'].($row['section'] !== null ? ' ('.$row['section'].')' : ''),
                    'main' => $row['main'], 'locked' => $row['locked'] && ! $row['main']];
            }
        }
        $main = $this->categoryId;
        $mainName = $main !== null && ! $choices->isSectionRoot($main) ? $choices->name($main) : null;
        $link = preg_replace('#^https?://#', '', $this->address['base'].$this->slug) ?? '';

        return [
            'rows' => $rows,
            'scopeNote' => $limited ? $scopes->refusal($user) : null,
            'primary' => count($primary) >= 2 ? $primary : [],
            'add' => $user->can('create', Taxonomy::class) ? $this->addPlan($choices) : null,
            'note' => $mainName !== null
                ? Cast::string(__('entries.ed.cat_note_main', ['name' => $mainName, 'link' => $link]))
                : Cast::string(__('entries.ed.cat_note_none', ['unit' => Str::ucfirst($this->unit()), 'section' => $choices->sectionLabel($this->sectionKey) ?? $this->listLabel])),
        ];
    }

    /**
     * The link follows the title (board 07) while this language's version has never been saved, this form
     * has not saved and its link was not typed: each change of title makes it again, free on this website.
     * The Home page's link never changes.
     */
    public function updatedTitle(): void
    {
        if (! $this->slugFresh || $this->slugTouched || $this->pageHome) {
            return;
        }
        $this->authorizeEditing();
        $this->slug = '';
        $this->fillBlankSlug();
    }

    /**
     * The link, as the field is left. The Home page keeps its own: it is the website's root «/». An
     * emptied link is made again from the title, and said; a typed one stops following the title.
     */
    public function updatedSlug(): void
    {
        $this->authorizeEditing();
        if ($this->pageHome) {
            $this->slug = $this->saved['slug'] ?? '';

            return;
        }
        if (trim($this->slug) !== '') {
            $this->slugTouched = true;

            return;
        }
        $this->slugTouched = false;
        $this->resetErrorBag('slug');
        if ($this->fillBlankSlug()) {
            $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.slug_auto', ['slug' => $this->slug])));
        } elseif (trim($this->title) !== '') {
            // the title itself cannot give a link: the person types one, and is told why it is blank
            $this->addError('slug', __('entries.slug_untranslatable'));
        }
    }

    /**
     * «Hẹn giờ đăng», as the field is left: an empty time is refused, and a time changed from the one the
     * entry was scheduled for must be after now; the reason stays under the field until it is put right.
     */
    public function updatedScheduleAt(): void
    {
        $this->authorizeEditing();
        $this->resetErrorBag('scheduleAt');
        if (! $this->schedulable()) {
            $this->scheduleAt = $this->scheduleLoaded;

            return;
        }
        $why = $this->scheduleError();
        if ($why !== null) {
            $this->addError('scheduleAt', $why);
        }
    }

    /**
     * A status picked in «Khi lưu, bài sẽ là»: only one the list offers this member, unlocked; anything else
     * is put back, the lock's reason said. «Hẹn giờ đăng» starts on tomorrow 08:00 in the website's clock
     * unless the field already holds a time. The saved status picked again clears the choice.
     */
    public function updatedStatusTo(): void
    {
        $this->authorizeEditing();
        $this->resetErrorBag(['statusTo', 'scheduleAt']);
        $pick = $this->statusTo;
        $this->statusTo = '';
        $option = null;
        foreach ($this->statusOptions() ?? [] as $candidate) {
            if ($candidate['key'] === $pick) {
                $option = $candidate;
            }
        }
        if ($option === null) {
            return;
        }
        if ($option['why'] !== '') {
            $this->dispatch('bs-toast', text: $option['why'], stay: true, close: Cast::string(__('admin.close')));

            return;
        }
        if ($pick === ($this->status ?? EntryStatus::Draft->value)) {
            // back to the saved status: a scheduled entry's field goes back to its saved time
            $this->scheduleAt = $this->scheduleLoaded;

            return;
        }
        if ($pick === EntryStatus::Scheduled->value && $this->status === EntryStatus::Published->value && $this->textChanges() > 0) {
            // the save would put the edits on the website, then take it off until the time: update or undo them first
            $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.sched_live_dirty', ['unit' => $this->unit()])), stay: true, close: Cast::string(__('admin.close')));

            return;
        }
        $this->statusTo = $pick;
        if ($pick === EntryStatus::Scheduled->value && trim($this->scheduleAt) === '') {
            $this->scheduleAt = ScheduleInput::tomorrowEight();
        }
        if ($pick !== EntryStatus::Scheduled->value) {
            $this->scheduleAt = $this->scheduleLoaded;
        }
    }

    /**
     * «Hủy hẹn giờ» on the band of a scheduled entry (asked first in the browser): it goes back to a draft
     * and will not go live at its time (TransitionEntryStatus::unschedule, the publish right on the locked
     * row). What is typed in the form stays, unsaved.
     */
    public function unschedule(): void
    {
        $this->authorizeEditing();
        if ($this->ulid === null || $this->status !== EntryStatus::Scheduled->value) {
            return;
        }
        $entry = $this->resolveOrFail($this->ulid);
        try {
            $moved = app(TransitionEntryStatus::class)->unschedule($entry, $this->user());
        } catch (AuthorizationException) {
            $this->dispatch('bs-toast', text: EntryRefusal::for($this->user(), $entry, 'status'), stay: true, close: Cast::string(__('admin.close')));

            return;
        } catch (ModelNotFoundException) {
            $this->staleRow();

            return;
        } catch (Throwable $e) {
            $this->dispatch('bs-toast', text: $this->conflict($e), stay: true, close: Cast::string(__('admin.close')));

            return;
        }
        $entry->refresh();
        $this->takeStatus($entry);
        $this->readLangBar($entry);   // what «Dịch lại» writes to follows the post's status
        if (! $moved) {
            // published or moved meanwhile: left as it is, and the form now says so
            $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.unsched_gone', ['unit' => $this->unit()])), stay: true, close: Cast::string(__('admin.close')));

            return;
        }
        $this->dispatch('bs-toast', text: Cast::string(__('entries.unsched_done', ['noun' => $this->unit(), 'step' => app(ApproveEntryForLater::class)->stepAfterCancel($entry)])));
        // the band and its button are gone: the cursor goes to the title, which can be edited
        $this->js("document.getElementById('entry-title')?.focus()");
    }

    /**
     * A new entry or a draft saves itself 2 seconds after the last change (the browser asks): through the
     * same rights, checks and stale-save question as «Lưu nháp», never a status move. Content that is not a
     * draft never does (live text stays on this device until «Cập nhật»), nor a form with no text changed, nor
     * a new entry with no title, short description or body yet. A field still to fix is left as it is, the
     * messages already shown kept.
     */
    public function autosave(): void
    {
        $this->authorizeEditing();
        $this->saveItself(true);
    }

    /**
     * «Mở trình dựng toàn màn hình» (board 27). Content not saved yet is saved first: the frame shows the
     * page the way the website draws it, which needs a saved record, so the draft's own save runs
     * (autosave's path: rights, checks), asked for even when nothing was typed. Whatever keeps it from
     * saving is said where the member fixes it: no title yet on the title field; a page or a category
     * outside the member's category limits on the category field (a post) or above the form (a page),
     * in the words EntryPolicy::fileUnder gives; a field a save refuses on that field. Returns the
     * frame's address once there is a record, and from then on every block's form is drawn for the
     * builder's right panel; null leaves the builder closed (the browser takes the focus to the field
     * to fix).
     */
    public function openBuilder(): ?string
    {
        $this->authorizeEditing();
        if ($this->sectionShut !== null) {
            $this->builderOpen = false;

            return null;
        }
        if ($this->ulid === null) {
            if (trim($this->title) === '') {
                $this->builderOpen = false;
                $this->addError('title', __('entries.pb.needs_title'));

                return null;
            }
            $filing = Gate::inspect('fileUnder', [Entry::class, $this->type, $this->type === 'post' ? $this->categoryId : null]);
            if ($filing->denied()) {
                $this->builderOpen = false;
                $this->addError($this->type === 'post' ? 'categoryId' : 'workflow', Cast::string($filing->message()));

                return null;
            }
            $this->saveItself(false, true);
        }
        $this->builderOpen = $this->ulid !== null;
        // a page band led text opens as its layout: the band and the text (design 07)
        if ($this->builderOpen && $this->prose && $this->proseHead !== null) {
            $this->switchEditor(toLayout: true);
        }
        if ($this->builderOpen) {
            $this->readClip();
        }

        return $this->ulid !== null ? route('admin.entries.builder-preview', ['ulid' => $this->ulid]) : null;
    }

    /**
     * «Kiểm tra trước khi đăng» of «Trình dựng» (board 27), read only while the builder is open: the layout
     * being edited in this language, every other language as it would go live (its pending change's
     * bodies when one is open).
     *
     * @return array{state: 'ok'|'err'|'warn', title: string, parts: string, named: string, what: string, soft: bool, badge: array{n: int, label: string, err: bool}|null, items: list<array{err: bool, tag: string, text: string, pick: int|null, href: string|null}>, print: string, shown: bool, ask: int}|null
     */
    private function preflightPanel(?Entry $row): ?array
    {
        $this->preflightDrawn = '';
        if (! $this->builderOpen || $this->ulid === null) {
            return null;
        }
        $entry = $row ?? Entry::query()->where('ulid', $this->ulid)->first();
        if (! $entry instanceof Entry) {
            return null;
        }
        $bodies = PublishChecklist::bodiesOf($entry, $this->pendingChange($entry));
        // a text page as typed, built as the save builds it
        $bodies[$this->locale] = PublishChecklist::blocksIn(['blocks' => $this->prose ? $this->writtenBody()['blocks'] : $this->blocks]);
        $builders = [];
        foreach ($this->langBar as $lang) {
            $builders[$lang['code']] = $lang['href'].(str_contains($lang['href'], '?') ? '&' : '?').'builder=1';
        }

        $items = app(PublishChecklist::class)->check($bodies, $this->anchorHost());
        $panel = PreflightPanel::view($items, $this->locale, $builders, PublishChecklist::enforced());
        $this->preflightDrawn = $panel['items'] === [] ? '' : md5((string) json_encode($panel['items']));

        return $panel + [
            'print' => $this->preflightDrawn,
            'shown' => $this->preflightDrawn !== '' && $this->preflightDrawn === $this->preflightShown,
            'ask' => PreflightPanel::toAsk($items, $this->locale, PublishChecklist::enforced()),
        ];
    }

    /** The entry as the form has it: a post with its main category, or a page of its kind. */
    protected function anchorHost(): AnchorHost
    {
        $category = $this->categoryId;

        // read once however many languages and panels ask
        return $this->type === 'post'
            ? AnchorHost::post(fn (): ?Taxonomy => once(fn (): ?Taxonomy => $category === null ? null : Taxonomy::query()->whereKey($category)->first()))
            : AnchorHost::page(PageKind::tryFrom($this->pageKind));
    }

    /** The page was drawn and is on its way to the browser: from now on it holds this list. */
    public function rendered(): void
    {
        $this->preflightShown = $this->preflightDrawn;
    }

    /**
     * «Thu nhỏ», «Lưu & thu nhỏ», Back: the builder closed, its copy of every block's form is no longer
     * drawn. A layout that is text only again is written in «Soạn thảo» again (design 07).
     */
    public function closeBuilder(): void
    {
        $this->authorizeEditing();
        $this->builderOpen = false;
        if (! $this->prose) {
            $this->switchEditor(toLayout: false);
        }
    }

    /**
     * The draft's own save (see autosave). `$quiet`: a field still to fix leaves what is shown as it is; run
     * again from «Giữ bản của tôi» (not quiet) the reasons show, as a member's own press expects.
     * `$asked`: the member asked for the save (openBuilder), so it runs even with nothing typed.
     */
    private function saveItself(bool $quiet, bool $asked = false): void
    {
        if ($this->stale !== null || ($this->ulid !== null && $this->status !== EntryStatus::Draft->value)) {
            return;
        }
        if (! $asked && ($this->textChanges() === $this->legalWaiting() || ($this->ulid === null && ! $this->worthKeeping()))) {
            return;
        }
        if ($this->ulid === null && ! Gate::allows('fileUnder', [Entry::class, $this->type, $this->type === 'post' ? $this->categoryId : null])) {
            return;   // the member's own save says why; a save by itself does not
        }

        $bag = $this->getErrorBag();
        $shown = new MessageBag($bag instanceof MessageBag ? $bag->getMessages() : []);
        $failed = $this->saveFailed;
        $wasNew = $this->ulid === null;
        $fresh = $this->slugFresh;
        try {
            $entry = $this->persist('autosave');
        } catch (ValidationException $refused) {
            if (! $quiet) {
                throw $refused;
            }
            $this->setErrorBag($shown);
            $this->sayLegalFiles($refused);
            $this->saveFailed = $failed;

            return;
        }
        if (! $entry instanceof Entry) {
            return;
        }
        // a draft that saved itself keeps its link following the title, as before it was saved
        $this->slugFresh = $fresh && ! $this->slugTouched;
        $this->autoSaved = true;
        if ($wasNew) {
            $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.toast_auto_first', ['unit' => $this->unit()])));
        }
    }

    /**
     * The Google preview's address around the slug, composed as publishing will compose it: the
     * site's primary domain, the language prefix and the path before the slug.
     *
     * @return array{base: string, home: string|null, homeSlug: string}
     */
    private function previewAddress(?Entry $entry = null, ?Taxonomy $category = null): array
    {
        if ($this->addressHost === '') {
            $this->addressHost = SeoFields::publicHost();
        }

        return SeoFields::address($this->addressHost, $this->publicPathPrefix($entry, $category), $this->locale, $this->type === 'page');
    }

    /**
     * The locale to edit — a `?locale=` query param when it is one of the site's enabled
     * content-locales (the Pages list's per-language "Sửa"/"Thêm" links carry it), else the site
     * default. #[Locked] $locale then pins it for the component's lifetime so the client can't
     * flip which translation is being written.
     */
    private function resolveLocale(SiteLocale $siteLocale, mixed $requested): string
    {
        if (is_string($requested) && in_array($requested, $siteLocale->enabled(), true)) {
            return $requested;
        }

        return $siteLocale->default();
    }

    /**
     * The language bar's items for a saved entry, when the site writes in more than one language:
     * each version's state from one read of its stored rows (EntryLangStates), each opening this
     * editor in its language (the default language without `?locale=`). $text: the open language's stored
     * version, where the caller holds it, so that a site of one language reads nothing more.
     */
    private function readLangBar(Entry $entry, ?EntryTranslation $text = null): void
    {
        $this->soleVersionOff = ! $this->multiLocale && $entry->status === EntryStatus::Published->value
            && ($text->status ?? $entry->translations()->where('locale', $this->locale)->value('status')) !== EntryStatus::Published->value;
        if (! $this->multiLocale) {
            $this->langBar = [];
            $this->aiBar = [];
            $this->aiMarks = [];
            // no bar reads the month's words here: the Google card keeps what it knows (readSeoAi)

            return;
        }
        $languages = app(SiteLocale::class);
        $default = $languages->default();
        // the versions «Dịch sang N ngôn ngữ» made that nobody saved since («AI vừa dịch — chưa kiểm»)
        $this->aiMarks = EntryAiTranslation::marks($entry->ulid, array_values(array_diff($languages->enabled(), [$default])));
        $this->langBar = LangBar::items(
            EntryLangStates::read($entry->id),
            $languages->enabled(),
            $default,
            $languages->public(),
            $this->locale,
            EntryLangStates::FIELDS,
            static fn (string $code): string => route('admin.entries.edit', ['ulid' => $entry->ulid] + ($code !== $default ? ['locale' => $code] : [])),
            array_keys($this->aiMarks),
        );
        // in a section the plan does not give, nothing the AI writes could be kept: the languages stay, its button goes
        $this->aiBar = $this->type === 'post' && app(SectionWrites::class)->closedNameOf($entry) !== null
            ? [] : $this->readAiBar(fn (): bool => $this->user()->can('update', $entry), $this->langBar, $entry);
        // the month's words read for the bar serve the Google card too (readSeoAi); none read, it keeps its own
        $this->seoAiLeft = $this->aiBar['left'] ?? $this->seoAiLeft;
        $this->seoAiQuotaTip = $this->aiBar['quotaTip'] ?? $this->seoAiQuotaTip;
    }

    /**
     * A block of «Thêm Khối» (the end of the page) or of «Chọn khối để chèn» (at $at, the place chosen
     * on the page in «Trình dựng»; anything that is not a place in this language's layout is the end),
     * its form opened; or «Thêm đoạn văn bản» of «Soạn thảo». Returns where it went, or null when nothing
     * was added (a kind this builder does not offer, a page that already holds the most blocks).
     */
    public function addBlock(string $type, mixed $at = null): ?int
    {
        $this->authorizeEditing();
        if (! in_array($type, $this->addableTypes(), true)) {
            $this->refuseBlocks(Cast::string(__('entries.block_unsupported', ['type' => $type])));

            return null;
        }
        if ($this->blockCount() >= ValidPageJson::MAX_BLOCKS) {
            $this->refuseBlocks(Cast::string(__('entries.pb.err_full', ['max' => ValidPageJson::MAX_BLOCKS])));

            return null;
        }

        $this->resetErrorBag('blocks');
        // A block added to a written body makes it a layout: the document becomes its first block.
        $blank = $this->prose && EntryProseBody::isBlank($this->bodyHtml);
        if ($this->prose) {
            $this->leaveProse();
        }

        $place = $this->placeBlocks([['type' => $type, 'props' => $this->defaultProps($type)]], $at);
        if ($blank && in_array($type, [EntryProseBody::TYPE, EntryProseBody::PLAIN_TYPE], true)) {
            $this->proseId = self::idOf($this->blocks[$place]);   // the empty text is written on in the new block
        }

        return $place;
    }

    /**
     * The page builder's «Thêm khối» (board 27 LIB): the listed kinds and the formatted-text block
     * («Đoạn văn», before «Tiêu đề + đoạn ngắn»), which «Soạn thảo» and the block's panel edit as
     * formatted text. Shared blocks and category bands keep it off their lists: there its field is
     * still a raw HTML text area.
     *
     * @return list<string>
     */
    private function addableTypes(): array
    {
        $types = array_values(array_filter(app(ComponentRegistry::class)->listedTypes(), fn (string $type): bool => $type !== EntryProseBody::TYPE));
        $at = array_search('richtext', $types, true);
        array_splice($types, $at === false ? count($types) : $at, 0, [EntryProseBody::TYPE]);

        return $types;
    }

    /**
     * «Nhân bản» on a block in «Trình dựng»: a copy of it right after it, chosen; unsaved. Refused when
     * the page holds the most blocks, or, for a shared block, the most shared blocks.
     */
    public function duplicateBlock(int $index): ?int
    {
        $this->authorizeEditing();
        if ($this->prose || ! array_key_exists($index, $this->blocks)) {
            return null;
        }
        if (count($this->blocks) >= ValidPageJson::MAX_BLOCKS) {
            $this->refuseBlocks(Cast::string(__('entries.pb.err_full', ['max' => ValidPageJson::MAX_BLOCKS])));

            return null;
        }
        $block = $this->blocks[$index];
        if (BlockReference::is($block)) {
            // one more place of a shared block: only where shared blocks may be placed at all
            $this->authorizeSharedPlacing();
        }
        if (BlockReference::is($block) && SharedBlockPicker::referenceCount($this->blocks) >= BlockReference::LIST_MAX) {
            $this->refuseBlocks(Cast::string(__('entries.err_block_refs_too_many', ['max' => BlockReference::LIST_MAX])));

            return null;
        }

        $this->resetErrorBag('blocks');
        // an anchor names one place on the page: the copy goes without it
        if (is_array($block['props'] ?? null)) {
            unset($block['props']['anchor_id']);
        }
        if (! $this->fitsSave([...$this->blocks, $block])) {
            $this->refuseTooBig();

            return null;
        }
        $at = $this->placeBlocks([$block], $index + 1);
        if ($this->lookSplit[$index] ?? false) {
            $this->lookSplit[$at] = true;
        }
        $this->dispatch('bs-toast', text: Cast::string(__('entries.pb.duplicated')));

        return $at;
    }

    /**
     * «Ẩn / hiện với khách» on a block in «Trình dựng»: the block stays in its place, and visitors do not
     * get it ($hide true) or get it again (false); unsaved. The wanted state is named, so the same press
     * sent twice changes nothing more. A shared block's place is not offered the button (board 27), so it
     * is only ever shown again here.
     */
    public function hideBlock(int $index, mixed $hide): void
    {
        $this->authorizeEditing();
        $block = $this->prose ? null : ($this->blocks[$index] ?? null);
        if (! is_array($block) || ! is_bool($hide) || HiddenBlocks::is($block) === $hide || ($hide && BlockReference::is($block))) {
            return;
        }
        unset($block[HiddenBlocks::KEY]);
        if ($hide) {
            $block[HiddenBlocks::KEY] = true;
        }
        // the keys in the order an opened layout has them: shown again, the block is what it was
        $block = BlockIds::keysOf($block) + $block;
        $blocks = $this->blocks;
        $blocks[$index] = $block;
        if ($hide && ! $this->fitsSave($blocks)) {
            $this->refuseTooBig();

            return;
        }
        $this->resetErrorBag('blocks');
        $this->blocks = $blocks;
        $this->dispatch('bs-toast', text: Cast::string(__($hide ? 'entries.pb.hid' : 'entries.pb.shown')));
    }

    /** This screen marks a hidden block and shows it again (hideBlock). */
    private function pasteKeepsHidden(): bool
    {
        return true;
    }

    /** A page body is checked as its save checks it (shared blocks new to the page must be this website's). */
    private function pasteRule(): ValidPageJson
    {
        return app(ValidPageJson::class);
    }

    /** «Thêm Khối» here: its kinds (formatted text too), and a shared block where shared blocks are placed. */
    private function pasteKinds(): array
    {
        return $this->sharedBlocksOffered() ? [...$this->addableTypes(), BlockReference::TYPE] : $this->addableTypes();
    }

    /**
     * A pasted block goes at the end of this language's layout, as a block of «Thêm Khối» does (a written
     * body becomes the layout's first block); refused when the page holds the most blocks, the most shared
     * blocks (for a shared block), or would be larger than a save takes.
     *
     * @param  array{type: string, props: array<string, mixed>}  $block
     */
    private function pastePlaced(array $block): ?int
    {
        $shared = BlockReference::is($block);
        if ($this->blockCount() >= ValidPageJson::MAX_BLOCKS) {
            $this->refuseBlocks(Cast::string(__('entries.pb.err_full', ['max' => ValidPageJson::MAX_BLOCKS])));

            return null;
        }
        if ($shared && $this->sharedCapReached()) {
            $this->refuseBlocks(Cast::string(__('entries.err_block_refs_too_many', ['max' => BlockReference::LIST_MAX])));

            return null;
        }
        if (! $this->fitsSave([...($this->prose ? $this->proseLayout() : $this->blocks), $block])) {
            $this->refuseTooBig();

            return null;
        }
        if ($this->prose) {
            $this->leaveProse();
        }

        return $this->placeBlocks([$block], null);
    }

    /** Why a change of the layout was refused, shown over the page in «Trình dựng» until closed or the next change goes through. */
    private function refuseBlocks(string $why): void
    {
        $this->addError('blocks', $why);
        $this->blocksNote++;
    }

    /** How many blocks this language's body holds (a written body is one, or none when blank). */
    private function blockCount(): int
    {
        return $this->prose ? ($this->proseHead !== null ? 1 : 0) + (EntryProseBody::isBlank($this->bodyHtml) ? 0 : 1) : count($this->blocks);
    }

    /**
     * Puts $new into this language's layout at $at (a whole number from 0 to the number of blocks;
     * anything else is the end), the first of them chosen, each with a new block id (BlockIds: a copy,
     * a template or a ready-made block is a block of its own). The «Trình bày» split state of the blocks
     * after it moves with them. Returns where the first one went.
     *
     * @param  list<array<string, mixed>>  $new
     */
    private function placeBlocks(array $new, mixed $at): int
    {
        // a block that comes in is a new block: a new id, made from no other language's block
        foreach ($new as $i => $block) {
            unset($block['id'], $block['src']);
            $new[$i] = ['id' => BlockIds::fresh()] + $block;
        }
        $blocks = $this->blocks;
        $n = count($blocks);
        $place = is_int($at) && $at >= 0 && $at <= $n ? $at : $n;
        array_splice($blocks, $place, 0, $new);
        $this->blocks = $blocks;
        $split = [];
        foreach ($this->lookSplit as $i => $on) {
            $split[$i >= $place ? $i + count($new) : $i] = $on;
        }
        $this->lookSplit = $split;
        $this->closePickSearch();
        $this->openBlock = $place;

        return $place;
    }

    /**
     * The body as a block list, whatever its blocks are (no written-text reading). A block saved
     * without a block id gets one here (BlockIds::assign, by its place in this version), so the next
     * save stores it; one put back by «Hoàn tác» keeps its own. `converted` is left as it is: it tells
     * that the stored body still has to be kept as a version, which stays true until a save.
     *
     * @param  list<array{type: string, props: array<string, mixed>}>  $blocks
     */
    private function openLayout(array $blocks): void
    {
        $this->openBlock = null;
        $this->prose = false;
        /** @var list<array{type: string, props: array<string, mixed>}> $blocks a block keeps its type and props */
        $blocks = BlockIds::assign($blocks, $this->blockSeed());
        $this->blocks = $this->layoutForEditor($blocks);
        $this->bodyHtml = '';
        $this->proseLook = [];
        $this->proseHead = null;
    }

    /**
     * Which editor the body opens in (EntryProseBody::read): the rich editor for a written body, the
     * block list for a layout. Nothing is written: a converted body is saved by the person's save.
     *
     * A body loaded whole in place starts «Hoàn tác» again ($whole); one put back by «Hoàn tác», or a paste
     * of «Mã trang», does not: the stored body is still the one it was, so a mark that it was shown
     * converted stays until the save that keeps a revision of it.
     *
     * @param  list<array{type: string, props: array<string, mixed>}>  $blocks
     */
    private function openBody(array $blocks, bool $whole = true): void
    {
        $this->showUpgradeAgain();
        if ($whole) {
            $this->layoutEpoch++;
            $this->converted = false;
        }
        $this->openBlock = null;
        $prose = app(EntryProseBody::class)->read($blocks);
        // a page band leads a written body on a page only (a post has no «Trình dựng» to show it in)
        if ($prose === null || ($prose['head'] !== null && $this->type !== 'page')) {
            $this->openLayout($blocks);

            return;
        }

        $this->prose = true;
        $this->blocks = [];
        $this->bodyHtml = $prose['html'];
        $this->proseId = self::textIdIn(BlockIds::assign($blocks, $this->blockSeed()));
        $this->proseLook = $prose['look'];
        $this->proseHead = $this->headWithId($prose['head']);
        $this->converted = $this->converted || $prose['converted'];
    }

    /**
     * The page band with the block id it has, or gets by its place (the first: BlockIds), so text copied
     * from the editor before a save still finds it.
     *
     * @param  array<string, mixed>|null  $head
     * @return array<string, mixed>|null
     */
    private function headWithId(?array $head): ?array
    {
        if ($head === null) {
            return null;
        }
        /** @var array<string, mixed> $kept a block keeps its type and props */
        $kept = BlockIds::assign([$head], $this->blockSeed())[0];

        return $kept;
    }

    /**
     * The written body as the layout it is stored as, in the editor's form: the page band (as it is),
     * then the document ($html, else the form's) as its one formatted-text block (none when blank).
     * Blocks without an id get the one their place gives (BlockIds), as on opening.
     *
     * @return list<array<string, mixed>>
     */
    private function proseLayout(?string $html = null): array
    {
        $html ??= $this->bodyHtml;
        $blocks = $this->proseHead !== null ? [$this->proseHead] : [];
        if (! EntryProseBody::isBlank($html)) {
            $blocks[] = ['type' => EntryProseBody::TYPE, 'props' => $this->proseLook + ['html' => $html]];
        }

        /** @var list<array<string, mixed>> $layout */
        $layout = BlockIds::assign($blocks, $this->blockSeed());

        return $layout;
    }

    /**
     * The written body as stored blocks (a text-only page's band, then its one formatted-text block, or
     * none when empty). A picture that is not one of this site's library pictures refuses: saving would
     * drop it.
     *
     * @return list<array<string, mixed>>
     */
    private function proseBlocks(): array
    {
        $written = $this->writtenBody();
        if ($written['foreign'] > 0) {
            throw ValidationException::withMessages(['bodyHtml' => __('entries.ed.body_foreign_images', ['n' => $written['foreign']])]);
        }

        return $written['blocks'];
    }

    /**
     * The written body as blocks, a text-only page's band, as it is, in front of its text, and how many
     * pictures are not this site's.
     *
     * @return array{blocks: list<array<string, mixed>>, foreign: int}
     */
    private function writtenBody(): array
    {
        $written = app(EntryProseBody::class)->write(PlainText::lines($this->bodyHtml, trim: false), $this->proseLook);
        if ($this->proseHead !== null) {
            $written['blocks'] = [$this->proseHead, ...$written['blocks']];
        }

        return $written;
    }

    /**
     * The written body becomes the first block of a layout (the block list takes over), still in the
     * editor's form: its pictures are checked and named by id when the layout is saved.
     */
    private function leaveProse(): void
    {
        // the ids the stored blocks get by their place (BlockIds): text copied from them still finds them
        $this->blocks = $this->proseLayout(PlainText::lines($this->bodyHtml, trim: false));
        $this->proseId = self::textIdIn($this->blocks);
        $this->prose = false;
        $this->bodyHtml = '';
        $this->proseLook = [];
        $this->proseHead = null;
        $this->resetErrorBag('bodyHtml');
    }

    /**
     * The id of the only text among $blocks (of these kinds: those a written body is made from); '' for
     * none, or for several, which became one text no block holds.
     *
     * @param  array<array-key, mixed>  $blocks
     * @param  list<string>  $kinds
     */
    private static function textIdIn(array $blocks, array $kinds = [EntryProseBody::TYPE, EntryProseBody::PLAIN_TYPE]): string
    {
        $texts = array_filter($blocks, static fn (mixed $block): bool => is_array($block) && in_array($block['type'] ?? null, $kinds, true));

        return count($texts) === 1 ? self::idOf(reset($texts)) : '';
    }

    private static function idOf(mixed $block): string
    {
        return is_array($block) ? BlockIds::valid($block['id'] ?? null) ?? '' : '';
    }

    /**
     * The other editor for the same body, which is not an edit: «Trình dựng» opened on a page band led
     * text (the layout is the band and the text), or closed on a layout that is text only again (it is
     * written in «Soạn thảo» again, design 07). A body with no unsaved edit still has none after.
     */
    private function switchEditor(bool $toLayout): void
    {
        $clean = $this->saved !== [] && $this->bodyHtml === ($this->saved['bodyHtml'] ?? null)
            && $this->blocksHash() === ($this->saved['blocks'] ?? null);
        if ($toLayout) {
            $this->leaveProse();
        } else {
            $text = EntryProseBody::held($this->blocks);
            if ($text === null || ($text['head'] !== null && $this->type !== 'page')) {
                return;
            }
            $this->proseId = self::textIdIn($this->blocks);
            $this->prose = true;
            $this->blocks = [];
            $this->openBlock = null;
            $this->lookSplit = [];
            $this->closePickSearch();
            $this->bodyHtml = $text['html'];
            $this->proseLook = $text['look'];
            $this->proseHead = $text['head'];
            // blocks became one text: the save keeps the old body as a revision first, as on opening
            $this->converted = $this->converted || $text['converted'];
            $this->resetErrorBag('blocks');
            // the writing area was not on the page: the browser starts it with this text
            $this->dispatch('admin-editor-set-html', target: 'bodyHtml', html: $this->bodyHtml);
            $this->js("document.dispatchEvent(new Event('bs-rich-editors-remount'))");
        }
        // a body loaded whole in the other editor: «Hoàn tác» starts again
        $this->layoutEpoch++;
        if ($clean) {
            $this->saved['bodyHtml'] = $this->bodyHtml;
            $this->saved['blocks'] = $this->blocksHash();
        }
    }

    /**
     * «Hoàn tác» / «Làm lại» of «Trình dựng»: the layout the browser kept goes back, in one call — only
     * from the version the browser saw ($baseVersion; another change in between, this request's own
     * field updates included, refuses it: «Trang vừa thay đổi») and only in a layout's shape
     * (ClientLayout::restorable: the kinds, the most blocks and bytes). A field still being typed in
     * the step comes back as it was, for the save to check, as it does when typed. An empty layout, or
     * one formatted-text block, is the written body again (the rule removeBlock follows); plain-text
     * blocks stay blocks. Returns the layout's version once put back, or null when refused (nothing
     * changes, the history stays). A refusal writes nothing into the form: the builder says why itself,
     * from the version it gets back (newer than the one it named: «Trang vừa thay đổi»; the same: the
     * layout is not taken). A page's step holds its «Khung trang» too ($frame, JSON), put back with the
     * layout; a step without one leaves the frame as it is.
     */
    public function restoreLayout(mixed $json, mixed $baseVersion, mixed $frame = null): ?int
    {
        $this->authorizeEditing();
        $changedHere = $this->layoutPrintIn !== null && $this->layoutPrint() !== $this->layoutPrintIn;
        if (! is_int($baseVersion) || $baseVersion !== $this->layoutVersion || $changedHere) {
            return null;
        }
        $stored = is_string($json) ? $this->restorable($json) : null;
        if ($stored === null) {
            return null;
        }

        $this->showUpgradeAgain();
        $this->restoreFrame($frame);
        $wasProse = $this->prose;
        $wasBlank = $wasProse && EntryProseBody::isBlank($this->bodyHtml);
        $layout = $this->normalizeBlocks($stored);
        if ($layout === [] || (count($layout) === 1 && $layout[0]['type'] === EntryProseBody::TYPE)) {
            $this->openBody($layout, whole: false);
        } else {
            $this->openLayout($layout);
            // the text comes back as the block it was; under another id by now, it is the only one of its kind
            // (an empty text went on in a block added to it, of either kind: the first with no words of its own)
            if ($wasProse && ! in_array($this->proseId, array_map(self::idOf(...), $this->blocks), true)) {
                $this->proseId = $wasBlank
                    ? self::idOf(array_find($this->blocks, static fn (array $block): bool => in_array($block['type'], [EntryProseBody::TYPE, EntryProseBody::PLAIN_TYPE], true)
                        && EntryProseBody::isBlank(Cast::string(data_get($block, 'props.html')))))
                    : self::textIdIn($this->blocks, [EntryProseBody::TYPE]);
            }
        }
        $this->lookSplit = [];
        $this->closePickSearch();
        $this->resetErrorBag(['blocks', 'bodyHtml']);
        if ($this->prose) {
            // the writing area shows the text put back; it starts if it was not on the page
            $this->dispatch('admin-editor-set-html', target: 'bodyHtml', html: $this->bodyHtml);
            if (! $wasProse) {
                $this->js("document.dispatchEvent(new Event('bs-rich-editors-remount'))");
            }
        }

        return $this->layoutPrint() !== $this->layoutPrintIn ? $this->layoutVersion + 1 : $this->layoutVersion;
    }

    /**
     * The blocks of a layout the browser kept, when «Hoàn tác» / «Làm lại» may put it back; else null.
     *
     * @return list<array{type: string, props: array<string, mixed>, id?: string, src?: string}>|null
     */
    private function restorable(string $json): ?array
    {
        return strlen($json) <= 2 * ValidPageJson::MAX_BYTES && $this->ulid !== null
            ? app(ClientLayout::class)->restorable($json)
            : null;
    }

    /** Whether «Hoàn tác» would take this layout back, as it is in the form now, once something took its place. */
    private function canComeBack(): bool
    {
        $json = json_encode($this->prose ? $this->proseLayout() : $this->blocks, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $json !== false && $this->restorable($json) !== null;
    }

    /**
     * «Xóa khối» on a block's row: the block leaves this language's layout, unsaved. The editor's form
     * asks first and says «Đã xóa khối»; «Trình dựng» asks nothing and says it itself, with «Hoàn tác»
     * ($quiet). «Bỏ khỏi trang» on a shared block names the block it means ($ref, its ulid): when
     * another block is at that place by now (the same press sent twice), nothing goes.
     */
    public function removeBlock(int $index, mixed $ref = null, bool $quiet = false): void
    {
        $this->authorizeEditing();
        // a text-only page's band, the first row: it goes, the text stays
        if ($this->prose && $index === 0 && $ref === null && $this->proseHead !== null) {
            $this->proseHead = null;
            if (! $quiet) {
                $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.block_removed')));
            }

            return;
        }
        if (! array_key_exists($index, $this->blocks)) {
            return;
        }
        if (is_string($ref) && BlockReference::ulid($this->blocks[$index]) !== strtoupper($ref)) {
            return;
        }

        $blocks = $this->blocks;
        array_splice($blocks, $index, 1);
        $this->blocks = $blocks;
        $this->lookSplit = [];
        $this->closePickSearch();
        // a page that was full has room again: the reason it was refused goes
        $this->resetErrorBag('blocks');
        if ($this->openBlock !== null) {
            $this->openBlock = match (true) {
                $this->openBlock === $index => null,
                $this->openBlock > $index => $this->openBlock - 1,
                default => $this->openBlock,
            };
        }
        if (! $quiet) {
            $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.block_removed')));
        }
        // No block left, or only one formatted text: the body is written text again, in «Soạn thảo» (one
        // hidden from visitors stays a block: written text could not say so).
        if ($blocks === [] || (count($blocks) === 1 && $blocks[0]['type'] === EntryProseBody::TYPE && ! HiddenBlocks::is($blocks[0]))) {
            /** @var array<string, mixed> $props */
            $props = $blocks === [] ? [] : $blocks[0]['props'];
            $html = $props['html'] ?? '';
            $this->prose = true;
            $this->blocks = [];
            $this->openBlock = null;
            $this->bodyHtml = is_string($html) ? $html : '';
            $this->proseId = self::textIdIn($blocks);
            $this->proseLook = $props !== [] ? EntryProseBody::look($props) : [];
            $this->resetErrorBag('blocks');
            // the writing area was not on the page: the browser starts it now
            $this->js("document.dispatchEvent(new Event('bs-rich-editors-remount'))");
        }
    }

    /**
     * «Xóa» on the written body's row in «Trình dựng» (asked first in the browser): all of this language's
     * text goes, unsaved; the writing area shows it empty.
     */
    public function clearProse(): void
    {
        $this->authorizeEditing();
        if (! $this->prose) {
            return;
        }
        $this->bodyHtml = '';
        $this->showUpgradeAgain();
        $this->resetErrorBag(['bodyHtml', 'blocks']);
        $this->dispatch('admin-editor-set-html', target: 'bodyHtml', html: '');
        $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.block_removed')));
    }

    /**
     * A block list sent whole keeps positions as its keys; one sent while the body is written makes
     * it a layout. A typed link anchor is settled as «Trình dựng» does everywhere (settleAnchor).
     */
    public function updatedBlocks(mixed $value, ?string $key = null): void
    {
        // Rows are drawn by position: a list sent whole keeps positions as its keys.
        /** @var mixed $sent the client sends any shape */
        $sent = $this->blocks;
        if ($key === null && is_array($sent) && ! array_is_list($sent)) {
            /** @var list<array<string, mixed>> $list */
            $list = array_values($sent);
            $this->blocks = $list;
        }
        // A block list sent whole while the body is written: it becomes a layout, the document first.
        if ($key === null && $this->prose && $this->blocks !== []) {
            $sent = $this->blocks;
            $this->leaveProse();
            $this->blocks = array_merge($this->blocks, $sent);

            return;
        }

        $this->settleAnchor($value, $key);
    }

    /**
     * "Lưu nháp" / "Lưu" / "Cập nhật" on content that is not live: save, then move the entry to the status
     * picked in «Khi lưu, bài sẽ là» (none picked: the status kept). «Công khai» and «Gửi duyệt» are the
     * publish button's own move (PublishEntry); a draft, a schedule and «Gỡ khỏi website» go through
     * TransitionEntryStatus. A picked «Hẹn giờ đăng» with an empty or past time stops the save first, and so does
     * a new time for a document of the library without its file.
     */
    public function save(): void
    {
        $to = $this->statusChoice();
        $closed = $this->sectionClosed();
        if ($closed !== null) {
            $this->saveClosed($closed, $to);

            return;
        }
        if ($to === EntryStatus::Scheduled->value && $this->status === EntryStatus::Published->value && $this->textChanges() > 0) {
            // edited after «Hẹn giờ đăng» was picked: the save would put the edits on the website and then take it
            // off until the time; the pick is dropped, so the next save updates the website as it is
            $this->forgetChoice();
            $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.sched_live_dirty', ['unit' => $this->unit()])), stay: true, close: Cast::string(__('admin.close')));

            return;
        }
        if ($to === EntryStatus::Published->value || $to === EntryStatus::Pending->value) {
            $this->publish();

            return;
        }
        $schedulable = $this->schedulable();
        if ($schedulable && $this->refuseSchedule()) {
            return;
        }
        if ($to === EntryStatus::Scheduled->value && $this->legalUnready()) {
            return;
        }
        if ($to === null && $schedulable && $this->refuseTimeWithoutFile()) {
            return;
        }
        $entry = $this->persist('save');
        if (! $entry instanceof Entry) {
            return;
        }
        $this->autoSaved = false;
        if ($this->saveFailed) {
            // made, but a part was refused (a new page's typed place): the form says so, never a success
            return;
        }
        // «Gỡ khỏi website lúc» first; one before a schedule that this save moves earlier, or takes back to a
        // draft, waits for the move
        $expiryWaits = false;
        if (! $this->applyExpiry($entry, $schedulable || $to === EntryStatus::Scheduled->value, $expiryWaits, $to)) {
            return;
        }
        if ($this->heldSave !== null && $to === null) {
            // into the pending change: visitors keep the live version
            $this->dispatch('bs-toast', text: $this->heldToast($this->governingWorkflow()));

            return;
        }
        if ($to !== null) {
            if ($this->moveStatus($entry, $to) && (! $expiryWaits || $this->applyExpiry($entry->refresh()))) {
                $at = $to === EntryStatus::Scheduled->value ? ScheduleInput::parse($this->scheduleLoaded) : null;
                $at = $at !== null ? app(SiteTime::class)->forDisplay($at) : null;
                $this->dispatch('bs-toast', text: match (true) {
                    $at !== null => __('entries.scheduled_set_at', ['date' => $at->format('d/m/Y'), 'time' => $at->format('H:i')]),
                    $this->folded => __('entries.chg.t_folded', ['noun' => $this->changeNoun()]),
                    default => __('entries.ed.toast_kept', ['status' => $this->statusPill()['label']]),
                });
            }

            return;
        }
        if ($schedulable && ! $this->moveSchedule($entry)) {
            return;
        }
        if ($expiryWaits && ! $this->applyExpiry($entry->refresh())) {
            return;
        }

        $time = app(SiteTime::class)->forDisplay(CarbonImmutable::now())?->format('H:i') ?? '';
        $this->dispatch('bs-toast', text: $this->status === 'draft'
            ? __('entries.ed.toast_draft', ['time' => $time])
            : __('entries.ed.toast_kept', ['status' => $this->statusPill()['label']]));
    }

    /**
     * «Gỡ khỏi website» in a section the plan does not give, where the form has no save to carry the status:
     * it applies at once, to the post as stored. A form opened read only keeps this button until it is opened
     * again, so it still does that alone when the plan gives the section by now: what the form read is never
     * written, a colleague's text stays. Anywhere else the status goes with the save.
     */
    public function takeOffline(): void
    {
        $this->authorizeEditing();
        $closed = $this->sectionClosed();
        if ($this->status !== EntryStatus::Published->value || ($closed === null && $this->sectionShut === null)) {
            return;
        }
        $this->statusTo = EntryStatus::Archived->value;
        try {
            // the section given again leaves one thing to say: a workflow switched on since the form was opened
            $this->saveClosed($closed ?? ($this->governingWorkflow() !== null ? Cast::string(__('entries.workflow_governed')) : null), $this->statusChoice());
        } finally {
            if ($this->status === EntryStatus::Published->value) {
                $this->forgetChoice();   // refused: this form has no save that would clear the pick
            }
        }
    }

    /** The name of the section the form is in when the website's plan does not give it: the form is read only. */
    private function closedSection(): ?string
    {
        return $this->ulid === null && $this->type === 'post' ? app(SectionWrites::class)->closedName($this->sectionKey) : $this->sectionShut;
    }

    /** Why nothing written in this form can be saved (SectionWrites: the plan does not give the post's section), or null. */
    private function sectionClosed(): ?string
    {
        $sections = app(SectionWrites::class);

        return $this->ulid === null || $this->type !== 'post' || ! $sections->limits() ? null : $sections->refusal($this->resolveOrFail($this->ulid));
    }

    /**
     * A save in a section the plan does not give: the post still leaves the website or its schedule, and its end
     * time still changes, without the text being written. What is typed stays in the form, and $why says it is
     * not saved (null: nothing in the way, as in takeOffline()).
     */
    private function saveClosed(?string $why, ?string $to): void
    {
        $entry = $this->resolveOrFail(Cast::string($this->ulid));
        $this->authorize('update', $entry);
        $this->resetErrorBag();
        $off = in_array($to, [EntryStatus::Draft->value, EntryStatus::Archived->value], true);
        $timed = $this->expiresAt !== $this->expiresLoaded;
        if ($off || ($timed && $to === null)) {
            $waits = false;
            if (! $this->applyExpiry($entry, false, $waits, $to) || ($off && ! $this->moveStatus($entry, (string) $to))
                || ($waits && ! $this->applyExpiry($entry->refresh()))) {
                return;
            }
            $this->dispatch('bs-toast', text: Cast::string(match (true) {
                $to === EntryStatus::Archived->value => __('entries.ro_toast_off'),
                $off => __('entries.status_changed'),
                default => $this->expiryPanel()['hint'] ?? '',
            }));
            if ($this->textChanges() === 0) {
                return;
            }
        }
        if ($why !== null) {
            $this->saveFailed = true;
            $this->addError('workflow', $why);
        }
    }

    /** "Đăng" / "Cập nhật" (live content) / "Gửi duyệt" (no right to publish): save, then publish or send. */
    public function publish(): void
    {
        // on live content this is «Cập nhật» (or «Gửi duyệt» without the right to publish): a held save refused names that move
        $this->changeAct = $this->mayPublish ? 'apply' : 'submit';
        if ($this->legalUnready()) {
            return;
        }
        $entry = $this->persist('publish');
        if (! $entry instanceof Entry || $this->saveFailed) {
            // nothing put on the website after a save refused in part (a new page's typed place)
            return;
        }
        // a cleared or moved end time comes before the publish, which refuses one already past; one before the
        // schedule of a scheduled post waits for the publish, which puts it up now (PublishEntry)
        $expiryWaits = false;
        if (! $this->applyExpiry($entry, $entry->status === EntryStatus::Scheduled->value, $expiryWaits)) {
            return;
        }
        if ($this->heldSave !== null) {
            // into the pending change: visitors keep the live version
            $this->dispatch('bs-toast', text: $this->heldToast($this->governingWorkflow()));

            return;
        }
        $was = $this->status;

        try {
            $done = app(PublishEntry::class)->attempt($entry, $this->locale, $this->user());
            $this->status = $done['status'];
            // live now: the end time that waited is written; a refusal is said under its field, the input kept
            $expiryRefused = $expiryWaits && ! $this->applyExpiry($entry->refresh());
            $typed = $this->expiresAt;
            $this->loadDates($entry);
            if ($expiryRefused) {
                $this->expiresAt = $typed;
            }
            $this->autoSaved = false;
            $this->forgetChoice();
            $this->liveAddress = $this->routedAddress($entry->id);
            $this->readLangBar($entry->refresh());   // the version is live now: what «Dịch lại» writes to follows it
            $unit = $this->unit();
            $inline = static fn (string $code): string => (string) __('entries.lang_inline', ['name' => LangName::short($code)]);
            $this->dispatch('bs-toast', text: match (true) {
                // published, yet visitors can open no version: say so, with the reason
                $this->status === 'published' && $this->noVersionOpen() => __('entries.ed.toast_published_unseen', ['lang' => $inline($this->locale), 'main' => $inline(app(SiteLocale::class)->default())]),
                // the open language is closed to visitors: only the default version is there for them, taken along or back with the page
                $this->status === 'published' && $was !== 'published' && ! $this->openLanguagePublic() && $this->mainVersionLive() => __('entries.ed.toast_published_main', ['unit' => $unit, 'lang' => $inline($this->locale), 'main' => $inline(app(SiteLocale::class)->default())]),
                $this->status === 'published' && ! $this->openLanguagePublic() => __('entries.ed.toast_lang_closed', ['lang' => $inline($this->locale)]),
                $this->status === 'published' && $was !== 'published' && $done['with'] !== null => __('entries.ed.toast_published_with', ['unit' => $unit, 'lang' => $inline($this->locale), 'main' => $inline($done['with'])]),
                $this->status === 'published' && $was !== 'published' => __('entries.ed.toast_published', ['unit' => $unit]),
                $this->status === 'published' => __('entries.ed.toast_updated'),
                $this->status === 'pending' => __('entries.ed.toast_sent', ['unit' => $unit]),
                default => __('entries.ed.toast_kept', ['status' => $this->statusPill()['label']]),
            });
        } catch (RouteConflictException $e) {
            $this->addressTaken($e, $entry);
        } catch (ExpiredContentException $refused) {
            // past its end time: saved, not put back up; the end time is moved or cleared first
            $this->addError('workflow', $refused->getMessage());
        } catch (PublishBlockedException $blocked) {
            // saved as it was (a draft stays a draft), not put live: «Chưa đăng được» names the errors
            $this->blocked($blocked);
        } catch (WorkflowGovernedException) {
            // A tab that still shows the tier-1 button after the flow was switched on: the
            // draft is saved, and the next render swaps in the approval block.
            $this->addError('workflow', __('entries.workflow_governed'));
        } catch (AuthorizationException $refused) {
            // no longer this member's to publish: what was saved stays
            $this->addError('workflow', SectionReadOnlyException::said($refused) ?? EntryRefusal::for($this->user(), $entry, 'status'));
        } catch (Throwable $e) {
            $this->addError('workflow', $this->conflict($e));   // what was saved stays; the step that met the other write is taken back
        }
    }

    /** Whether visitors can open no version of the saved entry (as the language bar read it; none on a one-language site). */
    private function noVersionOpen(): bool
    {
        return $this->langBar !== [] && array_filter($this->langBar, static fn (array $version): bool => $version['live'] && $version['public']) === [];
    }

    /**
     * «Chưa đăng được» (board 07 `_builderBlock`): the content still holds errors of «Kiểm tra trước khi
     * đăng»; the first three, each with its language, and where to see them all.
     */
    private function blocked(PublishBlockedException $blocked): void
    {
        $shown = array_map(static fn (array $e): string => LangName::short($e['locale']).' · '.$e['text'], array_slice($blocked->errors, 0, 3));
        $this->refusal = [
            'title' => Cast::string(__('entries.pf.dlg_title')),
            'text' => Cast::string(__('entries.pf.dlg_text', ['n' => count($blocked->errors)]))."\n".implode("\n", $shown)
                .(count($blocked->errors) > 3 ? "\n…" : '')."\n".Cast::string(__('entries.pf.dlg_where')),
            'reload' => false,
        ];
    }

    /**
     * A publication refused because an address it would write is taken: the page's own (under its link
     * field), its default version's going up with the open one, or one of its sub-pages' that it moves along
     * (the open link is free, so the sentence names the other address instead, above the form).
     */
    private function addressTaken(RouteConflictException $e, Entry $entry): void
    {
        if ($e->subPageOf($entry->id)) {
            $this->addError('workflow', __('entries.subpage_path_taken', ['path' => $e->address($this->locale)]));

            return;
        }
        // the default version's address, going up with the open one: this link field is not the one to change
        if ($e->locale !== null && $e->locale !== $this->locale) {
            $this->addError('workflow', __($e->reserved() ? 'entries.version_path_reserved' : 'entries.version_path_taken', [
                'lang' => __('entries.lang_inline', ['name' => LangName::short($e->locale)]), 'path' => $e->address(),
            ]));

            return;
        }
        $this->addError('slug', __($e->reserved() ? 'entries.slug_reserved' : 'entries.slug_conflict'));
    }

    /**
     * The post as stored, when the closed section it is in still takes this move of its workflow
     * (SectionWrites::allowsMove()); else null, and persist() says why. One approved for later is not moved
     * from here in any section: only «Hủy hẹn giờ» takes its time back.
     */
    private function movableAsStored(string $key): ?Entry
    {
        $entry = $this->resolveOrFail(Cast::string($this->ulid));
        $this->authorize('update', $entry);
        if ($entry->approvedForLater()) {
            return null;
        }
        $workflow = app(EntryWorkflowResolver::class)->forEntry($entry);

        return $workflow !== null && app(SectionWrites::class)->allowsMove($entry, $workflow, $key) ? $entry : null;
    }

    /** The language a post moved without a save is moved in: the tab's when the post has it, else the website's default, else its first version. */
    private function storedLocale(Entry $entry): string
    {
        foreach ([$this->locale, app(SiteLocale::class)->default()] as $locale) {
            if ($entry->translationFor($locale) !== null) {
                return $locale;
            }
        }

        return Cast::string($entry->translations()->orderBy('id')->value('locale'), $this->locale);
    }

    /**
     * Move the post along its workflow (design screen 2 action bar). Persists first, exactly
     * like publish(), so an unsaved post can be submitted in one move; a post in a section the plan does
     * not give is moved as stored, where that section still takes the move. The engine is the only
     * judge of the move — the pre-checks below just put the failure on the right field.
     */
    public function applyTransition(string $key): void
    {
        $this->resetErrorBag(['workflow', 'transitionNote', 'assignTo']);

        // the save this move starts with is what a held change refuses (nothing moved): «Chưa lưu được thay đổi»
        $this->changeAct = 'save';
        $closed = $this->sectionClosed();
        // a move a section the plan does not give still takes: the text stays in the form, unsaved, and no version is made
        $stored = $closed !== null ? $this->movableAsStored($key) : null;
        if ($closed === null && $this->legalStepUnready($key)) {
            return;
        }
        $entry = $stored ?? $this->persist('transition', $key);
        if (! $entry instanceof Entry || ! $this->applyExpiry($entry)) {
            return;
        }
        $this->status = $entry->status;

        $workflow = app(EntryWorkflowResolver::class)->forEntry($entry);
        if ($workflow === null) {
            $this->addError('workflow', __('admin.wfb.err_not_governed'));

            return;
        }

        $transition = $workflow->transitions()->where('key', $key)->first();
        if (! $transition instanceof WorkflowTransition) {
            $this->addError('workflow', __('admin.wfb.err_stale'));

            return;
        }

        $note = trim($this->transitionNote);
        if ($transition->requires_note && $note === '') {
            $this->addError('transitionNote', __('admin.wfb.note_missing'));

            return;
        }

        // A hand-off only exists on the note modal (design screen 2); a value left over from a
        // cancelled modal must not ride along on a plain move. And it may only name someone who
        // can act at the destination — never an arbitrary (or another site's) users.id from the
        // wire payload.
        $assignTo = $transition->requires_note ? $this->assignTo : null;
        if ($assignTo !== null && ! array_key_exists($assignTo, $this->assignableMembers($workflow, $transition->to_state, $entry))) {
            $this->addError('assignTo', __('admin.wfb.assignee_invalid'));

            return;
        }

        $moved = $stored !== null ? $this->storedLocale($stored) : $this->locale;
        // off the website, a version keeps its own «published»: visitors had it only while the post was up
        $mainWasLive = $entry->status === EntryStatus::Published->value && $this->mainVersionLive();
        try {
            $destination = app(ApplyEntryWorkflowTransition::class)->handle(
                $entry, $moved, $this->user(), $key, $note !== '' ? $note : null, $assignTo,
            );
        } catch (RouteConflictException $e) {
            $this->addressTaken($e, $entry);

            return;
        } catch (InvalidTransitionException) {
            // Another tab moved the post first, or the flow was reconfigured under this one.
            $this->addError('workflow', __('admin.wfb.err_stale'));

            return;
        } catch (ExpiredContentException $refused) {
            $this->addError('workflow', $refused->getMessage());   // a step that publishes, past the end time

            return;
        } catch (PublishBlockedException $blocked) {
            $this->blocked($blocked);   // a step that publishes or sends for review, its content not ready

            return;
        } catch (AuthorizationException $refused) {
            $this->addError('workflow', EntryRefusal::ofStep($this->user(), $entry, $refused));

            return;
        } catch (EntryNotGovernedException) {
            // NOT a broad RuntimeException: QueryException is one too, and reporting a deadlock
            // as "no workflow here any more" would push the editor toward publishing directly.
            $this->addError('workflow', __('admin.wfb.err_not_governed'));

            return;
        } catch (ModelNotFoundException) {
            $this->staleRow();

            return;
        } catch (Throwable $e) {
            $this->addError('workflow', $this->conflict($e));

            return;
        }

        if ($closed !== null && $this->textChanges() > 0) {
            $this->addError('workflow', $closed);
        }
        $entry->refresh();
        $this->status = $entry->status;
        $this->liveAddress = $this->routedAddress($entry->id);
        $this->transitionNote = '';
        $this->assignTo = null;
        $this->loadTrail($entry->id);
        $folded = $this->changeFolded($entry);
        $this->readLangBar($entry);   // what «Dịch lại» writes to follows the post's status
        // the default version went up with the one moved: said, since this screen shows the other one
        $main = app(SiteLocale::class)->default();
        $mainUp = $moved !== $main && $entry->status === EntryStatus::Published->value && ! $mainWasLive && $this->mainVersionLive();

        $stepLabel = $workflow->states()->where('key', $destination)->value('label');

        $this->dispatch('workflow-moved');   // closes the note modal only on success
        $this->dispatch('bs-toast', text: Cast::string(__('admin.wfb.moved', [
            'action' => $transition->label,
            'step' => is_string($stepLabel) ? $stepLabel : $destination,
        ])).($mainUp ? ' '.Cast::string(__('entries.ed.toast_main_up', ['main' => __('entries.lang_inline', ['name' => LangName::short($main)])])) : '').($folded ? ' '.Cast::string(__('entries.chg.t_folded', ['noun' => $this->changeNoun()])) : ''));
    }

    /** "Xem thêm": the next keyset page of the trail, appended below what is already shown. */
    public function loadMoreTrail(): void
    {
        if ($this->ulid === null || $this->trailCursor === null) {
            return;
        }

        // Re-authorize per request (livewire/update skips the route middleware): the trail
        // carries reviewers' notes, so it is read on the same terms as the entry itself.
        $entry = $this->resolveOrFail($this->ulid);
        $this->authorize('update', $entry);

        $page = app(WorkflowTrail::class)->forEntry($entry->id, self::TRAIL_PAGE, $this->trailCursor);
        $this->trail = array_merge($this->trail, $this->trailRows($page['rows'], $entry->site_id));
        $this->trailCursor = $page['cursor'];
        $this->trailTotal = $page['total'];
    }

    /** (Re)load the first page of the trail — after mount, and after every move. */
    private function loadTrail(int $entryId): void
    {
        $page = app(WorkflowTrail::class)->forEntry($entryId, self::TRAIL_PAGE);
        $this->trail = $this->trailRows($page['rows'], app(CurrentSite::class)->id());
        $this->trailCursor = $page['cursor'];
        $this->trailTotal = $page['total'];
    }

    /**
     * Trail rows as plain state: the timestamp becomes ISO-8601 so it survives the Livewire
     * snapshot (the view renders it relative, in the site's zone), and who moved it a name.
     *
     * @param  list<array{id: int, at: CarbonInterface, actor_id: int|null, transition: string, from: string, to: string, note: string|null}>  $rows
     * @return list<array{id: int, at: string, actor: string|null, transition: string, from: string, to: string, note: string|null}>
     */
    private function trailRows(array $rows, int $siteId): array
    {
        $names = SitePersonName::named(array_column($rows, 'actor_id'), $siteId);

        return array_map(static fn (array $row): array => [
            'id' => $row['id'],
            'at' => $row['at']->toIso8601String(),
            'actor' => $row['actor_id'] === null ? null : ($names[$row['actor_id']] ?? SitePersonName::left()),
            'transition' => $row['transition'],
            'from' => $row['from'],
            'to' => $row['to'],
            'note' => $row['note'],
        ], $rows);
    }

    /**
     * The active workflow governing the PICKED category's section, or null (tier-1). Memoized
     * per request (the component instance lives one request), keyed by the category so a
     * category change inside the same request is never answered from the previous pick.
     */
    private function governingWorkflow(): ?Workflow
    {
        if ($this->type !== 'post' || $this->categoryId === null) {
            return null;
        }

        if ($this->workflowMemoFor !== $this->categoryId) {
            $category = Taxonomy::query()->whereKey($this->categoryId)->first();
            $this->workflowMemo = $category instanceof Taxonomy ? app(EntryWorkflowResolver::class)->forCategory($category) : null;
            $this->workflowMemoFor = $this->categoryId;
        }

        return $this->workflowMemo;
    }

    /**
     * Everything the "Trạng thái duyệt" block renders — stages, the current one, the user's
     * transitions (with hand-off candidates for the note ones) and the hints around them. A
     * flat set of queries: states, allowed transitions, and ONE members lookup per distinct
     * destination that a note transition can reach.
     *
     * @return array{
     *     name: string,
     *     steps: list<array{key: string, label: string, is_published: bool, is_terminal: bool, is_initial: bool, state: 'done'|'current'|'todo'}>,
     *     current: array{index: int, label: string, is_published: bool},
     *     next_label: string|null,
     *     pre_workflow: bool,
     *     is_live: bool,
     *     assignee: string|null,
     *     missing: list<string>,
     *     actions: list<array{key: string, label: string, to_label: string, to_published: bool, note: bool, members: list<array{id: int, name: string}>}>,
     * }
     */
    private function workflowPanel(Workflow $workflow, ?Entry $entry): array
    {
        $states = $workflow->states()->orderBy('sort_order')->orderBy('id')->get()->keyBy('key');
        $initial = $states->first(fn (WorkflowState $state): bool => $state->is_initial);
        $initialKey = $initial instanceof WorkflowState ? $initial->key : (string) $states->keys()->first();

        // The origin the ENGINE will use decides which buttons exist (one definition, shared with
        // ApplyEntryWorkflowTransition); the drawn position falls back to the start when that key
        // is one the (rebuilt) flow no longer defines.
        $fromState = $entry !== null ? app(EntryWorkflowResolver::class)->originFor($workflow, $entry) : $initialKey;
        $currentKey = $states->has($fromState) ? $fromState : $initialKey;

        $keys = $states->keys()->values()->all();
        $currentIndex = max(0, (int) array_search($currentKey, $keys, true));

        $steps = [];
        foreach ($states->values() as $index => $state) {
            $steps[] = [
                'key' => $state->key,
                'label' => $state->label,
                'is_published' => $state->is_published,
                'is_terminal' => $state->is_terminal,
                'is_initial' => $state->is_initial,
                'state' => $index < $currentIndex ? 'done' : ($index === $currentIndex ? 'current' : 'todo'),
            ];
        }

        $current = $states->get($currentKey);
        $nextState = $states->values()->get($currentIndex + 1);

        // A post not saved yet will be this user's own once the move persists it, so it is judged
        // as theirs; the per-entry rule (EntryWorkflowResolver::mayApply) then hides a move the
        // action would refuse.
        $user = $this->user();
        $subject = $entry ?? new Entry(['author_id' => $user->id]);
        $resolver = app(EntryWorkflowResolver::class);

        $actions = [];
        // a post approved for later, or scheduled and not this member's to publish, offers no move here: it is
        // locked until «Hủy hẹn giờ» (the band above)
        $locked = $entry !== null && app(SaveEntryDraft::class)->scheduleLock($entry, $user) !== null;
        $moves = $locked ? [] : app(WorkflowEngine::class)->allowedTransitions($workflow, $fromState, $user);
        foreach ($moves as $transition) {
            if (! $resolver->mayApply($transition, $subject, $user)) {
                continue;
            }
            $destination = $states->get($transition->to_state);
            $actions[] = [
                'key' => $transition->key,
                'label' => $transition->label,
                'to_label' => $destination instanceof WorkflowState ? $destination->label : $transition->to_state,
                'to_published' => $destination instanceof WorkflowState && $destination->is_published,
                'note' => $transition->requires_note,
                'members' => $transition->requires_note
                    ? array_values($this->assignableMembers($workflow, $transition->to_state, $subject))
                    : [],
            ];
        }

        $assignee = $entry?->assigned_to !== null ? (SitePersonName::named([$entry->assigned_to], $entry->site_id)[$entry->assigned_to] ?? SitePersonName::left()) : null;

        return [
            'name' => $workflow->name,
            'steps' => $steps,
            'current' => [
                'index' => $currentIndex,
                'label' => $current instanceof WorkflowState ? $current->label : $currentKey,
                'is_published' => $current instanceof WorkflowState && $current->is_published,
            ],
            'next_label' => $nextState instanceof WorkflowState ? $nextState->label : null,
            // "Written before the flow existed, so it counts as at the start" — only true for
            // content that actually lands at the start; a live post simply stands at its stage.
            'pre_workflow' => $entry !== null && $entry->workflow_state === null && $currentKey === $initialKey,
            'is_live' => $entry?->status === 'published',
            'assignee' => $assignee,
            'missing' => $this->missingPublicFields(),
            'actions' => $actions,
        ];
    }

    /**
     * Members of THIS site who could move $entry on from $stateKey — the people a returned post
     * can be handed to. A member qualifies through at least one transition out of that stage:
     * its permission, and for a send (entries.submit) also the right to edit THIS entry, so a
     * post is never handed to someone the send would then refuse (EntryWorkflowResolver::
     * membersWhoMayApply, the SQL form of mayApply). Keyed by users.id for the validity check.
     *
     * @return array<int, array{id: int, name: string}>
     */
    private function assignableMembers(Workflow $workflow, string $stateKey, Entry $entry): array
    {
        // Memo on the instance (one per request) — never a static: under Octane a static would
        // outlive the request and hand one site's members to the next. The entry is part of the
        // key because who may send depends on its author; an unsaved post is the actor's own.
        $memoKey = $workflow->id.':'.$stateKey.':'.($entry->exists ? $entry->id : 'new:'.$entry->author_id);
        if (isset($this->memberMemo[$memoKey])) {
            return $this->memberMemo[$memoKey];
        }

        $query = app(EntryWorkflowResolver::class)
            ->membersWhoMayApply($workflow->transitions->where('from_state', $stateKey), $entry);

        if ($query === null) {
            return $this->memberMemo[$memoKey] = [];
        }

        // Filtered in SQL before the cap, so the cap never hides a member behind people who
        // could not take the post on.
        $members = [];
        foreach ($query->orderBy('name')->limit(self::ASSIGNEE_LIMIT)->get(['users.id', 'users.name']) as $member) {
            $members[(int) $member->id] = ['id' => (int) $member->id, 'name' => (string) $member->name];
        }

        return $this->memberMemo[$memoKey] = $members;
    }

    /**
     * Public-facing fields still empty on this post — said up front so the author fills them
     * before a reviewer has to send it back. Only what the storefront actually shows for a post (a
     * layout whose blocks are all hidden shows nothing).
     *
     * @return list<string>
     */
    private function missingPublicFields(): array
    {
        $missing = [];
        if ($this->coverUlid === '') {
            $missing[] = __('admin.wfb.missing_cover');
        }
        if ($this->prose ? EntryProseBody::isBlank($this->bodyHtml) : HiddenBlocks::visible($this->blocks) === []) {
            $missing[] = __('admin.wfb.missing_body');
        }

        return $missing;
    }

    /**
     * «Chọn ảnh» / «Đổi ảnh» on the cover card: the shared «Chọn ảnh» dialog, one picture. The cover is
     * every language's, so it is changed in the website's default language only (design 07 sharedGuard):
     * another language says where to change it and opens nothing.
     */
    public function openCoverPicker(): void
    {
        $this->authorizeEditing();
        abort_unless(Gate::allows('media.view'), 403);
        if ($this->coverRefused()) {
            return;
        }
        $this->blockImagePickerPath = '';   // the pick is the cover's, not a block's
        $this->sharePick = false;
        $this->openImagePicker('single');
    }

    /**
     * Pictures dropped on the empty cover box («Kéo thả ảnh vào đây», design 07): the cover's «Chọn ảnh»
     * opens on its device upload, which takes the dropped files the browser kept for it
     * (window.__pendingPickerFiles, as the picker's own drop area does). Once they are in the library
     * the member picks the cover there, as after any upload. Only for who may add files.
     */
    public function dropCover(): bool
    {
        $this->authorizeEditing();
        abort_unless(Gate::allows('media.view') && Gate::allows('media.upload'), 403);
        if ($this->coverRefused()) {
            return false;
        }
        $this->blockImagePickerPath = '';
        $this->sharePick = false;
        $this->openImagePicker('single');
        $this->setPickerTab('upload');
        $this->openPickerSource('device');

        return true;
    }

    /**
     * «Bỏ ảnh»: the cover leaves the form (saved with «Lưu»), with «Hoàn tác» that puts the picture
     * and this language's words back as they were.
     */
    public function clearCover(): void
    {
        $this->authorizeEditing();
        abort_unless(Gate::allows('media.view'), 403);
        if ($this->coverRefused() || $this->coverUlid === '') {
            return;
        }
        $undo = ['ulid' => $this->coverUlid, 'alt' => $this->coverAlt];
        $this->coverUlid = '';
        $this->coverTouched = true;
        // the words described the picture taken off: a new picture is described afresh
        $this->coverAlt = '';
        $this->sayCover(Cast::string(__('entries.ed.cover_removed')), $undo);
        // the button that held focus is gone: focus moves on to the empty card's «Chọn ảnh»
        $this->js("document.querySelector('[data-cover-pick]')?.focus()");
    }

    /** «Hoàn tác» on «Đã gỡ ảnh đại diện»: the picture comes back if it is still in this site's library. */
    public function undoCoverRemoval(): void
    {
        $this->authorizeEditing();
        abort_unless(Gate::allows('media.view'), 403);
        $undo = $this->coverUndo;
        $this->coverToast = '';
        $this->coverUndo = null;
        // (a message shown before covers were named by their row holds the picture's key)
        $row = $undo === null || $this->coverRefused() ? null : $this->libraryImage($undo['ulid'] ?? null, $undo['key'] ?? null);
        if ($row === null) {
            return;
        }
        $this->coverUlid = $row->ulid;
        $this->coverTouched = true;
        $this->coverAlt = $undo['alt'];
    }

    /** Close the cover message the member (or its timer) names; a newer message stays. */
    public function closeCoverToast(int $seq): void
    {
        $this->authorizeEditing();
        if ($seq === $this->coverToastSeq) {
            $this->coverToast = '';
            $this->coverUndo = null;
        }
    }

    /**
     * The picker's one picture: a block image field's when one opened it, else the cover. The picture
     * comes from this site's live library (the picker re-resolves it); a file that is not a picture is
     * not taken.
     */
    protected function pickedSingleImage(Media $media): void
    {
        if ($this->blockImagePickerPath !== '') {
            $this->placeBlockImage($media);

            return;
        }
        if ($this->legalPicking()) {
            $this->pickedLegalFile($media);

            return;
        }
        if ($this->sharePick) {
            $this->pickedShareImage($media);

            return;
        }
        $this->authorizeEditing();
        abort_unless(Gate::allows('media.view'), 403);
        if ($this->coverRefused() || ! str_starts_with($media->mime, 'image/')) {
            return;
        }
        if (strcasecmp($media->ulid, $this->coverUlid) !== 0) {
            // the words described the picture taken off: a new picture is described afresh
            $this->coverAlt = '';
        }
        $this->coverUlid = $media->ulid;
        $this->coverRow = $media;
        $this->coverTouched = true;
        $this->sayCover(Cast::string(__('entries.ed.cover_picked')), null);
    }

    /**
     * The cover's and the share picture's footer words in «Chọn ảnh» (design 07: «Dùng ảnh này», «Chọn một ảnh để
     * hiện khi chia sẻ»); a block image keeps the picker's.
     *
     * @return array{insert: string, note: string}|null
     */
    protected function singlePickWords(): ?array
    {
        if ($this->blockImagePickerPath === '' && $this->legalPicking()) {
            return ['insert' => $this->docWords('ed.pick'), 'note' => $this->docWords('ed.pick_note')];
        }

        return $this->blockImagePickerPath !== '' ? null : [
            'insert' => Cast::string(__('media.picker_insert_one')),
            'note' => Cast::string(__($this->sharePick ? 'media.picker_note_share' : 'media.picker_note_cover')),
        ];
    }

    /** In another language than the website's default the shared cover is not changed: say where it is. */
    private function coverRefused(): bool
    {
        $default = app(SiteLocale::class)->default();
        if ($this->locale === $default) {
            return false;
        }
        $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.shared_guard', ['lang' => Locales::label($default)])), stay: true, close: Cast::string(__('admin.close')));

        return true;
    }

    /**
     * @param  array{ulid: string, alt: string}|null  $undo
     */
    private function sayCover(string $message, ?array $undo): void
    {
        $this->coverToast = $message;
        $this->coverToastSeq++;
        $this->coverUndo = $undo;
    }

    /**
     * The cover as the card shows it: its address, its file name (for the picture's name), and how its
     * shape suits the places it is shown (design 07: «Ngang 16:9, hợp mọi chỗ» or the warning), from
     * the library's width and height; null when there is no cover.
     *
     * @return array{url: string, name: string, ratio: 'ok'|'warn'|null}|null
     */
    private function coverCard(MediaUrlResolver $urls): ?array
    {
        $media = $this->coverMedia();
        if ($media === null) {
            return null;
        }
        $w = $media->width;
        $h = $media->height;
        $ratio = is_int($w) && is_int($h) && $w > 0 && $h > 0
            ? (abs($w / $h - 16 / 9) <= 16 / 9 * 0.02 ? 'ok' : 'warn')
            : null;

        return [
            'url' => $urls->url($media->storage_key, 640),
            'name' => is_string($media->original_filename) && $media->original_filename !== '' ? $media->original_filename : '',
            'ratio' => $ratio,
        ];
    }

    /**
     * The library row of the form's cover (this site's, outside the Trash), read once per request;
     * null without one or when it has left the library since.
     */
    private function coverMedia(): ?Media
    {
        if ($this->coverUlid === '') {
            return null;
        }
        if ($this->coverRow === null || strcasecmp($this->coverRow->ulid, $this->coverUlid) !== 0) {
            $this->coverRow = MediaRefs::rows([], [$this->coverUlid], [], ['original_filename'])->byUlid($this->coverUlid);
        }

        return $this->coverRow;
    }

    /** The storage key of the form's cover, '' without one (the history and the stale question name it by file). */
    private function coverKey(): string
    {
        return $this->coverMedia()->storage_key ?? '';
    }

    /**
     * The form takes a stored cover (an entry's or a pending change's shared fields): the library row
     * cover_media_id names, by its ulid, or '' when it names none (no cover, a glyph, an outside
     * address, a file in the Trash). One read, only when the cover names a file.
     */
    private function loadCover(mixed $coverMediaId): void
    {
        $this->coverRow = MediaRefs::rows([$coverMediaId], [], [], ['original_filename'])->byId($coverMediaId);
        $this->coverUlid = $this->coverRow->ulid ?? '';
        $this->coverTouched = false;
    }

    /**
     * A picture of this site's library outside the Trash, named by its ulid (checked for its shape)
     * or, from a form or message made before covers were named by their row, by its storage key.
     */
    private function libraryImage(mixed $ulid, mixed $key = null): ?Media
    {
        $query = Media::query()->pictures();
        if (is_string($ulid)) {
            if (preg_match(self::ULID_SHAPE, $ulid) !== 1) {
                return null;
            }
            $query->where('ulid', strtoupper($ulid));
        } elseif (is_string($key) && MediaRefs::looksLikeKey($key)) {
            $query->where('storage_key', $key);
        } else {
            return null;
        }

        return $query->first(['id', 'ulid', 'storage_key', 'original_filename', 'width', 'height']);
    }

    /**
     * A form opened before covers were named by their row holds its cover as a storage key
     * (coverImageKey): taken once, on its first request after, as the row's ulid. It counts as changed
     * when it is not the key the form read (its stored print), so a save keeps a cover it never touched.
     */
    public function hydrate(): void
    {
        if ($this->coverById) {
            return;
        }
        $this->coverById = true;
        $key = $this->coverImageKey;
        $this->coverImageKey = '';
        $row = $this->libraryImage(null, $key);
        $this->coverRow = $row;
        $this->coverUlid = $row->ulid ?? '';
        $this->coverTouched = md5($key) !== ($this->storedPrint['cover'] ?? md5(''));
        if (! $this->coverTouched) {
            $this->saved['coverUlid'] = $this->coverUlid;
            unset($this->saved['coverImageKey']);
        }
    }

    /**
     * The cover this save stores over the stored pair ($id, $meta): the picture the form names, by its
     * id, the old meta.image_url dropped; none (no id, no meta.image_url); or, when the form left the
     * cover as it read it and nobody else changed it since ($storedSame), the stored pair as it is (a
     * glyph, an outside address, a file in the Trash), less a storage key in meta.image_url, which
     * names nothing. The picture is read FOR KEY SHARE in the save's transaction, so a purge of the file
     * waits for it. Null when the form names a picture that is no longer one of this site's library
     * (another site's, or gone since): said in a message that stays, the card emptied, nothing written.
     *
     * @param  array<string, mixed>  $meta
     * @return array{0: int|null, 1: array<string, mixed>}|null
     */
    private function coverToStore(mixed $id, array $meta, bool $storedSame): ?array
    {
        $keep = ! $this->coverTouched && $storedSame;
        if ($keep && EntryCover::named($id)) {
            unset($meta['image_url']); // a set id decides alone
        }
        $meta = EntryCover::glyphOrAddressOnly($meta);
        if ($this->coverUlid === '') {
            if ($keep) {
                return [MediaRefs::id($id), $meta];
            }
            unset($meta['image_url']);

            return [null, $meta];
        }
        $row = preg_match(self::ULID_SHAPE, $this->coverUlid) === 1
            ? Media::query()->where('ulid', strtoupper($this->coverUlid))->pictures()->lock('for key share')->first(['id'])
            : null;
        if ($row === null) {
            if ($keep) {
                return [MediaRefs::id($id), $meta];
            }
            $this->coverUlid = '';
            $this->coverRow = null;
            $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.cover_gone')), stay: true, close: Cast::string(__('admin.close')));

            return null;
        }
        unset($meta['image_url']);

        return [$row->id, $meta];
    }

    /**
     * The cover kept on this device put back: in the website's default language only (it is every
     * language's) and only a picture still in this site's library — the kept copy is the browser's word.
     * A cover the kept form never changed ($touched false) stays as stored, whoever changed it since; a
     * copy that does not say ($touched null, kept before it was noted) never takes a picture off.
     */
    private function restoreKeptCover(mixed $ulid, mixed $key, mixed $touched): void
    {
        // a copy kept before covers were named by their row holds the picture's key instead
        $value = is_string($ulid) ? $ulid : $key;
        if (! is_string($value) || $touched === false || $this->sharedLocked() || ! Gate::allows('media.view')) {
            return;
        }
        if ($value === '') {
            if ($touched === true && $this->coverUlid !== '') {
                $this->coverUlid = '';
                $this->coverTouched = true;
            }

            return;
        }
        $row = $this->libraryImage(is_string($ulid) ? $ulid : null, $key);
        if ($row !== null && strcasecmp($row->ulid, $this->coverUlid) !== 0) {
            $this->coverUlid = $row->ulid;
            $this->coverRow = $row;
            $this->coverTouched = true;
        }
    }

    /** Whether the form's cover is the one the kept copy names (by its row, or an older copy's key); true when it names none. */
    private function keptCoverStands(mixed $ulid, mixed $key): bool
    {
        if (is_string($ulid)) {
            return strcasecmp($ulid, $this->coverUlid) === 0;
        }
        if (! is_string($key)) {
            return true;
        }

        return $key === '' ? $this->coverUlid === '' : $this->libraryImage(null, $key)?->ulid === $this->coverUlid;
    }

    /**
     * «Thêm ảnh chia sẻ» / «Đổi ảnh» on the Google card (designs 07 and 05): the shared «Chọn ảnh» dialog, one
     * picture, shown only when the link is shared on social networks (the cover stays). It is every
     * language's, so it is changed in the website's default language only: another language says where.
     */
    public function openSharePicker(): void
    {
        $this->authorizeEditing();
        abort_unless(Gate::allows('media.view'), 403);
        if ($this->shareRefused()) {
            return;
        }
        $this->blockImagePickerPath = '';
        $this->sharePick = true;
        $this->openImagePicker('single');
    }

    /** «Dùng lại ảnh đại diện»: the share picture leaves the form (saved with «Lưu»), the cover is shared again. */
    public function useCoverForShare(): void
    {
        $this->authorizeEditing();
        abort_unless(Gate::allows('media.view'), 403);
        if ($this->shareRefused() || $this->shareUlid === '') {
            return;
        }
        $this->shareUlid = '';
        $this->shareRow = null;
        $this->shareTouched = true;
        $this->sayCover(Cast::string(__($this->type === 'page' ? 'entries.ed.share.reset_done_page' : 'entries.ed.share.reset_done_post')), null);
    }

    /**
     * The picker's one picture for the share picture: from this site's live library (the picker re-resolves
     * it), judged again here as every Livewire call is; a file that is not a picture is not taken.
     */
    private function pickedShareImage(Media $media): void
    {
        $this->authorizeEditing();
        abort_unless(Gate::allows('media.view'), 403);
        if ($this->shareRefused() || ! str_starts_with($media->mime, 'image/')) {
            return;
        }
        $this->shareUlid = $media->ulid;
        $this->shareRow = $media;
        $this->shareTouched = true;
        $this->sayCover(Cast::string(__('entries.ed.share.picked', ['name' => $this->shareLabel($media)])), null);
    }

    /** In another language than the website's default the shared picture is not changed: say where it is (design 05 setShared). */
    private function shareRefused(): bool
    {
        $default = app(SiteLocale::class)->default();
        if ($this->locale === $default) {
            return false;
        }
        $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.share.locked', ['lang' => Locales::label($default)])), stay: true, close: Cast::string(__('admin.close')));

        return true;
    }

    /**
     * The form opens on the share picture this language's readers get (EntryShareImage): its own while the file
     * is in the library, else the one another version holds. Returns what the language stands on (shareHeld),
     * from the same read.
     */
    private function openShare(Entry $entry, ?EntryTranslation $translation): mixed
    {
        $own = $translation?->og_image_id;
        $this->loadShare($own);
        if ($this->shareRow !== null) {
            return $own;
        }
        $inherited = EntryShareImage::inheritedId($entry, $this->locale);
        $this->loadShare($inherited);

        return $own !== null || $this->sharedLocked() ? $own : $inherited;
    }

    /**
     * The share picture this language stands on as stored: its own, else, in the default language (the one
     * that sets it), the one another version holds. A save compares it to see another member's change.
     */
    private function shareHeld(Entry $entry, ?EntryTranslation $translation): mixed
    {
        $own = $translation?->og_image_id;

        return $own !== null || $this->sharedLocked() ? $own : EntryShareImage::inheritedId($entry, $this->locale);
    }

    /** The form takes a stored share picture by its ulid, or '' when it names none of this site's live library. */
    private function loadShare(mixed $ogImageId): void
    {
        $this->shareRow = MediaRefs::rows([$ogImageId], [], [], ['original_filename'])->byId($ogImageId);
        $this->shareUlid = $this->shareRow->ulid ?? '';
        $this->shareTouched = false;
    }

    /** The library row of the form's share picture (this site's, outside the Trash), read once per request. */
    private function shareMedia(): ?Media
    {
        if ($this->shareUlid === '') {
            return null;
        }
        if ($this->shareRow === null || strcasecmp($this->shareRow->ulid, $this->shareUlid) !== 0) {
            $this->shareRow = MediaRefs::rows([], [$this->shareUlid], [], ['original_filename'])->byUlid($this->shareUlid);
        }

        return $this->shareRow;
    }

    /** A picture as the card names it: its file name, else «ảnh đã chọn». */
    private function shareLabel(?Media $media): string
    {
        $name = $media?->original_filename;

        return is_string($name) && $name !== '' ? $name : Cast::string(__('entries.ed.share.unnamed'));
    }

    /**
     * What this save writes of the share picture: nothing when the form left it alone (or in another language
     * than the default: it is every language's), else og_image_id, the picture read FOR KEY SHARE in the
     * save's transaction by its ulid in this site's library (scope and row security), pictures only. Null when
     * the form names a picture that is no longer there: said in a message that stays, nothing written.
     *
     * @return array{og_image_id?: int|null}|null
     */
    private function shareToStore(bool $storedSame = true): ?array
    {
        // left alone it keeps what is stored, unless another save changed it and this one is kept over it
        if ($this->sharedLocked() || (! $this->shareTouched && $storedSame)) {
            return [];
        }
        if ($this->shareUlid === '') {
            return ['og_image_id' => null];
        }
        $row = preg_match(self::ULID_SHAPE, $this->shareUlid) === 1
            ? Media::query()->where('ulid', strtoupper($this->shareUlid))->pictures()->lock('for key share')->first(['id'])
            : null;
        if ($row === null) {
            $this->shareUlid = '';
            $this->shareRow = null;
            $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.share.gone')), stay: true, close: Cast::string(__('admin.close')));

            return null;
        }

        return ['og_image_id' => $row->id];
    }

    /** The share picture kept on this device put back, under the cover's rules (restoreKeptCover()). */
    private function restoreKeptShare(mixed $ulid, mixed $touched): void
    {
        if (! is_string($ulid) || $touched === false || $this->sharedLocked() || ! Gate::allows('media.view')) {
            return;
        }
        if ($ulid === '') {
            if ($touched === true && $this->shareUlid !== '') {
                $this->shareUlid = '';
                $this->shareRow = null;
                $this->shareTouched = true;
            }

            return;
        }
        $row = $this->libraryImage($ulid);
        if ($row !== null && strcasecmp($row->ulid, $this->shareUlid) !== 0) {
            $this->shareUlid = $row->ulid;
            $this->shareRow = $row;
            $this->shareTouched = true;
        }
    }

    /**
     * The share picture on the Google card (designs 07 and 05): the picture a shared link shows (the form's own,
     * else the cover), its words, and the line under the card; the page's or the post's wording.
     *
     * @param  array{url: string, name: string, ratio: 'ok'|'warn'|null}|null  $cover
     * @return array{thumb: string|null, thumbTitle: string, note: string, custom: bool, pickTitle: string, resetTitle: string, pick: string, reset: string, canPick: bool}
     */
    private function shareCard(MediaUrlResolver $urls, ?array $cover): array
    {
        $doc = $this->type === 'page' ? 'page' : 'post';
        $media = $this->shareMedia();
        $words = [
            'pickTitle' => Cast::string(__('entries.ed.share.pick_title_'.$doc)),
            'resetTitle' => Cast::string(__('entries.ed.share.reset_title_'.$doc)),
            'pick' => 'openSharePicker',
            'reset' => 'useCoverForShare',
            'canPick' => Gate::allows('media.view'),
        ];
        if ($media !== null) {
            $name = $this->shareLabel($media);

            return [
                'thumb' => $urls->url($media->storage_key, 640),
                'thumbTitle' => Cast::string(__('entries.ed.share.thumb_custom', ['name' => $name])),
                'note' => Cast::string(__('entries.ed.share.note_custom', ['name' => $name])),
                'custom' => true,
            ] + $words;
        }

        return [
            'thumb' => $cover['url'] ?? null,
            'thumbTitle' => Cast::string(__('entries.ed.share.thumb_cover_'.$doc)),
            'note' => Cast::string(__($cover !== null ? 'entries.ed.share.note_cover_'.$doc : 'entries.ed.share.note_none')),
            'custom' => false,
        ] + $words;
    }

    /** A stored share picture as the member knows it (the stale question): its file name in the library. */
    private function shareNameOf(mixed $ogImageId): string
    {
        $id = MediaRefs::id($ogImageId);
        if ($id === null) {
            return '';
        }
        $name = Media::withTrashed()->whereKey($id)->value('original_filename');

        return is_string($name) && $name !== '' ? $name : Cast::string(__('entries.ed.share.unnamed'));
    }

    /** The rich editor shows a library picture at an address the save can read back to the picture. */
    protected function editorImageUrl(Media $media): string
    {
        return app(EntryProseBody::class)->editorUrl($media->storage_key);
    }

    public function render(): View
    {
        $urls = app(MediaUrlResolver::class);
        $schemas = $this->schemas();
        $workflow = $this->governingWorkflow();
        // the saved row, read once for the workflow panel and the schedule band (a governed entry only)
        $row = $workflow !== null && $this->ulid !== null ? $this->resolveOrFail($this->ulid) : null;
        // the same row for the pending change's band and buttons; none once it went to the Trash in another tab.
        $liveRow = $this->editsHeldBack() ? ($row ?? Entry::query()->where('ulid', $this->ulid)->first()) : null;
        // a scheduled entry locked for this member (approved for later: for everyone) stays so until its schedule
        // is cancelled: the band says why, and neither the bar, the leave dialog nor the builder offers a save
        $scheduled = $this->ulid !== null && $this->status === EntryStatus::Scheduled->value
            ? ($row ?? Entry::query()->where('ulid', $this->ulid)->first()) : null;
        $locked = $scheduled !== null && app(SaveEntryDraft::class)->scheduleLock($scheduled, $this->user()) !== null;
        $buttonPanel = $this->buttonPanel($schemas);
        $this->readSeoAi();

        $this->blocksChanged = $this->blocksHash() !== ($this->saved['blocks'] ?? '') ? 1 : 0;
        // a section the plan does not give: no save is offered, as on a locked entry
        $closed = $this->closedSection();
        $actions = $this->actions($workflow, $liveRow, $locked || $closed !== null);
        $unit = $this->unit();
        $title = Cast::string(__($this->ulid === null ? 'entries.ed.h1_new' : 'entries.ed.h1_edit', ['unit' => $unit]));
        $listUrl = route('admin.entries.index', $this->sectionKey !== null ? ['section' => $this->sectionKey] : []);
        // «Xem trước» opens the saved version in «Xem trước trên website» on this screen (design 07), or is
        // locked with the reason on a record not saved yet; a member without the preview right gets no
        // button, so the guide has no step for it either
        $preview = $this->ulid !== null && $this->mayPreview
            ? ['url' => route('admin.entries.preview', ['ulid' => $this->ulid] + ($this->locale !== app(SiteLocale::class)->default() ? ['locale' => $this->locale] : [])), 'why' => null, 'dialog' => true]
            : ['url' => null, 'why' => $this->ulid === null ? Cast::string(__('admin.editor.preview_new')) : null];

        $panel = $workflow !== null ? $this->workflowPanel($workflow, $row) : null;
        $band = $this->changeBand($workflow, $liveRow, $closed !== null);
        if ($closed !== null) {
            // of the workflow's moves only those off the website
            if ($panel !== null) {
                $live = $panel['is_live'];
                $panel['actions'] = array_values(array_filter($panel['actions'], static fn (array $action): bool => $live && ! $action['to_published']));
            }
        }

        return view('admin::livewire.entries.editor', [
            'unit' => $unit,
            'frame' => [
                'title' => $title,
                'crumbs' => [
                    ['label' => $this->listLabel, 'url' => $listUrl],
                    ['label' => Cast::string(__($this->ulid === null ? 'admin.editor.crumb_new' : 'admin.editor.crumb_edit'))],
                ],
                'description' => Cast::string(__($this->ulid === null ? 'entries.ed.desc_new' : 'entries.ed.desc_edit', ['unit' => $unit])),
                'guide' => $this->guideDue
                    ? EditorGuide::for('editor-'.$this->type, $title, $unit, $this->ulid === null, $actions, $preview['url'] !== null || $preview['why'] !== null)->toArray($this->user(), app(CurrentSite::class)->id())
                    : null,
                'preview' => $preview,
                'move' => $this->ulid !== null && $this->mayMove,
                'trash' => $this->ulid !== null && $this->mayTrash ? ['why' => $this->isHome ? Cast::string(__('entries.home_trash_why')) : null] : null,
            ],
            'siteZone' => app(SiteTime::class)->zone(),
            'siteDateFormat' => app(SiteTime::class)->dateFormat(),
            // «Loại trang»: each kind the picker lists, with its name and its layout's (board 07)
            'pageKinds' => $this->type === 'page' && $this->pageKind !== ''
                ? array_map(static fn (string $value): array => ['value' => $value, 'label' => PageKindNames::labelOfValue($value), 'tpl' => PageKindNames::templateOfValue($value)], $this->kindChoices())
                : [],
            'framePicker' => $this->framePicker(),
            'frameCard' => $this->frameCard(),
            'userUlid' => $this->user()->ulid,
            'listUrl' => route('admin.entries.index', $this->sectionKey !== null ? ['section' => $this->sectionKey] : []),
            'note' => $this->saveNote(),
            'actions' => $actions,
            'leave' => $leave = $this->leaveWords($actions, $locked || $closed !== null),
            'closed' => $closed,
            'offer' => $closed !== null && app(UpgradeInvitation::class)->asksMember(),
            'builder' => $this->builderShell($liveRow, $leave, $actions),
            'changes' => $this->changeCount(),
            'move' => $this->moveOpen && $this->moveWhy === '' ? $this->moveDialog() : null,
            'pill' => $this->statusPill(),
            'liveUrl' => $this->liveUrl(),
            'publicUrl' => $this->publicUrl(),
            'buttons' => $buttonPanel['buttons'],
            'buttonPanel' => $buttonPanel,
            'availableTypes' => $this->addableTypes(),
            'kinds' => $this->blockKinds(),
            // «Khối dùng chung» (board 27): the picker, and what the cards of the blocks this layout places say
            'sharedPicker' => $this->sharedBlocksOffered() ? [
                'library' => Gate::allows('create', ContentBlock::class) ? route('admin.blocks.index') : null,
            ] : null,
            'refs' => $this->placedSharedBlocks(),
            // «Kiểm tra trước khi đăng» atop «Bố cục» and its count on the tab (board 27), while the builder is open
            'preflight' => $this->preflightPanel($row),
            'prosePreview' => $this->prose ? EntryProseBody::preview($this->bodyHtml) : '',
            'localeLabel' => Locales::label($this->locale),
            // «Quản lý ngôn ngữ» on the language bar: the site's languages, for a member who may change them
            'langManage' => $this->langBar !== [] && $this->user()->can('settings.manage') ? route('admin.settings.languages') : null,
            // the Home page's locked link: the website's root in this language
            'homePath' => app(PathBuilder::class)->publicUrl('/', $this->locale),
            // «Trang cha» is one value for every language: it is changed in the website's default language only
            // «Thẻ» is written to the website at once: while this member's saves go into a change, it stays as it is
            'tagsHeld' => $liveRow !== null,
            'sharedLock' => $this->locale !== app(SiteLocale::class)->default(),
            'sharedWhy' => Cast::string(__('entries.ed.shared_guard', ['lang' => Locales::label(app(SiteLocale::class)->default())])),
            // «Bắt đầu bài» over an empty new post names what is written, as the hint below does.
            'startUnit' => mb_strtolower($this->unit()),
            // The writing area's hint: in another language it says that version is still empty.
            'bodyPlaceholder' => $this->locale === app(SiteLocale::class)->default()
                ? __('entries.ed.body_placeholder', ['unit' => mb_strtolower($this->unit())])
                : __('entries.ed.body_placeholder_tr', ['lang' => Locales::label($this->locale)]),
            'schemas' => $schemas,
            'categoryCard' => $this->categoryCard(),
            'jobCard' => $this->jobCard(),
            'titleLabel' => $this->titleLabel(),
            'legalCard' => $this->legalCard($locked, $liveRow !== null),
            'libraryCard' => $this->libraryCard($locked, $liveRow !== null),
            'urls' => $urls,
            'cover' => $cover = $this->coverCard($urls),
            'share' => $this->shareCard($urls, $cover),
            // «Gợi ý tiêu đề & mô tả» on the Google card (SuggestsSeoPair)
            'seoSuggest' => [
                'ai' => $this->seoAi,
                'proposal' => $this->seoProposal === null ? null : $this->seoProposal + ['lang' => Locales::label($this->seoProposal['locale'])],
                'failed' => $this->seoAiFailed,
                'noBody' => $this->seoAi['blank'],
                'filled' => trim($this->seoTitle) !== '' && trim($this->seoDescription) !== '',
                'doc' => $this->docNoun(),
                'undo' => $this->seoUndo !== null,
            ],
            // «Trợ lý viết bài» (PutsAiDraftIntoForm)
            'aiWriter' => $this->writerCard($this->ulid !== null && $actions['secondary'] === null && $actions['primary'] === null),
            'blockImageUrls' => $this->resolveBlockImageUrls($schemas),
            'looks' => $this->looks(),
            'schemeColours' => $this->schemeColours(),
            'workflow' => $panel,
            'schedule' => $this->schedulePanel($workflow),
            'expiry' => $this->expiryPanel(),
            'pdLine' => $this->type === 'post' ? $this->pdLine() : null,
            'statusPanel' => $this->statusPanel($closed),
            'scheduleBand' => $this->scheduleBand($workflow, $scheduled, $locked),
            'changeBand' => $band,
            'presence' => $this->presence($actions),
            'revisions' => $this->revisionPanel(),
        ]);
    }

    /**
     * What the strip «… đang sửa bài này» / «… vừa lưu bài này» (board 07, admin-edit-presence-strip.js) needs, or
     * null when this form cannot be saved: an entry not stored yet, one the bar offers no save for (locked by its
     * schedule, its change waiting for review), one in a section the plan does not give.
     *
     * @param  array{secondary: string|null, primary: string|null, primaryAction: string, primaryIcon: string}  $actions
     * @return array{beatUrl: string, leaveUrl: string, ulid: string, words: array<string, string>}|null
     */
    private function presence(array $actions): ?array
    {
        if ($this->ulid === null || ($actions['secondary'] === null && $actions['primary'] === null) || $this->sectionShut !== null) {
            return null;
        }
        $kind = $this->type === 'page' ? 'page' : 'post';

        return [
            'beatUrl' => route('admin.edit-presence.beat'),
            'leaveUrl' => route('admin.edit-presence.leave'),
            'ulid' => $this->ulid,
            'words' => array_map(static fn (string $key): string => Cast::string(__('entries.ed.'.$key)), [
                'here' => 'here_'.$kind,
                'hereSub' => 'here_sub',
                'saved' => 'saved_'.$kind,
                'savedSub' => 'saved_sub',
                'savedAnon' => 'saved_anon_'.$kind,
                'savedAnonSub' => 'saved_anon_sub',
            ]) + [
                // the browser counts the others: the words for one person more, and for several
                'hereOneMore' => Cast::string(trans_choice('entries.ed.here_many_'.$kind, 1)),
                'hereMore' => Cast::string(trans_choice('entries.ed.here_many_'.$kind, 2)),
            ],
        ];
    }

    /**
     * "Bỏ thay đổi" on the leave dialog: as resetChanges, and the copy this device kept of the
     * unsaved text goes too (the member chose to drop it).
     */
    public function discardChanges(): void
    {
        $this->resetChanges();
        $this->dispatch('admin-editor-saved');
    }

    /** Back to the saved entry, a new one back to an empty form. */
    public function resetChanges(): void
    {
        $this->resetErrorBag();
        $this->saveFailed = false;
        $this->showUpgradeAgain();
        // A language with no saved version yet loads nothing back: start from an empty form.
        $preset = $this->ulid === null ? $this->parentLoaded : null;
        $this->reset('title', 'slug', 'excerpt', 'seoTitle', 'seoDescription', 'seoProposal', 'seoUndo', 'seoAiFailed', 'seoAiLeft', 'seoAiQuotaTip', 'focusKeyword', 'coverUlid', 'coverTouched', 'coverAlt', 'shareUlid', 'shareTouched', 'sharePick', 'templateKey', 'displayDate', 'storedDisplayDate', 'expiresAt', 'expiresLoaded', 'publishedDay', 'formToast', 'formUndo', 'tags', 'tagsLoaded', 'tagDraft', 'jobFacts', 'jobDeadline', 'jobDeadlineAccent', 'jobBadge', 'jobStored', 'blocks', 'bodyHtml', 'prose', 'proseLook', 'proseHead', 'converted', 'lookSplit', 'productQuery', 'productOpen', 'entryQuery', 'entryOpen', 'openBlock',
            'transitionNote', 'assignTo', 'showImagePicker', 'blockImagePickerPath', 'coverToast', 'coverUndo', 'stale', 'overwrite',
            'parentUlid', 'parentLoaded', 'parentName', 'pageHome', 'kindHome', 'pageKind', 'pageKindLoaded', 'pageFrame', 'pageFrameLoaded', 'scheduleAt', 'scheduleLoaded', 'statusTo', 'autoSaved', 'slugFresh', 'slugTouched');
        $this->mount($this->ulid, $this->sectionKey, $this->locale, $preset);
    }

    /**
     * «Giữ bản của tôi»: the member has seen the version just saved and keeps theirs. The save the
     * question stopped runs again and may replace exactly that version (a newer one asks again).
     */
    public function keepMine(): void
    {
        $this->authorizeEditing();
        $stale = $this->stale;
        if ($stale === null) {
            return;
        }

        $this->stale = null;
        $this->overwrite = $stale['print'];
        match ($stale['action']) {
            'publish' => $this->publish(),
            'transition' => $this->applyTransition((string) $stale['transition']),
            // a draft's own save stays one: it never applies a status picked and not yet saved
            'autosave' => $this->saveItself(false),
            default => $this->save(),
        };
    }

    /**
     * «Lấy bản mới»: the form takes the version just saved. The browser has already kept this form's
     * text on this device (the «Khôi phục» band brings it back).
     */
    public function takeNewer(): void
    {
        if ($this->ulid === null) {
            return;
        }
        $name = $this->stale['name'] ?? null;

        $this->resetChanges(); // mount() authorizes `update` again
        if ($this->prose) {
            $this->dispatch('admin-editor-set-html', target: 'bodyHtml', html: $this->bodyHtml);
        }
        $this->dispatch('bs-toast', text: match (true) {
            // closed by the plan meanwhile: the form is only read now, and offers no kept text back
            $this->sectionShut !== null => __('entries.err_plan_section_read_only', ['section' => $this->sectionShut]),
            $name !== null => __('entries.ed.stale_taken', ['name' => $name]),
            default => __('entries.ed.stale_taken_anon'),
        });
    }

    /**
     * The question closed without a choice (Escape, the backdrop): nothing saved, the next save asks again.
     * The browser has hidden it already and nothing else draws `stale`, so nothing is drawn again.
     */
    #[Renderless]
    public function closeStale(): void
    {
        $this->authorizeEditing();
        $this->stale = null;
    }

    /**
     * «Khôi phục» on the band of text kept on this device: put it back in the form, unsaved. The same
     * fields the form sends anyway, each checked for its type; the save checks the rest as always.
     *
     * @param  array<array-key, mixed>  $kept
     */
    public function restoreKept(array $kept): void
    {
        $this->authorizeEditing();
        foreach (['title', 'slug', 'excerpt', 'seoTitle', 'seoDescription', 'focusKeyword'] as $field) {
            if (is_string($kept[$field] ?? null)) {
                $this->{$field} = $kept[$field];
            }
        }
        $this->restoreKeptCover($kept['coverUlid'] ?? null, $kept['coverImageKey'] ?? null, $kept['coverTouched'] ?? null);
        // «Mô tả ảnh» describes the kept form's picture: never put on another one
        if (is_string($kept['coverAlt'] ?? null) && $this->keptCoverStands($kept['coverUlid'] ?? null, $kept['coverImageKey'] ?? null)) {
            $this->coverAlt = $kept['coverAlt'];
        }
        $this->restoreKeptShare($kept['shareUlid'] ?? null, $kept['shareTouched'] ?? null);
        // a post's own look and shown day, in the website's default language (they are every language's)
        if ($this->type === 'post' && ! $this->sharedLocked()) {
            $template = $kept['templateKey'] ?? null;
            if (is_string($template) && ($template === '' || in_array($template, TemplateCatalog::names(TemplateCatalog::ROLE_POST_VARIANT), true))) {
                $this->templateKey = $template;
            }
            $day = $kept['displayDate'] ?? null;
            if (is_string($day) && ($day === '' || DisplayDate::valid($day))) {
                $this->displayDate = $day;
            }
        }
        // a page's kind, in the website's default language (every language's): a kind it may take only
        if ($this->type === 'page' && ! $this->sharedLocked() && $this->pageKindLoaded !== '') {
            $kind = is_string($kept['pageKind'] ?? null) ? PageKind::tryFrom($kept['pageKind']) : null;
            if ($kind !== null && in_array($kind->value, $this->kindChoices(), true)) {
                $this->pageKind = $kind->value;
            }
        }
        $this->restoreFrame($kept['pageFrame'] ?? null);
        if ($this->type === 'post') {
            $this->restoreKeptJob($kept);
        }
        if ($this->type === 'post' && is_array($kept['categoryIds'] ?? null)) {
            $this->restoreCategories($kept['categoryIds']);
        } elseif ($this->type === 'post' && array_key_exists('categoryId', $kept)) {
            $this->categoryId = self::idOrNull($kept['categoryId']);
            $this->updatedCategoryId();
        }
        $this->restoreKeptLegal($kept);
        if ($this->prose && is_string($kept['bodyHtml'] ?? null)) {
            $this->bodyHtml = $kept['bodyHtml'];
            $this->showUpgradeAgain();
            $this->dispatch('admin-editor-set-html', target: 'bodyHtml', html: $this->bodyHtml);
            // the text put back whole: «Hoàn tác» starts from it
            $this->layoutEpoch++;
        }
        if (! $this->prose && is_array($kept['blocks'] ?? null)) {
            $this->openBlock = null;
            /** @var list<array<string, mixed>> $layout */
            $layout = BlockIds::assign($this->normalizeBlocks($kept['blocks']), $this->blockSeed());
            // text kept before sliders held their buttons per slide: each slide gets its own fields, as on opening
            /** @var list<array<string, mixed>> $layout only a slider's props change */
            $layout = SlideButtons::moveAll($layout)['blocks'];
            $this->blocks = $layout;
            $this->showUpgradeAgain();
            // a layout put back whole: «Hoàn tác» starts from it
            $this->layoutEpoch++;
        }
    }

    /**
     * The fingerprint of what is stored now, read inside the save's transaction after the entry's
     * row lock: this language's row and, for a post, its categories in order (the main one first:
     * another save that ticked or unticked one is a change too). The cover comes from the
     * locked entry row.
     *
     * @return array{print: array<string, string>, translation: EntryTranslation|null, share: mixed}
     */
    private function storedNow(Entry $entry): array
    {
        // The whole row: the save writes through this same model, so the check costs no extra read.
        $translation = $entry->translations()->where('locale', $this->locale)->first();
        $share = $this->shareHeld($entry, $translation);

        return ['print' => self::printOf($translation, $this->coverPrint($entry->cover_media_id, $entry->meta), $entry->meta, $this->type === 'post' ? $this->storedCategories($entry) : [], $entry->template_override, $entry->page_kind, $share), 'translation' => $translation, 'share' => $share];
    }

    /**
     * One fingerprint per value a save writes. The body is compared with its keys in a fixed order, so
     * the database's own key order never reads as a change.
     *
     * @param  list<int>  $categoryIds  a post's categories, the main one first (none for a page)
     * @return array<string, string>
     */
    private static function printOf(?EntryTranslation $translation, string $cover, mixed $meta, array $categoryIds, ?string $template, ?PageKind $kind = null, mixed $share = null): array
    {
        return [
            'title' => md5((string) $translation?->title),
            'slug' => md5((string) $translation?->slug),
            // block ids an older body gains on its next save (BlockIds) are not a change another person made
            'body' => md5((string) json_encode(self::keysSorted(BlockIds::strip($translation instanceof EntryTranslation ? $translation->body : [])))),
            'excerpt' => md5((string) $translation?->excerpt),
            'seo_title' => md5((string) $translation?->seo_title),
            'seo_description' => md5((string) $translation?->seo_description),
            // the file's key (coverPrint): a form opened before covers had rows printed the key alone
            'cover' => md5($cover),
            'category' => implode(',', $categoryIds),
            // last: a form opened before the field existed holds a print without it (see save())
            'cover_alt' => md5((string) $translation?->cover_alt),
            // after it, as later fields: a form opened before them holds a print without them (see save())
            'template' => md5((string) $template),
            'display_date' => md5(DisplayDate::of($meta)),
            // «Thông tin tuyển dụng»: every language's boxes and label (another language's save changes them too),
            // keys in a fixed order like the body's (the database hands the language maps back sorted)
            'job' => md5((string) json_encode(self::keysSorted(is_array($meta) ? [$meta['facts'] ?? null, $meta['badge'] ?? null] : [null, null]))),
            // after them, as a later field: a form opened before it holds a print without it (see save())
            'focus_keyword' => md5((string) $translation?->focus_keyword),
            // after it, as a later field: a form opened before «Ảnh chia sẻ» holds a print without it (see save())
            'share' => md5((string) MediaRefs::id($share)),
            // after it, as a later field: a form opened before «Loại trang» holds a print without it (see save());
            // a plain page as none, whichever way it is stored
            'kind' => md5((string) PageKind::stored($kind)?->value),
            // after it, as a later field: a form opened before «Khung trang» holds a print without it (see save())
            'frame' => md5((string) json_encode(PageFrame::stored(PageFrame::ofMeta($meta)))),
        ];
    }

    /**
     * The stored cover as the overwrite check compares it: the storage key of the file the pair names
     * (by its id, the Trash included), else the glyph or address in the meta; '#<id>' for an id that names no file of this website.
     * The form's own cover row answers when it is that file, else one read on the media primary key.
     */
    private function coverPrint(mixed $coverMediaId, mixed $meta): string
    {
        $id = MediaRefs::id($coverMediaId);
        if (! EntryCover::named($coverMediaId) || $id === null) {
            return EntryCover::identity($coverMediaId, $meta);
        }
        if ($this->coverRow !== null && MediaRefs::id($this->coverRow->id) === $id) {
            return $this->coverRow->storage_key;
        }
        $key = Media::withTrashed()->whereKey($id)->value('storage_key');

        return is_string($key) ? $key : '#'.$id;
    }

    private static function keysSorted(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        $value = array_map(self::keysSorted(...), $value);
        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }

    /**
     * What this form read, and the version its member chose to write over (null: none), each as a print
     * the stored one compares with: a field the form did not know when it was opened reads as stored.
     *
     * @param  array<string, string>  $stored
     * @return array{array<string, string>, array<string, string>|null}
     */
    private function printsToCompare(array $stored): array
    {
        return [
            $this->storedPrint !== [] ? $this->printAsRead($this->storedPrint, $stored) : [],
            $this->overwrite !== null ? $this->printAsRead($this->overwrite, $stored) : null,
        ];
    }

    /**
     * A print of what a form read, with the fields it did not know yet read as stored.
     *
     * @param  array<string, string>  $print
     * @param  array<string, string>  $stored
     * @return array<string, string>
     */
    private function printAsRead(array $print, array $stored): array
    {
        // a form opened before «Mẫu hiển thị», «Ngày đăng hiện trên bài», «Thông tin tuyển dụng», «Từ khóa muốn lên top», «Ảnh chia sẻ», «Loại trang» and «Khung trang» could not change them: read as stored
        $later = array_intersect_key($stored, ['template' => true, 'display_date' => true, 'job' => true, 'focus_keyword' => true, 'share' => true, 'kind' => true, 'frame' => true]);
        // a form opened before «Mô tả ảnh» existed read it as empty (and so did a question it asked then)
        $print += ['cover_alt' => md5('')] + $later;
        // «Ảnh chia sẻ», «Loại trang» and «Khung trang» are locked outside the default language: no save here
        // writes them, so there is nothing to ask about
        if ($this->sharedLocked()) {
            $print = array_replace($print, array_intersect_key($stored, ['share' => true, 'kind' => true, 'frame' => true]));
        }

        // in the stored print's order, so a field read as stored above compares as the same print
        return array_replace(array_intersect_key($stored, $print), $print);
    }

    /**
     * Whether what is stored is neither what this form read nor the version its member chose to write over:
     * the one rule a save asks by before it replaces another save.
     *
     * @param  array<string, string>  $stored
     */
    private function wouldReplaceAnother(array $stored): bool
    {
        [$read, $chosen] = $this->printsToCompare($stored);

        return $stored !== $read && $stored !== $chosen;
    }

    /**
     * Who saved after this form was loaded, and when, for the strip above the form (board 07: «… vừa lưu bài
     * này lúc …», admin-edit-presence-strip.js); null unless a save now would stop at that question. The
     * script asks when the mark a beat answers is not this form's (storedMark). Read only: no lock, nothing
     * written, nothing drawn.
     *
     * @return array{name: string|null, time: string}|null
     */
    #[Renderless]
    public function savedByAnother(): ?array
    {
        if ($this->ulid === null) {
            $this->authorize('create', Entry::class);

            return null;
        }
        $entry = $this->resolveOrFail($this->ulid);
        $this->authorize('update', $entry);
        if (! $this->saveReachesTheQuestion($entry)) {
            return null;
        }
        $stored = $this->storedNow($entry);

        return $this->wouldReplaceAnother($stored['print']) ? $this->lastSave($entry, $stored['translation']) : null;
    }

    /**
     * Whether a save of this form gets as far as comparing it with what is stored: persist() refuses one
     * locked by its schedule, one in a section the plan does not give, and one whose pending change is no
     * longer the change this form read, each with its own words and before the question.
     */
    private function saveReachesTheQuestion(Entry $entry): bool
    {
        $drafts = app(SaveEntryDraft::class);
        if ($drafts->scheduleLock($entry, $this->user()) !== null
            || ($this->type === 'post' && app(SectionWrites::class)->savingRefusal($entry, array_values(array_unique($this->categoryIds))) !== null)) {
            return false;
        }
        $this->changeMemo = false;

        return ! $drafts->holdsBack($entry, $this->user()) || $this->pendingChange($entry)?->version() === $this->changeSeen;
    }

    /**
     * Who saved last after this form was loaded, and at what time of the website's day. Who: the newest
     * history version of this language saved by another member since then (history is kept for live
     * content), named as SitePersonName::ofVersion() says; otherwise no one is named.
     *
     * @return array{name: string|null, time: string}
     */
    private function lastSave(Entry $entry, ?EntryTranslation $translation): array
    {
        // The newest few history rows (one query, the history panel's own read), newest first.
        $me = $this->user()->id;
        $since = $this->loadedAt !== null ? CarbonImmutable::parse($this->loadedAt) : null;
        $revision = app(EntryRevisions::class)->forEntry($entry, $this->locale, limit: 5)['rows']->first(
            static fn ($row): bool => $row->created_by !== null && (int) $row->created_by !== $me
                && ($since === null || $row->created_at->gt($since)),
        );
        $name = SitePersonName::ofVersion($revision?->creator, $revision?->by_platform);

        $at = $revision?->created_at;
        if (! $at instanceof DateTimeInterface) {
            $times = array_filter([$translation?->updated_at, $entry->updated_at], static fn (mixed $t): bool => $t instanceof DateTimeInterface);
            $at = $times === [] ? null : max($times);
        }
        $time = $at instanceof DateTimeInterface
            ? (app(SiteTime::class)->forDisplay(CarbonImmutable::instance($at))?->format('H:i') ?? '')
            : '';

        return ['name' => $name, 'time' => $time];
    }

    /**
     * Someone else saved since the form was loaded: open the question (board 07's stale dialog) with
     * who saved and when (lastSave), and each field that differs: this form's value beside the one just saved.
     *
     * @param  array{print: array<string, string>, translation: EntryTranslation|null}  $stored
     */
    private function askBeforeOverwrite(Entry $entry, array $stored, string $action, ?string $transition): void
    {
        $translation = $stored['translation'];
        ['name' => $name, 'time' => $time] = $this->lastSave($entry, $translation);
        $what = __($this->type === 'page' ? 'entries.ed.stale_what_page' : 'entries.ed.stale_what_post');

        $this->asked++;
        $this->stale = [
            'title' => $name !== null
                ? __('entries.ed.stale_title', ['what' => $what, 'name' => $name, 'time' => $time])
                : __('entries.ed.stale_title_anon', ['what' => $what, 'time' => $time]),
            'line' => $name !== null ? __('entries.ed.stale_line', ['name' => $name]) : __('entries.ed.stale_line_anon'),
            'name' => $name,
            'rows' => $this->staleRows($entry, $stored['print'], $translation),
            'action' => $action,
            'transition' => $transition,
            'print' => $stored['print'],
        ];
    }

    /**
     * The fields another save changed: label, this form's value, the stored one.
     *
     * @param  array<string, string>  $print
     * @return list<array{label: string, mine: string, theirs: string}>
     */
    private function staleRows(Entry $entry, array $print, ?EntryTranslation $translation): array
    {
        $prose = app(EntryProseBody::class);
        $storedBlocks = $this->normalizeBlocks($translation instanceof EntryTranslation ? ($translation->body['blocks'] ?? []) : []);
        $storedBody = $prose->read($storedBlocks);
        // the stored cover as EntryCover reads it; read only when it names a file
        $cover = EntryCover::resolve($entry->cover_media_id, $entry->meta, MediaRefs::rows([$entry->cover_media_id]));
        $categories = [];
        $theirIds = array_values(array_filter(array_map(self::idOrNull(...), explode(',', $print['category'] ?? ''))));
        if (($print['category'] ?? '') !== ($this->storedPrint['category'] ?? '')) {
            $categories = TaxonomyTranslation::query()
                ->whereIn('taxonomy_id', array_values(array_unique([...$this->categoryIds, ...$theirIds])))
                ->where('locale', $this->locale)
                ->pluck('name', 'taxonomy_id')->all();
        }
        // a post's categories as the card lists them, the main one first
        $categoryNames = static function (array $ids) use ($categories): string {
            return implode(', ', array_map(static function (mixed $id) use ($categories): string {
                $name = $categories[Cast::int($id)] ?? null;

                return is_string($name) ? $name : (string) __('entries.unnamed');
            }, $ids));
        };

        $fields = [
            'title' => [$this->titleLabel(), $this->title, (string) $translation?->title],
            'slug' => [__('entries.ed.slug'), $this->slug, (string) $translation?->slug],
            'excerpt' => [__('admin.seo.excerpt_label'), $this->excerpt, (string) $translation?->excerpt],
            'body' => [__('entries.ed.body_label'),
                $this->prose ? EntryProseBody::preview($this->bodyHtml, 160) : __('entries.ed.stale_blocks', ['n' => count($this->blocks)]),
                $storedBody !== null ? EntryProseBody::preview($storedBody['html'], 160) : __('entries.ed.stale_blocks', ['n' => count($storedBlocks)])],
            'focus_keyword' => [__('entries.ed.keyword_label'), $this->focusKeyword, (string) $translation?->focus_keyword],
            'seo_title' => [__('admin.seo.title_label'), $this->seoTitle, (string) $translation?->seo_title],
            'seo_description' => [__('admin.seo.description_label'), $this->seoDescription, (string) $translation?->seo_description],
            'cover' => [__('entries.ed.card_cover'), $this->coverName($this->coverKey()), $this->coverName($cover)],
            'cover_alt' => [__('entries.ed.cover_alt_label'), $this->coverAlt, (string) $translation?->cover_alt],
            'share' => [__('entries.ed.share.label'), $this->shareMedia() !== null ? $this->shareLabel($this->shareMedia()) : '', $this->shareNameOf($this->shareHeld($entry, $translation))],
            'category' => [SectionWords::text($this->sectionKey, 'entries.ed.card_category'), $categoryNames($this->categoryIds), $categoryNames($theirIds)],
            // a page's layout follows its kind: the kind is the row
            'template' => $this->type === 'page' ? null : [__('entries.rev.f_tpl'), $this->templateName($this->formTemplate($entry->template_override)), $this->templateName($entry->template_override)],
            'kind' => $this->type === 'page' ? [__('entries.ed.kind_label'), PageKindNames::labelOfValue($this->pageKind), PageKindNames::labelOfValue($this->kindShown($entry->page_kind))] : null,
            'frame' => $this->pageFrame !== [] ? [__('entries.fr.title'), PageFrameNames::summary(PageFrame::read($this->pageFrame)), PageFrameNames::summary(PageFrame::ofMeta($entry->meta, $this->kindHome))] : null,
            'display_date' => [__('entries.ed.pd_label', ['doc' => $this->docNoun()]), $this->dayName($this->displayDate), $this->dayName(DisplayDate::of($entry->meta))],
            'job' => [__('entries.ed.job_card'), $this->jobSummary(), $this->jobSummaryOf($entry->meta)],
        ];

        $rows = [];
        $empty = (string) __('entries.ed.stale_empty');
        foreach (array_filter($fields) as $key => [$label, $mine, $theirs]) {
            if (($print[$key] ?? '') !== ($this->storedPrint[$key] ?? '')) {
                $rows[] = [
                    'label' => (string) $label,
                    'mine' => is_string($mine) && $mine !== '' ? $mine : $empty,
                    'theirs' => is_string($theirs) && $theirs !== '' ? $theirs : $empty,
                ];
            }
        }

        return $rows;
    }

    private static function idOrNull(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** A cover as the member knows it: the picture's file name in the library. */
    private function coverName(string $key): string
    {
        if ($key === '') {
            return '';
        }
        $name = Media::query()->where('storage_key', $key)->value('original_filename');

        return is_string($name) && $name !== '' ? $name : $key;
    }

    /**
     * The tracked values as the server writes them: text as it is, the category id as text, the
     * block list as a fingerprint (the browser leaves it to blocksChanged).
     *
     * @return array<string, string>
     */
    private function tracked(): array
    {
        $values = [];
        foreach (self::TRACKED as $field) {
            $value = $this->{$field};
            $values[$field] = match (true) {
                // written as the browser's JSON.stringify writes it (admin-editor.js valueText)
                is_array($value) => (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS),
                is_scalar($value) => (string) $value,
                default => '',
            };
        }
        $values['blocks'] = $this->blocksHash();

        return $values;
    }

    /** The layout; on a text-only page in «Soạn thảo» its band too, so taking the band off counts as a change. */
    private function blocksHash(): string
    {
        if ($this->prose && $this->proseHead !== null) {
            return md5((string) json_encode([$this->blocks, $this->proseHead]));
        }

        return md5((string) json_encode($this->blocks));
    }

    /** How many tracked fields, and whether the block list, differ from the saved entry. */
    private function changeCount(): int
    {
        $count = $this->blocksChanged;
        foreach ($this->tracked() as $field => $value) {
            // «Hẹn giờ đăng» counts only while the entry is (or is set to be) scheduled: otherwise the time does not apply
            if ($field === 'scheduleAt' && $this->effectiveStatus() !== EntryStatus::Scheduled->value) {
                continue;
            }
            if ($field !== 'blocks' && ($this->saved[$field] ?? '') !== $value) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * The fields with unsaved edits, by the names the form shows them under, once each and in the
     * form's order; empty when nothing differs from what was loaded or saved (as changeCount counts,
     * the block list judged again now).
     *
     * @return list<string>
     */
    private function unsavedNames(): array
    {
        $labels = [
            'slug' => 'entries.ed.slug', 'excerpt' => 'admin.seo.excerpt_label', 'bodyHtml' => 'entries.ed.body_label',
            'seoTitle' => 'admin.seo.title_label', 'seoDescription' => 'admin.seo.description_label',
        ];
        $blocks = $this->blocksHash() !== ($this->saved['blocks'] ?? '');
        $names = [];
        $choices = false;
        foreach ($this->tracked() as $field => $value) {
            if ($field === 'blocks' || ($field === 'scheduleAt' && $this->effectiveStatus() !== EntryStatus::Scheduled->value)) {
                continue;
            }
            if (($this->saved[$field] ?? '') === $value && ! ($field === 'bodyHtml' && $blocks)) {
                continue;
            }
            if ($field === 'title') {
                $names[] = $this->titleLabel();
            } elseif (isset($labels[$field])) {
                $names[] = Cast::string(__($labels[$field], ['doc' => $this->docNoun()]));
            } else {
                $choices = true;
            }
        }
        if ($choices) {
            $names[] = Cast::string(__('entries.refuse.reload_choices'));
        }

        return array_values(array_unique($names));
    }

    /** The list this entry belongs to: a post's content section, the pages list for a page. */
    private function placeInList(?ContentSection $section): void
    {
        // no list named yet: the form is only opening, and the page draws its own menu
        $moved = $this->listLabel !== '' && $this->sectionKey !== $section?->key;
        $this->sectionKey = $section?->key;
        if ($moved) {
            $this->markList();
        }
        $this->listLabel = match (true) {
            $section instanceof ContentSection => $section->localizedLabel(),
            $this->type === 'post' => (string) __('section.posts'),
            default => (string) __('section.pages'),
        };
    }

    /** The page stays while the entry's place in the side menu changes: the menu marks its list now (a page's is the first pages section, as AdminNav reads it). */
    private function markList(): void
    {
        $section = $this->type === 'post' ? $this->sectionKey
            : ContentSection::query()->where('entry_type', 'page')->orderBy('sort_order')->orderBy('id')->value('key');
        $this->dispatch(MenuPlace::MOVED, section: Cast::string($section), child: MenuPlace::LISTING);
    }

    /**
     * The post section a category belongs to: the one publishing files the post under (the nearest
     * category on its tree path a section is built on, as SectionResolver reads it; the address
     * above has already asked, so it is remembered), else the site's first post section.
     */
    private function sectionOf(?Taxonomy $category): ?ContentSection
    {
        $posts = $this->sectionRows()->filter(static fn (ContentSection $row): bool => $row->entry_type === 'post');
        $key = $category instanceof Taxonomy ? app(SectionResolver::class)->forCategory($category)['key'] ?? null : null;
        if ($key !== null) {
            $found = $posts->firstWhere('key', $key);
            if ($found instanceof ContentSection) {
                return $found;
            }
        }

        return $posts->first();
    }

    /**
     * The website's non-page sections in list order, read once per request (one query; not part of the
     * state sent to the browser): sectionOf() picks the post's section from them and frameRights() asks
     * whether another one could take the post. `root_covered` says the section's first category is
     * among those it covers, as CategorySections::postSections() requires.
     *
     * @return EloquentCollection<int, ContentSection>
     */
    private function sectionRows(): EloquentCollection
    {
        return $this->sectionRowsMemo ??= self::nonPageSections();
    }

    /**
     * The website's sections that are not pages sections, with `root_covered` (one query).
     *
     * @return EloquentCollection<int, ContentSection>
     */
    public static function nonPageSections(): EloquentCollection
    {
        return ContentSection::query()
            ->where(fn ($query) => $query->whereNull('entry_type')->orWhere('entry_type', '!=', 'page'))
            ->orderBy('sort_order')->orderBy('id')
            ->select(['id', 'key', 'label', 'entry_type', 'taxonomy_id'])
            ->selectRaw('exists (select 1 from content_section_categories as csc where csc.content_section_id = content_sections.id and csc.site_id = content_sections.site_id and csc.taxonomy_id = content_sections.taxonomy_id) as root_covered')
            ->get();
    }

    /** The dialog was closed in the browser (it closes at once; the server hears it with the next request): what it read goes, so no later request carries it. */
    public function updatedMoveOpen(bool $open): void
    {
        if (! $open) {
            $this->moveOffer = [];
            $this->moveWhy = '';
            $this->moveSection = '';
            $this->moveCategory = '';
            $this->resetErrorBag('move');
        }
    }

    /**
     * «Chuyển sang mục khác…» in the ⋮: opens «Chuyển bài sang mục khác?» on the first section the member's
     * move takes this post into. A post the member may not move anywhere (or that no section takes) opens
     * «Chưa chuyển được» instead: the sentence of the reason, as the move itself would refuse it (moveChoices),
     * or, when it has none to give, that no other section takes the post.
     */
    public function askMove(): void
    {
        $this->moveWhy = '';
        $this->moveOpen = false;
        $this->moveOffer = [];
        $this->resetErrorBag('move');
        if ($this->ulid === null || $this->type !== 'post') {
            return;
        }
        $offer = $this->moveChoices();
        if ($offer['refused'] !== null || $offer['targets'] === []) {
            $this->moveWhy = $offer['why'] ?? Cast::string(__('entries.move.err_no_target'));
        } else {
            $this->moveOffer = ['from' => $offer['from'] ?? null, 'status' => $offer['status'] ?? '', 'targets' => $offer['targets']];
            $this->moveSection = $offer['targets'][0]['key'];
            $this->moveCategory = $offer['targets'][0]['categories'][0]['ulid'];
        }
        $this->moveOpen = true;
    }

    /**
     * «Chuyển bài» in the dialog: moves the saved post as picked (moveToSection judges everything again).
     * A refusal turns the same dialog into «Chưa chuyển được» with its sentence; a move that went through
     * leaves the page.
     */
    public function confirmMove(): void
    {
        $this->moveToSection($this->moveSection, $this->moveCategory);
        /** @var MessageBag $refused */
        $refused = $this->getErrorBag();
        if ($refused->has('move')) {
            $this->moveWhy = Cast::string($refused->first('move'));
        }
    }

    /**
     * «Chuyển vào thùng rác» in the ⋮, for a saved entry — the same move the list's row makes, through
     * the same policy (EntryPolicy::delete): the entry goes to the Trash (kept EntryTrash::days() days)
     * and the editor leaves for its list, which says so with its own «Hoàn tác». The Home page never
     * goes (another page becomes the Home page first), a page with sub-pages goes from the Pages
     * list, where its sub-pages go with it, and a scheduled page this member may not publish stays while a
     * page above it is in the Trash (ScheduledSubPages::heldOutOfTrash); each is refused here with the
     * reason, nothing moved. A right taken away since the
     * screen opened is refused in words, as the list refuses it. An entry already in the Trash (another
     * tab, another member) is not moved again — that would restart its purge clock — and the member is
     * told it changed. A page goes as the list moves it: under the site's page-tree lock (PageRules::lock,
     * taken first), then its row, read again and locked, so no page is moved under it meanwhile.
     */
    public function trash(): void
    {
        abort_if($this->ulid === null, 404);
        $entry = Entry::query()->where('ulid', $this->ulid)->first();
        if ($entry === null) {
            $this->staleRow();

            return;
        }
        try {
            $this->authorize('delete', $entry);
        } catch (AuthorizationException) {
            $this->mayTrash = false;
            $this->refuseTrash(EntryRefusal::for($this->user(), $entry, 'delete'));

            return;
        }

        $held = '';
        try {
            [$outcome, $held] = DB::transaction(fn (): array => app(CategoryItemCounts::class)->batch(function () use ($entry): array {
                if ($entry->type === 'page') {
                    PageRules::lock(app(CurrentSite::class)->id());
                }
                $live = Entry::query()->whereKey($entry->id)->lockForUpdate()->first();
                if ($live === null) {
                    return ['gone', ''];
                }
                app(CategoryScopes::class)->forgetReach();   // the member's limits as they are now, not as the screen read them
                if (! Gate::forUser($this->user())->allows('delete', $live)) {
                    return ['held', EntryRefusal::for($this->user(), $live, 'delete')];
                }
                if ($live->type === 'page' && Entry::query()->where('type', 'page')->where('parent_id', $live->id)->exists()) {
                    return ['kids', ''];
                }
                $rule = app(ScheduledSubPages::class);
                if ($rule->heldOutOfTrash([$live], $this->user()) !== []) {
                    return ['held', $rule->whyOutOfTrash($live)];
                }
                HomePages::remember([$live]);
                $live->delete();

                return ['done', ''];
            }));
        } catch (HomePageLockedException) {
            $outcome = 'home';
        } catch (Throwable $e) {
            $this->refuseTrash($this->conflict($e));

            return;
        }

        if ($outcome !== 'done') {
            match ($outcome) {
                'gone' => $this->staleRow(),
                'kids' => $this->refuseTrash(Cast::string(__('admin.editor.trash_kids'))),
                'held' => $this->refuseTrash($held),
                default => $this->refuseHome(),
            };

            return;
        }

        // nothing is left to save: the page leaves without asking about unsaved changes, and is not drawn
        // again for an entry that is now in the Trash
        $this->saved = $this->tracked();
        $this->skipRender();
        if ($this->type === 'post' && $this->sectionKey === null) {
            // a post of no section leaves for the Pages list, which does not list it: the move is said here
            $name = $entry->translationFor($this->locale)?->title;
            $this->js('window.bsLeaveTo('.Js::encode(route('admin.entries.index')).', '.Js::encode(['text' => Cast::string(__('entries.trashed_one', ['name' => $name ?? $this->unit()]))]).')');

            return;
        }
        // the list says the move with its own message and «Hoàn tác» (Index::sayTrashedInEditor)
        $listUrl = route('admin.entries.index', ($this->sectionKey !== null ? ['section' => $this->sectionKey] : []) + [Index::TRASHED_IN_EDITOR => $entry->ulid]);
        $this->js('window.bsLeaveTo('.Js::encode($listUrl).')');
    }

    /** The refusal of a move to the Trash, in a message that stays until it is closed. */
    private function refuseTrash(string $why): void
    {
        $this->dispatch('bs-toast', text: $why, stay: true, close: Cast::string(__('admin.close')));
    }

    /** The Home page never goes to the Trash: the ⋮ item shows locked from now on, and the reason is said. */
    private function refuseHome(): void
    {
        $this->isHome = true;
        $this->refuseTrash(Cast::string(__('entries.home_trash_why')));
    }

    /**
     * The entry is no longer live (in the Trash, or gone): in a message that stays until it is closed.
     * The screen stays as it is, so nothing typed is lost, and is not drawn again from a row that is gone.
     */
    private function staleRow(): void
    {
        $this->skipRender();
        $this->dispatch('bs-toast', text: Cast::string(__('admin.editor.gone')), stay: true, close: Cast::string(__('admin.close')));
    }

    /**
     * «Trang cha» (board 07): what the picker offers, read when it opens (PageParentChoices). Null for a
     * post and for the Home page, which have no parent to pick.
     *
     * @return array{more: bool, opts: list<array{k: string|null, name: string, lv: int, why: string|null}>}|null
     */
    public function parentChoices(): ?array
    {
        if ($this->ulid === null) {
            $this->authorize('create', Entry::class);
            $page = null;
        } else {
            $page = $this->resolveOrFail($this->ulid);
            $this->authorize('update', $page);
        }
        if ($this->type !== 'page' || $this->pageHome) {
            return null;
        }

        return app(PageParentChoices::class)->for($page);
    }

    /** Keeps the pick this change replaces, so a refused one can be put back (updatedParentUlid). */
    public function updatingParentUlid(): void
    {
        $this->parentBefore = $this->parentUlid;
    }

    /**
     * A pick in «Trang cha», checked as it arrives: a live page of this website (looked up by ulid
     * through the website's scope, so another website's page is never found), not the Home page, not
     * this page or a page under it, and room for this page and its sub-pages within three levels. A
     * refused pick is put back and the reason stays under the field. The parent is shared by every
     * language, so it is picked in the website's default language only. The save checks it all again.
     */
    public function updatedParentUlid(mixed $value): void
    {
        $before = $this->parentBefore;
        $this->parentBefore = null;
        $this->authorizeEditing();
        $this->resetErrorBag('parentUlid');
        if ($this->type !== 'page' || $this->pageHome) {
            $this->parentUlid = $before;

            return;
        }
        $default = app(SiteLocale::class)->default();
        if ($this->locale !== $default) {
            $this->parentUlid = $before;
            $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.shared_guard', ['lang' => Locales::label($default)])), stay: true, close: Cast::string(__('admin.close')));

            return;
        }

        $parent = null;
        if ($value !== null && $value !== '') {
            $parent = is_string($value) ? $this->findPage($value) : null;
            $why = $parent instanceof Entry ? $this->parentRefusal($parent) : Cast::string(__('entries.ed.par_gone'));
            if ($why !== null) {
                $this->parentUlid = $before;
                $this->addError('parentUlid', $why);

                return;
            }
        }
        $this->parentUlid = $parent?->ulid;
        $this->parentName = $parent instanceof Entry ? $this->pageTitle($parent) : '';
        $this->address = $this->previewAddress($this->placedDraft($parent));
        $this->placePageOrder($parent?->id);
    }

    /** Keeps the kind this pick replaces, so a refused one can be put back (updatedPageKind). */
    public function updatingPageKind(): void
    {
        $this->pageKindBefore = $this->pageKind;
    }

    /**
     * A pick in «Loại trang», judged as it arrives (kindRules): one of the kinds, on a page, «Trang chủ»
     * only on the Home page (and nothing else there). A refused pick is put back and the reason stays under the field. The kind
     * is shared by every language, so it is picked in the website's default language only. The save
     * judges it again and writes it with the page.
     */
    public function updatedPageKind(): void
    {
        $before = $this->pageKindBefore;
        $this->pageKindBefore = '';
        $this->authorizeEditing();
        $this->resetErrorBag('pageKind');
        if ($this->type !== 'page' || $this->pageKindLoaded === '') {
            $this->pageKind = $before;

            return;
        }
        $default = app(SiteLocale::class)->default();
        if ($this->locale !== $default) {
            $this->pageKind = $before;
            $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.shared_guard', ['lang' => Locales::label($default)])), stay: true, close: Cast::string(__('admin.close')));

            return;
        }
        try {
            $this->validate(['pageKind' => $this->kindRules()]);
        } catch (ValidationException $e) {
            $this->pageKind = $before;

            throw $e;
        }
    }

    /**
     * «Loại trang» as the rules judge it: one of the kinds (or none: a form that did not read it), on a
     * page only, «Trang chủ» only on the website's Home page (the page at its root address, in any language),
     * and nothing but «Trang chủ» there.
     *
     * @return list<mixed>
     */
    private function kindRules(): array
    {
        return ['nullable', 'string', Rule::enum(PageKind::class), function (string $attribute, mixed $value, Closure $fail): void {
            $onHome = $this->kindHome;
            // «Trang chủ» only on the Home page, and nothing else there (leaving it is picking another page as the Home page)
            // a Home page that already stores another kind keeps it until saved as «Trang chủ» (the one move offered)
            $refused = $value !== null && $value !== '' && ($onHome ? $value !== PageKind::Home->value && $value !== $this->pageKindLoaded : $value === PageKind::Home->value);
            if ($this->type !== 'page' || $refused) {
                $fail(Cast::string(__('entries.ed.kind_invalid')));
            }
        }];
    }

    /**
     * The kinds the picker lists, in the board's order: only «Trang chủ» on the Home page, every other kind elsewhere (leaving Home is picking another page as the Home page,
     * which moves addresses: not done from here).
     *
     * @return list<string>
     */
    private function kindChoices(): array
    {
        $home = $this->kindHome;

        return array_values(array_map(
            static fn (PageKind $kind): string => $kind->value,
            array_filter(PageKindNames::ORDER, static fn (PageKind $kind): bool => $home === ($kind === PageKind::Home)),
        ));
    }

    /** The kind the form opens with: a stored null reads as «Trang thường», or «Trang chủ» on the Home page. */
    private function loadPageKind(mixed $value): void
    {
        $this->pageKind = $this->pageKindLoaded = $this->kindShown(is_string($value) ? PageKind::tryFrom($value) : null);
    }

    /** A stored kind as the field shows it (its value). */
    private function kindShown(?PageKind $kind): string
    {
        return ($kind ?? ($this->kindHome ? PageKind::Home : PageKind::Standard))->value;
    }

    /** Whether this save changes the page's kind: a kind read and picked anew. */
    private function kindChanged(): bool
    {
        return $this->type === 'page' && $this->pageKindLoaded !== '' && $this->pageKind !== '' && $this->pageKind !== $this->pageKindLoaded;
    }

    /**
     * The kind picked, as it is stored: a plain page as none, and the Home page's own kind as none too
     * (kindShown reads none there as «Trang chủ»), so each state has one stored form.
     */
    private function kindPicked(): ?PageKind
    {
        $picked = PageKind::tryFrom($this->pageKind);

        return $picked === PageKind::Home && $this->kindHome ? null : PageKind::stored($picked);
    }

    /** After a save that went through: the kind picked is the one the next save compares against. */
    private function kindSaved(): void
    {
        if ($this->type === 'page' && ! $this->sharedLocked()) {
            $this->pageKindLoaded = $this->pageKind;
        }
    }

    /**
     * «Thêm trang con» from the Trang list: the parent it names, kept when it is a live page of this
     * website that may hold one more level (not the Home page, not a third-level page). Anything else —
     * a malformed key, a page of another website, a page in the Trash, a page that cannot take one more
     * level — is not kept: the form starts as a top page, and says why under «Trang cha».
     */
    private function presetParent(mixed $value): void
    {
        if ($value === null || $value === '') {
            return;
        }
        $parent = is_string($value) ? $this->findPage($value) : null;
        if ($parent === null) {
            $this->addError('parentUlid', Cast::string(__('entries.ed.par_gone')));

            return;
        }
        $why = $this->parentRefusal($parent);
        if ($why !== null) {
            $this->addError('parentUlid', $why);

            return;
        }
        $this->parentUlid = $parent->ulid;
        $this->parentLoaded = $parent->ulid;
        $this->parentName = $this->pageTitle($parent);
        $this->address = $this->previewAddress($this->placedDraft($parent));
    }

    /**
     * The page's place in the tree as the form opens: its parent (in the Trash too: it is still under it),
     * and whether it is the Home page — known already when the frame asked (a member who may delete it),
     * else read from the language being edited (its slug is the Home one), with no query, or asked once when
     * that language is not written yet: a page that is the Home page in another written language only still
     * has its move refused on save (MovePage).
     */
    /**
     * @param  ?int  $placeBefore  the live pages before it, as the open read them (openEntry)
     * @param  ?bool  $homeInAnyLanguage  whether the page is the Home page in any language, as the open read it (openEntry)
     */
    private function loadParent(Entry $entry, ?EntryTranslation $translation, ?int $placeBefore = null, ?bool $homeInAnyLanguage = null): void
    {
        $this->pageHome = match (true) {
            $this->mayTrash => $this->isHome,
            $translation instanceof EntryTranslation => in_array($translation->slug, [PathBuilder::HOME_SLUG, ''], true),
            // a language not written yet has no slug to tell: asked once, so its link stays the root
            default => $homeInAnyLanguage ?? HomePages::is($entry),
        };
        // the kind reads the Home page in any language, as the list does: what frameRights asked is reused, else one query
        $this->kindHome = $this->mayTrash || $entry->status === EntryStatus::Published->value ? $this->homePage : ($translation instanceof EntryTranslation ? $this->pageHome || ($homeInAnyLanguage ?? HomePages::is($entry)) : $this->pageHome);
        $parent = $entry->parent_id === null ? null : Entry::withTrashed()->whereKey($entry->parent_id)->first(['id', 'site_id', 'ulid', 'type']);
        $this->parentUlid = $parent?->ulid;
        $this->parentLoaded = $parent?->ulid;
        $this->parentName = $parent instanceof Entry ? $this->pageTitle($parent) : '';
        $this->loadPageOrder($entry, $placeBefore);
    }

    /** A live page of this website by its ulid (the website's scope: another website's is never found). */
    private function findPage(string $ulid): ?Entry
    {
        return Str::isUlid($ulid) ? Entry::query()->where('ulid', $ulid)->where('type', 'page')->first() : null;
    }

    /**
     * Why $parent cannot be this page's parent, in the picker's words (board 07), or null: the Home page
     * has no sub-pages; the page itself and the pages under it are refused; the parent's level plus the
     * page's branch (sub-pages in the Trash included, PageRules::heightOf) may not pass three levels. The
     * parent the page has now is always fine: keeping it moves nothing.
     */
    private function parentRefusal(Entry $parent): ?string
    {
        if (HomePages::is($parent)) {
            return Cast::string(__('entries.move_refused_parent_home'));
        }
        $page = $this->ulid !== null ? $this->resolveOrFail($this->ulid) : null;
        if ($page !== null && $parent->id === $page->parent_id) {
            return null;
        }
        if ($page !== null && $parent->id === $page->id) {
            return Cast::string(__('entries.ed.par_why_self'));
        }
        $ancestors = PageRules::ancestorsOf($parent);
        if ($page !== null && in_array($page->id, $ancestors, true)) {
            return Cast::string(__('entries.ed.par_why_sub'));
        }
        $height = $page === null ? 1 : PageRules::heightOf($page);
        if ($height === null) {
            return Cast::string(__('entries.move_refused_branch_too_big'));
        }
        $level = count($ancestors) + 1;
        if ($level + $height > PageRules::MAX_DEPTH) {
            return $height > 1
                ? Cast::string(__('entries.ed.par_why_branch'))
                : Cast::string(__('entries.ed.par_why_level', ['n' => $level + 1]));
        }

        return null;
    }

    /** Does this save change the page's parent? Only a page that is not the Home page, in the default language. */
    private function reparenting(): bool
    {
        return $this->type === 'page' && $this->ulid !== null && ! $this->pageHome
            && $this->parentUlid !== $this->parentLoaded
            && $this->locale === app(SiteLocale::class)->default();
    }

    /**
     * A new page's first save in the website's page tree, in its own savepoint of the request's
     * transaction (the page-tree lock is held to the end of the request, through the translation and a
     * publish). The save has already taken the plan's cap lock (EntryCap, held to the request's end);
     * here the site's page-tree lock comes next, before any page row is locked (PageRules::lock), as every writer
     * of the tree takes it, then the page made the last of the top-level pages, or, under the picked
     * parent, the parent read again and checked — a live page of this website, not the Home page, with
     * room for one more level — and the page made the last of its sub-pages. A refusal writes nothing
     * and keeps the form as typed (null). The address is checked when the page is published
     * (RouteSync), as for every page.
     *
     * @param  array<string, mixed>  $fields
     */
    private function createInTree(array $fields): ?Entry
    {
        try {
            $entry = DB::transaction(function () use ($fields): Entry {
                PageRules::lock(app(CurrentSite::class)->id());
                if ($this->parentUlid === null) {
                    $last = Entry::query()->where('type', 'page')->whereNull('parent_id')->max('position');

                    return Entry::query()->create($fields + ['position' => $last === null ? 0 : Cast::int($last) + 1]);
                }
                $parent = $this->findPage((string) $this->parentUlid) ?? throw new PageMoveRejectedException('parent_invalid');
                if (HomePages::is($parent)) {
                    throw new PageMoveRejectedException('parent_home');
                }
                if (PageRules::levelOf($parent) + 1 > PageRules::MAX_DEPTH) {
                    throw new PageMoveRejectedException('too_deep');
                }
                $last = Entry::query()->where('type', 'page')->where('parent_id', $parent->id)->max('position');

                return Entry::query()->create($fields + ['parent_id' => $parent->id, 'position' => $last === null ? 0 : Cast::int($last) + 1]);
            });
        } catch (PageMoveRejectedException $refused) {
            $this->refuseParent($refused);

            return null;
        }
        $this->parentLoaded = $this->parentUlid;

        return $entry;
    }

    /**
     * Move the page, with its sub-pages, under the picked parent (null: the top level) through MovePage —
     * the one definition of a move: the tree's rules, the addresses and their 301s, the audit — at the
     * place typed in «Thứ tự» ($at, from 0), else at the end of its sub-pages; «Thứ tự» then shows the
     * place it took. False, with the reason shown, when it refuses.
     */
    private function moveToParent(Entry $entry, ?int $at = null): bool
    {
        $parent = null;
        if ($this->parentUlid !== null) {
            $parent = $this->findPage($this->parentUlid);
            if (! $parent instanceof Entry) {
                $this->refuseParent(new PageMoveRejectedException('parent_invalid'));

                return false;
            }
        }
        try {
            $moved = $at === null ? app(MovePage::class)->into($entry, $parent) : app(MovePage::class)->handle($entry, $parent, $at);
            $entry->setRawAttributes(['parent_id' => $moved['parent'], 'position' => $moved['position']] + $entry->getAttributes(), true);
            $entry->unsetRelation('parent');
        } catch (PageMoveRejectedException $refused) {
            if ($refused->reason !== 'here_already') {
                $this->refuseParent($refused);

                return false;
            }
        }
        $this->loadPageOrder($entry);
        $this->parentLoaded = $this->parentUlid;
        $this->liveAddress = $this->routedAddress($entry->id);

        return true;
    }

    /**
     * The rows MovePage locks, taken now, in id order as it takes them, before this save's own lock on the
     * page's row: the page, the parent picked, the parent it has now, the pages above both, the live pages
     * beside it now and beside it there, and the live pages under it (they move with it). A
     * writer that locks several pages in id order (the list's bulk actions) then never holds one of them
     * while waiting for the page this save already holds. Its place is read again under the page-tree
     * lock (a move may have committed while this save waited for it); each list is read as MovePage reads
     * it, at most one past its limit, and a parent that is gone locks nothing (the move is refused).
     */
    private function lockMoveRows(Entry $entry): void
    {
        $parent = $this->parentUlid === null ? null : $this->findPage($this->parentUlid);
        $parentId = $parent?->id;
        if ($this->parentUlid !== null && $parentId === null) {
            return;
        }
        $from = Entry::withTrashed()->whereKey($entry->id)->value('parent_id');
        $from = $from === null ? null : Cast::int($from);
        $beside = static fn (?int $id): array => Entry::query()->where('type', 'page')
            ->when($id === null, fn (Builder $q) => $q->whereNull('parent_id'), fn (Builder $q) => $q->where('parent_id', $id))
            ->orderBy('position')->orderBy('id')->limit(MovePage::SIBLINGS_MAX + 1)->pluck('id')
            ->map(static fn (mixed $sibling): int => Cast::int($sibling))->all();
        $old = $beside($from);
        $new = $beside($parentId);
        if (count($old) > MovePage::SIBLINGS_MAX || count($new) > MovePage::SIBLINGS_MAX) {
            return;   // MovePage refuses the move before it locks a row
        }
        $above = $from === $parentId ? [] : [...PageRules::above($entry->id, $from), ...($parent === null ? [] : PageRules::ancestorsOf($parent))];
        $ids = [$entry->id, ...($parentId === null ? [] : [$parentId]), ...($from === null ? [] : [$from]), ...$above, ...$old, ...$new, ...PageRules::subPageIds($entry)];
        Entry::withTrashed()->whereKey(array_values(array_unique($ids)))->orderBy('id')->lock(MovePage::ROW_LOCK)->pluck('id');
    }

    /** A refused «Trang cha» on save: the reason under the field and in a message that stays; nothing saved. */
    private function refuseParent(PageMoveRejectedException $refused): void
    {
        if ($refused->reason === 'page_invalid') {
            // the page itself went to the Trash meanwhile: said as for any save of a page that is gone
            $this->saveFailed = true;
            $this->staleRow();

            return;
        }
        $why = $refused->reason === 'parent_invalid' ? Cast::string(__('entries.ed.par_gone')) : PageMoveWords::why($refused);
        $this->saveFailed = true;
        $this->addError('parentUlid', $why);
        $this->dispatch('bs-toast', text: $why, stay: true, close: Cast::string(__('admin.close')));
    }

    /** The page's title in the website's default language (another language's when that one has none). */
    private function pageTitle(Entry $page): string
    {
        $title = EntryTranslation::query()->where('entry_id', $page->id)->where('title', '!=', '')
            ->orderByRaw('locale = ? desc', [app(SiteLocale::class)->default()])->orderBy('locale')->value('title');

        return is_string($title) && $title !== '' ? $title : Cast::string(__('entries.untitled'));
    }

    /** This page as it would be under $parent, for the address preview. */
    private function placedDraft(?Entry $parent): Entry
    {
        $entry = $this->ulid !== null ? $this->resolveOrFail($this->ulid) : new Entry(['type' => $this->type]);
        $entry->setRawAttributes(['parent_id' => $parent?->id] + $entry->getAttributes());
        $entry->setRelation('parent', $parent);

        return $entry;
    }

    /**
     * The post sections the move dialog can offer among these rows (CategorySections::isPostSection, and an
     * entry type of post: a section with no type is not a target).
     *
     * @param  EloquentCollection<int, ContentSection>  $rows
     * @return list<ContentSection>
     */
    public static function offerableSections(EloquentCollection $rows): array
    {
        return array_values($rows->filter(static fn (ContentSection $row): bool => $row->entry_type === 'post'
            && CategorySections::isPostSection($row->key, $row->taxonomy_id, $row->entry_type, (bool) $row->getAttribute('root_covered')))->all());
    }

    /**
     * Another section than this post's own could take it. With two or more offerable sections one is always
     * left whichever the post is in; with one, the post must sit in none or in another (the resolver's key for
     * its main category, read only then).
     */
    private function hasOtherPostSection(): bool
    {
        $offer = self::offerableSections($this->sectionRows());
        // the legal documents section counts only where its feature is on (the dialog skips it otherwise);
        // asked only when the answer could turn on it, as asking reads the website's plan
        $legal = array_filter($offer, static fn (ContentSection $row): bool => $row->key === LegalDocumentSection::KEY);
        if ($legal !== [] && count($offer) <= 2 && app(LegalDocumentSection::class)->hides(LegalDocumentSection::KEY)) {
            $offer = array_values(array_filter($offer, static fn (ContentSection $row): bool => $row->key !== LegalDocumentSection::KEY));
        }
        if (count($offer) !== 1) {
            return count($offer) > 1;
        }
        // a stored post under no section (looseHome, from its stored categories even while a pending change is open) has none
        $own = ! $this->looseHome && $this->categoryId !== null ? $this->sectionKeyOf($this->choices(), $this->categoryId) : null;

        return ! is_string($own) || $own !== $offer[0]->key;
    }

    /**
     * What the frame's «Xem trước» and ⋮ offer for a saved entry: the member's preview and delete rights, and whether
     * it is the Home page; and whether the plan closes its section. Read when the form opens and when a save files
     * the post anew, never on a redraw.
     */
    private function frameRights(Entry $entry): void
    {
        $user = $this->user();
        $this->mayPreview = $user->can('preview', $entry);
        $this->mayTrash = $user->can('delete', $entry);
        $this->mayMove = $this->type === 'post' && $user->can('update', $entry) && $this->hasOtherPostSection();
        $this->sectionShut = app(SectionWrites::class)->closedNameOf($entry);
        // asked only where it changes something (the ⋮'s Trash item, the status list of live content): one query
        $home = ($this->mayTrash || $entry->status === EntryStatus::Published->value) && HomePages::is($entry);
        $this->homePage = $home;
        $this->isHome = $this->mayTrash && $home;
    }

    /** This entry's edit address, in the language being edited when that is not the site's default. */
    private function editUrl(Entry $entry): string
    {
        $query = $this->locale !== app(SiteLocale::class)->default() ? ['locale' => $this->locale] : [];

        return route('admin.entries.edit', ['ulid' => $entry->ulid] + $query);
    }

    private static function iso(?DateTimeInterface $at): ?string
    {
        return $at !== null ? CarbonImmutable::instance($at)->utc()->toIso8601String() : null;
    }

    /**
     * The template_override this form stores for a post: the variant picked, else none — but a layout
     * stored some other way (a content pack, a copy) is kept, since the form does not offer it.
     */
    private function formTemplate(?string $stored): ?string
    {
        if ($this->type !== 'post') {
            return $stored;
        }
        if ($this->templateKey !== '') {
            return $this->templateKey;
        }

        return TemplateCatalog::variant($stored) !== null ? null : $stored;
    }

    /** A template_override as «Mẫu hiển thị» names it (the stale question, the history). */
    private function templateName(mixed $template): string
    {
        return match ($template) {
            TemplateCatalog::VARIANT_HERO => Cast::string(__('entries.ed.tpl_hero', ['doc' => $this->docNoun()])),
            TemplateCatalog::VARIANT_WIDE => Cast::string(__('entries.ed.tpl_wide')),
            null, '' => Cast::string(__('entries.rev.tpl_default')),
            default => Cast::string($template),
        };
    }

    /** A display day as the website writes dates; '' when none (the real day shows). */
    private function dayName(string $day): string
    {
        $at = $day !== '' ? CarbonImmutable::createFromFormat('!Y-m-d', $day) : null;

        return $at instanceof CarbonImmutable ? SiteTime::formatDay($at, app(SiteTime::class)->dateFormat(), $this->locale) : '';
    }

    /** The short word for the content in «Ảnh lớn đầu …» / «Ngày đăng hiện trên …» (board 07 docN). */
    private function docNoun(): string
    {
        return Cast::string(__($this->type === 'page' ? 'entries.ed.doc_page' : 'entries.ed.doc_post'));
    }

    /**
     * Whether what is edited here of a live post goes into a pending change. A member who may publish a post no
     * workflow governs, with no change open when the form was read, writes live (a change opened since in
     * another tab refuses the save as stale).
     */
    private function editsHeldBack(): bool
    {
        return $this->ulid !== null && $this->status === EntryStatus::Published->value
            && ($this->governingWorkflow() !== null || ! $this->mayPublish || $this->changeSeen !== null);
    }

    /** Whether the schedule locks this post for this member (approved for later: for everyone). */
    private function scheduleLocked(): bool
    {
        $scheduled = $this->ulid !== null && $this->status === EntryStatus::Scheduled->value
            ? Entry::query()->where('ulid', $this->ulid)->first() : null;

        return $scheduled !== null && app(SaveEntryDraft::class)->scheduleLock($scheduled, $this->user()) !== null;
    }

    /** One value for every language (cover, look, shown day): set in the website's default language only. */
    private function sharedLocked(): bool
    {
        return $this->locale !== app(SiteLocale::class)->default();
    }

    /** The name of the title box: «Tiêu đề», or a section's own word for it («Trích yếu (tên văn bản)»). */
    private function titleLabel(): string
    {
        return $this->type === 'page' ? Cast::string(__('entries.ed.title_page')) : SectionWords::text($this->sectionKey, 'entries.ed.title_post');
    }

    /** What is being edited, in the sentence: "trang", the section's own word for one item, or the section's name ("tin tức"). */
    private function unit(): string
    {
        $own = 'sections.'.$this->sectionKey.'.entries.noun_post';

        return match (true) {
            $this->type === 'page' => (string) __('entries.noun_page'),
            // a section whose name is not the name of one of its items («tài liệu» in «Thư viện tài liệu»)
            Lang::has($own) => (string) __($own),
            default => mb_strtolower($this->listLabel),
        };
    }

    /** Whether visitors can open the website in the open language, as the language bar read it (no bar: a one-language site). */
    private function openLanguagePublic(): bool
    {
        foreach ($this->langBar as $version) {
            if ($version['current']) {
                return $version['public'];
            }
        }

        return true;
    }

    /** Whether the default language's version is published, as the language bar read it. */
    private function mainVersionLive(): bool
    {
        foreach ($this->langBar as $version) {
            if ($version['source']) {
                return $version['live'];
            }
        }

        return false;
    }

    /** Whether the open language's version of a published entry is not published, as readLangBar() read it. */
    private function openVersionUnpublished(): bool
    {
        foreach ($this->langBar as $version) {
            if ($version['current']) {
                return ! $version['live'];
            }
        }

        return $this->soleVersionOff;
    }

    /**
     * The status pill of the "Đăng" card: the saved status (a new entry reads as a draft).
     *
     * @return array{status: string, label: string}
     */
    private function statusPill(): array
    {
        $status = $this->status ?? 'draft';
        // a live entry, but not the version that is open: it is not on the website
        if ($status === 'published' && $this->openVersionUnpublished()) {
            return ['status' => 'draft', 'label' => (string) __('entries.status_not_public')];
        }
        // published, in a language the website does not show visitors yet
        if ($status === 'published' && ! $this->openLanguagePublic()) {
            return ['status' => 'draft', 'label' => (string) __('entries.ed.pill_lang_closed')];
        }
        $key = 'entries.ed.pill_'.$status;

        return ['status' => $status, 'label' => Lang::has($key) ? (string) __($key) : $status];
    }

    /**
     * The save state beside the title while nothing is being typed: a new entry not saved yet,
     * saved at a time, or a field to fix. The browser shows the typing states over it. `short` is
     * the phone's one bar line (board 07: «Đã lưu 09:40» · «Chưa lưu»).
     *
     * @return array{key: string, icon: string, text: string, short: string, full: string, tip: string}
     */
    private function saveNote(): array
    {
        if ($this->saveFailed) {
            $text = (string) __('catalog.ed.sv_error');

            return ['key' => 'error', 'icon' => 'ri-error-warning', 'text' => $text, 'short' => (string) __('catalog.ed.sv_dirty_short'), 'full' => $text, 'tip' => $text];
        }

        $at = $this->savedAt !== null ? app(SiteTime::class)->forDisplay(CarbonImmutable::parse($this->savedAt)) : null;
        if (! $at instanceof CarbonImmutable) {
            $text = (string) __('entries.ed.sv_new', ['unit' => Str::ucfirst($this->unit())]);

            return ['key' => 'auto', 'icon' => 'ri-draft', 'text' => $text, 'short' => (string) __('catalog.ed.sv_dirty_short'), 'full' => $text, 'tip' => $text];
        }

        $today = $at->isSameDay(app(SiteTime::class)->now());
        $time = $at->format('H:i');
        $full = (string) ($today ? __('catalog.ed.sv_full_today', ['time' => $time]) : __('catalog.ed.sv_full_day', ['time' => $time, 'day' => $at->format('d/m/Y')]));
        // the draft's own save reads «Đã lưu nháp …» (board 07); a button's save «Đã lưu …»
        $when = $today ? $time : $at->format('d/m');
        $text = (string) __($this->autoSaved ? 'entries.ed.sv_auto' : 'entries.ed.sv_saved', ['when' => $when]);

        return ['key' => 'saved', 'icon' => 'ri-checkbox-circle', 'text' => $text, 'short' => (string) __('catalog.ed.sv_short', ['when' => $when]), 'full' => $full, 'tip' => (string) __('catalog.ed.sv_tip', ['text' => $full])];
    }

    /**
     * The bar's two buttons. The secondary one saves keeping the status; the main one publishes
     * ("Đăng", "Cập nhật" on live content), sends for review for a member who may not publish
     * ("Gửi duyệt"), or saves a scheduled, private or archived entry as it is. Under an approval
     * workflow the moves are the workflow block's, so the bar keeps only the save. No button at all on a
     * scheduled entry locked for this member ($locked): its save would be refused.
     *
     * @return array{secondary: string|null, primary: string|null, primaryAction: string, primaryIcon: string}
     */
    private function actions(?Workflow $workflow, ?Entry $liveRow, bool $locked): array
    {
        if ($locked) {
            return ['secondary' => null, 'primary' => null, 'primaryAction' => 'save', 'primaryIcon' => 'ri-save-3'];
        }
        // the status picked in «Khi lưu, bài sẽ là» decides the buttons, as it decides the save (board 07)
        $saved = $this->status ?? 'draft';
        $status = $this->effectiveStatus();
        $draftWord = (string) __($status === 'draft' ? 'entries.save_draft' : 'entries.ed.save_plain');
        // live content whose edits go into its pending change (EditsPendingChange)
        $held = $this->changeButtons($workflow, $liveRow);
        if ($held !== null) {
            return $held;
        }
        if ($workflow !== null) {
            return ['secondary' => $draftWord, 'primary' => null, 'primaryAction' => 'save', 'primaryIcon' => 'ri-save-3'];
        }

        $user = $this->user();
        $canPublish = $this->mayPublish;
        if (in_array($status, ['published', 'scheduled', 'private', 'archived'], true)) {
            return [
                'secondary' => null,
                // a new entry set to «Hẹn giờ đăng» is not updated yet: its button reads «Đăng» (board 07)
                'primary' => (string) __(match (true) {
                    ! $canPublish => 'entries.ed.save_plain',
                    $this->ulid === null, $status === 'published' && $this->openVersionUnpublished() => 'entries.publish',
                    default => 'entries.ed.update',
                }),
                'primaryAction' => $canPublish && $status === 'published' ? 'publish' : 'save',
                'primaryIcon' => $canPublish ? 'ri-send-plane-fill' : 'ri-save-3',
            ];
        }

        return match (true) {
            $canPublish => ['secondary' => $draftWord, 'primary' => (string) __('entries.publish'), 'primaryAction' => 'publish', 'primaryIcon' => 'ri-send-plane-fill'],
            // Already waiting for review: sending it again moves nothing, so only the save stays.
            $saved !== 'pending' && $user->can('entries.submit') => ['secondary' => $draftWord, 'primary' => (string) __('entries.ed.submit'), 'primaryAction' => 'publish', 'primaryIcon' => 'ri-send-plane'],
            default => ['secondary' => $draftWord, 'primary' => null, 'primaryAction' => 'save', 'primaryIcon' => 'ri-save-3'],
        };
    }

    /**
     * The leave dialog's sentence and its buttons, and which save it runs (the bar's save, or its
     * main button when the bar has no other); none on an entry locked for this member ($locked).
     *
     * @param  array{secondary: string|null, primary: string|null, primaryAction: string, primaryIcon: string}  $actions
     * @return array{body: string, save: string, discard: string, method: string|null}
     */
    private function leaveWords(array $actions, bool $locked): array
    {
        return [
            'body' => (string) __('entries.ed.leave_body', ['unit' => $this->unit()]),
            'save' => (string) __('entries.ed.leave_save'),
            'discard' => (string) __('entries.ed.leave_discard'),
            'method' => match (true) {
                $locked => null,
                $actions['secondary'] !== null => 'save',
                default => $actions['primaryAction'],
            },
        ];
    }

    /**
     * What the full-screen builder's frame says around the page (board 27): the website's address for its
     * heading, the context note (L1: what «Lưu & thu nhỏ» does to live content), the save it runs (the
     * leave dialog's; none on a locked entry), «Trang này» (blocks and size against the save's ceilings, from the form in hand:
     * no query), the frame's address, and the theme link for a member who may change the website's look.
     *
     * @param  array{body: string, save: string, discard: string, method: string|null}  $leave
     * @param  array{secondary: string|null, primary: string|null, primaryAction: string, primaryIcon: string}  $actions
     * @return array{host: string, address: string, note: string|null, live: bool, save: string|null, main: array{label: string, action: string, icon: string, live: bool}|null, count: int, kb: string, pct: int, over: bool, maxBlocks: int, maxKb: int, preview: string|null, theme: string|null}
     */
    private function builderShell(?Entry $liveRow, array $leave, array $actions): array
    {
        $body = $this->prose ? $this->proseLayout() : $this->blocks;
        $bytes = $body === [] ? 0 : strlen((string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        $live = $this->ulid !== null && $this->status === EntryStatus::Published->value;
        $unit = mb_strtolower($this->unit());

        return [
            'host' => SeoFields::publicHost(),
            'address' => $this->liveUrl() ?? $this->address['base'].($this->isHome ? '' : $this->slug),
            'note' => match (true) {
                ! $live => null,
                // live content held back (a workflow, no right to publish, a change waiting) has its live row
                $liveRow !== null => Cast::string(__('entries.pb.note_review')),
                default => Cast::string(__('entries.pb.note_live', ['unit' => $unit])),
            },
            'live' => $live,
            'save' => $leave['method'],
            'main' => $this->builderMain($actions),
            'count' => count($body),
            'kb' => (string) Number::format($bytes / 1024, precision: 1, locale: app()->getLocale()),
            'pct' => min(100, intdiv($bytes * 100, ValidPageJson::MAX_BYTES)), // 100 only once it is full
            'over' => count($body) > ValidPageJson::MAX_BLOCKS || $bytes > ValidPageJson::MAX_BYTES,
            'maxBlocks' => ValidPageJson::MAX_BLOCKS,
            'maxKb' => intdiv(ValidPageJson::MAX_BYTES, 1024),
            'preview' => $this->ulid !== null ? route('admin.entries.builder-preview', ['ulid' => $this->ulid]) : null,
            'theme' => $this->user()->can('settings.manage') ? route('admin.settings.appearance') : null,
        ];
    }

    /**
     * The main button of the builder's bar (board 27 «Cập nhật»): the editor's own main button, or its save
     * when it has no other; none when the editor has none. `live`: the press itself puts this language on the
     * website, so items to look at are named first («Vẫn đăng»). What a member may do is decided by the
     * action, as for the editor's button.
     *
     * @param  array{secondary: string|null, primary: string|null, primaryAction: string, primaryIcon: string}  $actions
     * @return array{label: string, action: string, icon: string, live: bool}|null
     */
    private function builderMain(array $actions): ?array
    {
        $label = $actions['primary'] ?? $actions['secondary'];
        if ($label === null) {
            return null;
        }
        $action = $actions['primary'] !== null ? $actions['primaryAction'] : 'save';

        return [
            'label' => $label,
            'action' => $action,
            'icon' => $actions['primary'] !== null ? $actions['primaryIcon'] : 'ri-save-3',
            'live' => $action === 'publish' && $this->mayPublish,
        ];
    }

    /** The live address of published content (no scheme); null when this language is not live. */
    private function liveUrl(): ?string
    {
        return $this->status === 'published' ? $this->liveAddress : null;
    }

    /**
     * The live address visitors can open (no scheme): the live one, unless the language is switched on
     * for editors only or the plan takes the post's section off the website, where it answers 404 to
     * everyone («Xem trước» shows it). The address field and
     * the band keep the live one: the version is published and routed (a slug change still leaves a 301).
     */
    private function publicUrl(): ?string
    {
        $live = $this->liveUrl();

        return $live !== null && $this->sectionShut === null && app(SiteLocale::class)->isPublic($this->locale) ? $live : null;
    }

    /**
     * Where visitors reach this language's page (no scheme): the path of its route, which only a
     * publish writes, with the language prefix PathBuilder puts on it. Null unless the entry is
     * published and this language's version is published and has a route — a language saved on a
     * live entry but never published has no address yet.
     */
    private function routedAddress(int $entryId): ?string
    {
        if ($this->status !== 'published') {
            return null;
        }

        $path = SiteRoute::query()
            ->where('entry_id', $entryId)
            ->where('locale', $this->locale)
            ->whereExists(fn (QueryBuilder $translation) => $translation->selectRaw('1')->from('entry_translations')
                ->whereColumn('entry_translations.entry_id', 'routes.entry_id')
                ->whereColumn('entry_translations.site_id', 'routes.site_id')
                ->where('entry_translations.locale', $this->locale)
                ->where('entry_translations.status', 'published'))
            ->value('path');
        if (! is_string($path)) {
            return null;
        }

        if ($this->addressHost === '') {
            $this->addressHost = SeoFields::publicHost();
        }

        return $this->addressHost.app(PathBuilder::class)->publicUrl($path, $this->locale);
    }

    /**
     * @return array<string, mixed>
     */
    protected function rules(): array
    {
        // a shared block this entry stores now stays allowed once it is gone (read only if one is not found)
        $rules = self::onFormFields(app(EntryContentRules::class)->rules($this->ulid !== null ? EntryContentRules::storedRefs($this->ulid) : []));
        // the featured image's words: one line of plain text (normalized before validation)
        $rules['coverAlt'] = ['nullable', 'string', 'max:'.EntryContentRules::COVER_ALT_MAX, $this->plainCoverAlt(...)];
        // the words the page should be found by: one line of plain text (normalized before validation)
        $rules['focusKeyword'] = ['nullable', 'string', 'max:'.EntryContentRules::FOCUS_KEYWORD_MAX, $this->plainFocusKeyword(...)];

        // A post's URL is its category slug + post slug, so a post must have a category.
        if ($this->type === 'post') {
            $rules['categoryId'] = [
                'required', 'integer',
                Rule::exists('taxonomies', 'id')->where('vocabulary', 'post_cat'),
                $this->keepsGovernedSection(...),
                $this->staysInCategoryLimits(...),
            ];
            // the other categories: each one a post category of this website, at most what the pivot
            // keeps below the facet terms
            $rules['categoryIds'] = ['array', 'max:'.(Entry::FACET_POSITION_BASE - 1), $this->arePostCategories(...)];
            $rules['categoryIds.*'] = ['integer', 'distinct'];
            // «Thuộc tính bài»: a look the theme draws for posts, a real calendar day
            // «Thẻ»: names a tag can have (EntryTags::clean), at most the tags one post carries
            $rules['tags'] = ['array', 'max:'.EntryTags::MAX_TAGS];
            $rules['tags.*'] = ['string', function (string $attribute, mixed $value, Closure $fail): void {
                if (! is_string($value) || EntryTags::clean($value, $this->locale) === null) {
                    $fail(Cast::string(__('entries.ed.tag_invalid', ['max' => EntryTags::NAME_MAX])));
                }
            }];
            $rules['templateKey'] = ['string', Rule::in(TemplateCatalog::names(TemplateCatalog::ROLE_POST_VARIANT))];
            $rules['displayDate'] = ['nullable', 'string', 'date_format:Y-m-d', static function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && $value !== '' && ! DisplayDate::valid($value)) {
                    $fail(Cast::string(__('entries.ed.pd_invalid')));
                }
            }, new DisplayDateNotAfterToday(app(SiteTime::class)->zone(), $this->storedDisplayDate, app(SiteTime::class)->dateFormat(), $this->locale)];
        }
        // «Loại trang»: one of the kinds, on a page only
        $rules['pageKind'] = $this->kindRules();
        // «Gỡ khỏi website lúc»: judged only when this save changes it (one already past on an entry taken down is normal)
        $rules['expiresAt'] = $this->expiresAt !== $this->expiresLoaded
            ? ['string', new ExpiryTime(app(SiteTime::class)->zone(), $this->formPublishAt())]
            : ['string'];

        return [...$rules, ...$this->jobRules()];
    }

    /**
     * A post an active workflow governs may not be re-filed out of that workflow's section.
     *
     * The gate asks "which workflow governs this entry?" AFTER the save has written the picked
     * category, and `categoryId` is client-owned — so without this rule, re-pointing the picker
     * at a category no section binds, pressing Publish, and re-pointing it back would take the
     * post public with no approval and no trail. Filing it under another category of the SAME
     * section (a sub-category, say) is ordinary editing and stays allowed.
     */
    private function keepsGovernedSection(string $attribute, mixed $value, Closure $fail): void
    {
        if ($this->ulid === null || ! is_numeric($value)) {
            return;   // a new post has nothing to escape from; `exists` reports a bad value
        }

        $workflows = app(EntryWorkflowResolver::class);
        $current = $workflows->forEntry($this->resolveOrFail($this->ulid));
        if ($current === null) {
            return;   // tier-1 content: filing is free
        }

        $target = Taxonomy::query()->whereKey((int) $value)->first();
        $destination = $target instanceof Taxonomy ? $workflows->forCategory($target) : null;

        if ($destination?->id !== $current->id) {
            $fail(__('entries.category_governed', ['workflow' => $current->name]));
        }
    }

    /**
     * Every id in the list a post category of this website: one count, scoped to the site, however
     * many there are (`integer` / `max` report a bad list).
     */
    private function arePostCategories(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value) || $value === [] || count($value) >= Entry::FACET_POSITION_BASE) {
            return;
        }
        $ids = [];
        foreach ($value as $id) {
            if (! is_int($id)) {
                return;
            }
            $ids[$id] = true;
        }
        // BelongsToSite's scope keeps the explicit site_id = ? on the count
        $found = Taxonomy::query()->where('vocabulary', 'post_cat')->whereIn('id', array_keys($ids))->count();
        if ($found !== count($ids)) {
            $fail(__('entries.category_invalid'));
        }
    }

    /**
     * A member limited to some categories files a post only inside them (EntryPolicy::fileUnder):
     * said on the field here; EntryCategoryWriter refuses the write itself whatever the form sends.
     */
    private function staysInCategoryLimits(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_numeric($value)) {
            return;   // `required` / `integer` report it
        }

        $response = Gate::inspect('fileUnder', [Entry::class, 'post', (int) $value]);
        if ($response->denied()) {
            $fail((string) $response->message());
        }
    }

    /**
     * @return array<string, string>
     */
    protected function messages(): array
    {
        return [
            ...self::onFormFields(app(EntryContentRules::class)->messages()),
            'categoryId.required' => __('entries.category_required'),
            'categoryId.exists' => __('entries.category_invalid'),
            'categoryIds.*' => __('entries.category_invalid'),
            'coverAlt.max' => __('entries.ed.cover_alt_too_long', ['max' => EntryContentRules::COVER_ALT_MAX]),
            'focusKeyword.max' => __('entries.ed.keyword_too_long', ['max' => EntryContentRules::FOCUS_KEYWORD_MAX]),
            'templateKey.in' => __('entries.ed.tpl_invalid'),
            'pageKind.enum' => __('entries.ed.kind_invalid'),
            'displayDate.date_format' => __('entries.ed.pd_invalid'),
            'tags.max' => __('entries.ed.tag_full', ['max' => EntryTags::MAX_TAGS]),
        ];
    }

    /** «Mô tả ảnh» is words, never markup (EntryContentRules::coverAlt, as a restored version is held). */
    private function plainCoverAlt(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && PlainText::hasMarkup($value)) {
            $fail(__('entries.ed.cover_alt_markup'));
        }
    }

    /** «Từ khóa muốn lên top» is words, never markup (EntryContentRules::focusKeyword, as a restored version is held). */
    private function plainFocusKeyword(string $attribute, mixed $value, Closure $fail): void
    {
        if (is_string($value) && PlainText::hasMarkup($value)) {
            $fail(__('entries.ed.keyword_markup'));
        }
    }

    /**
     * The content rules (or their messages) keyed by this form's field names: the Google fields are
     * columns `seo_title`/`seo_description` in the content shape and `seoTitle`/`seoDescription` here.
     *
     * @template TValue
     *
     * @param  array<string, TValue>  $byColumn
     * @return array<string, TValue>
     */
    private static function onFormFields(array $byColumn): array
    {
        $fields = ['seo_title' => 'seoTitle', 'seo_description' => 'seoDescription'];
        $out = [];
        foreach ($byColumn as $key => $value) {
            $column = explode('.', $key, 2)[0];
            $out[($fields[$column] ?? $column).substr($key, strlen($column))] = $value;
        }

        return $out;
    }

    /**
     * A blank link is made from the title (any writing system) and made free for this language: no
     * other page's link and no other route (a category, a product) may already hold the public path it would get, and a
     * flat page is never given `home`, which publishing turns into the site's root. A link the
     * person typed is never touched. A title with
     * nothing usable leaves it blank, so validation asks for the link. Returns whether it filled one.
     */
    private function fillBlankSlug(): bool
    {
        if (trim($this->slug) !== '') {
            return false;
        }

        $ownId = $this->ulid !== null ? $this->resolveOrFail($this->ulid)->id : null;
        $prefix = $this->publicPathPrefix();

        $this->slug = Slugger::fromTitle(
            $this->title,
            $this->locale,
            fn (string $base): array => [
                ...Slugger::takenAmong(
                    EntryTranslation::query()
                        ->where('locale', $this->locale)
                        ->when($ownId !== null, fn ($q) => $q->where('entry_id', '!=', $ownId)),
                    'slug',
                    $base,
                ),
                ...Slugger::takenAmong(
                    SiteRoute::query()
                        ->where('locale', $this->locale)
                        ->when($ownId !== null, fn ($q) => $q->where(
                            fn ($own) => $own->whereNull('entry_id')->orWhere('entry_id', '!=', $ownId),
                        )),
                    'path',
                    $base,
                    $prefix,
                ),
                ...($prefix === '/' ? [PathBuilder::HOME_SLUG] : []),
            ],
        );

        return $this->slug !== '';
    }

    /**
     * The part of the public path that comes before the slug, composed by PathBuilder for this
     * entry and its picked category exactly as publishing will ('/' for a flat page). The caller may
     * hand in the entry and its picked category when it already holds them.
     */
    private function publicPathPrefix(?Entry $entry = null, ?Taxonomy $category = null): string
    {
        $entry ??= $this->ulid !== null ? $this->resolveOrFail($this->ulid) : new Entry(['type' => $this->type]);

        if ($this->type === 'post') {
            $category ??= $this->categoryId !== null
                ? Taxonomy::query()->with('translations')->find($this->categoryId)
                : null;
            $categories = new EloquentCollection;
            if ($category instanceof Taxonomy) {
                $category->setRelation('pivot', (new Pivot)->forceFill(['position' => 0]));
                $categories->push($category);
            }
            $entry->setRelation('taxonomies', $categories);
        }

        $path = app(PathBuilder::class)->forEntry($entry, $this->locale, 'x');

        return str_ends_with($path, 'x') ? substr($path, 0, -1) : '/';
    }

    /**
     * Save the form. `$action` is the button that asked (save · publish · transition, with the
     * transition's key): when someone else saved this entry since the form was loaded, nothing is
     * written, the question opens, and its «Giữ bản của tôi» runs that same action again. Returns
     * null then. A save refused by any of its parts stores nothing (savedWhole), and so does one that met another
     * write on the way (a lock conflict): the person is told to try again, a save by itself just runs again later.
     * An entry that went to the Trash or was deleted meanwhile is said to be gone; what is typed stays in the form.
     *
     * @throws ValidationException
     */
    private function persist(string $action = 'save', ?string $transition = null): ?Entry
    {
        try {
            return $this->savingLegal(fn (): ?Entry => $this->savedWhole(fn (): ?Entry => $this->persistForm($action, $transition)), $action === 'autosave');
        } catch (ModelNotFoundException) {
            $this->saveFailed = true;
            $this->staleRow();

            return null;
        } catch (Throwable $e) {
            throw ValidationException::withMessages(['workflow' => $this->conflict($e)]);
        }
    }

    /**
     * Runs $save in one savepoint of the request's transaction, which commits even when the answer is a form
     * error: refused half way, by whichever part, nothing of it is stored (a new entry is not made, a page not
     * moved), and the form is as it was once checked, its entry and status included.
     *
     * @param  Closure(): ?Entry  $save
     */
    private function savedWhole(Closure $save): ?Entry
    {
        try {
            return DB::transaction($save);
        } catch (Throwable $refused) {
            if ($this->formChecked !== null) {
                foreach ($this->formChecked as $name => $value) {
                    $this->{$name} = $value;
                }
                $this->choicesMemo = null;
                $this->changeMemo = false;
                $this->saveFailed = true;
            }

            throw $refused;
        } finally {
            $this->formChecked = null;
        }
    }

    /** persist() itself: validate, check what is stored now under the entry's lock, write, take the saved values. */
    private function persistForm(string $action, ?string $transition): ?Entry
    {
        // No control character is stored (PostgreSQL refuses a NUL); Google shows its two fields on
        // one line, so a line break or an invisible direction mark never reaches the head either.
        $this->title = PlainText::line($this->title);
        $this->slug = PlainText::line($this->slug);
        $this->excerpt = PlainText::lines($this->excerpt);
        $this->seoTitle = SeoFields::singleLine($this->seoTitle);
        $this->seoDescription = SeoFields::singleLine($this->seoDescription);
        $this->coverAlt = PlainText::label($this->coverAlt);
        $this->focusKeyword = PlainText::label($this->focusKeyword);
        /** @var list<array<string, mixed>> $cleaned only text and the keys of lists change */
        $cleaned = BlockLists::blocks(PlainText::linesIn($this->blocks));
        $this->blocks = $cleaned;

        $filled = $this->fillBlankSlug();
        $proseBody = null;
        $layoutBody = null;
        try {
            // A written body is checked as the block it is stored in (ValidPageJson: an html prop's size).
            if ($this->prose) {
                $proseBody = $this->proseBlocks();
                $this->blocks = $proseBody;
            } else {
                // the band's buttons go onto the slides first, so what is checked is what is stored
                /** @var list<array<string, mixed>> $moved only a slider's props change */
                $moved = SlideButtons::moveAll($this->blocks)['blocks'];
                $this->blocks = $moved;
                $layoutBody = $this->layoutForStorage();
            }
            // «Đăng» puts a scheduled entry up now: its end time is judged against now, not the old schedule
            $this->goingLive = $action === 'publish';
            try {
                $this->validate();
            } finally {
                $this->goingLive = false;
            }
        } catch (ValidationException $e) {
            // A link made for a save that failed must not stay behind: it would pin the old title.
            if ($filled) {
                $this->slug = '';
            }
            $this->saveFailed = true;

            throw $e;
        } finally {
            // The stored form names pictures by id: it never stays in the browser's copy of the form.
            if ($this->prose) {
                $this->blocks = [];
            }
        }
        // what the form goes back to when a later part refuses the save; a link made for this save goes too
        /** @var array<string, mixed> $checked */
        $checked = $this->all();
        $this->formChecked = $filled ? ['slug' => ''] + $checked : $checked;
        $wasNew = $this->ulid === null;
        $current = null;
        $filing = $this->categoryIds;
        $orderRefused = false;

        $cover = null;
        $share = [];
        $this->coverStoredSame = true;
        if ($this->ulid === null) {
            $this->authorize('create', Entry::class);
            // Opening the editor needs only `create`; what is saved must lie inside the member's
            // category limits (a page has no category, so a limited member writes no page).
            $this->authorize('fileUnder', [Entry::class, $this->type, $this->type === 'post' ? $this->categoryId : null]);
            if ($this->type === 'post') {
                // a new post is filed under its own section only: the form may carry any id
                try {
                    $this->assertOwnSection($this->choices(), array_values(array_unique($this->categoryIds)), []);
                } catch (ValidationException $e) {
                    if ($filled) {
                        $this->slug = '';
                    }
                    $this->saveFailed = true;

                    throw $e;
                }
            }
            // a section the plan does not give takes no new post: refused before anything is written
            $closed = $this->type === 'post' ? app(SectionWrites::class)->filingRefusal(null, array_values(array_unique($this->categoryIds))) : null;
            if ($closed !== null) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->saveFailed = true;

                throw ValidationException::withMessages(['workflow' => $closed]);
            }
            // the plan's cap on pages and posts (the free trial's) and on pages: its lock first, held to the request's end
            $full = app(EntryCap::class)->refusal($this->type, $this->kindChanged() && ! $this->sharedLocked() ? $this->kindPicked() : null);
            if ($full !== null) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->saveFailed = true;

                throw ValidationException::withMessages(['workflow' => $full]);
            }
            // the picture first: one gone from the library since the pick makes no entry
            $cover = $this->coverToStore(null, [], true);
            $share = $cover !== null ? $this->shareToStore() : null;
            if ($cover === null || $share === null) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->saveFailed = true;

                return null;
            }
            $fields = [
                'type' => $this->type,
                'status' => 'draft',
                'author_id' => $this->user()->id,
                'meta' => [], // a fresh instance's meta is null until set; [] keeps the merge below array-typed
            ];
            $entry = $this->type === 'page'
                ? $this->createInTree($fields)
                : Entry::query()->create($fields);
            if (! $entry instanceof Entry) {
                if ($filled) {
                    $this->slug = '';
                }

                return null;
            }
            $this->ulid = $entry->ulid;
            $this->status = $entry->status;
            // a place typed in «Thứ tự»: the new page goes there now; a refusal is said, and the page is
            // still made, at the end of the list, the typed place kept unsaved (keepRefusedPageOrder below)
            $orderRefused = $this->type === 'page' && ! $this->applyPageOrder($entry, true);
        } else {
            $entry = $this->resolveOrFail($this->ulid);
            $this->authorize('update', $entry);
            // A new «Trang cha» moves the page in the site's page tree: that tree's lock comes before any
            // row lock, as every writer of the tree takes it (MovePage), so the two can never wait on each other.
            $reparent = $this->reparenting();
            if ($reparent || $this->reordering()) {
                PageRules::lock(app(CurrentSite::class)->id());
                $this->lockMoveRows($entry);
            }
            // The entry row first, as every entry action takes it, before the translation is
            // written: a save that changes no shared field writes nothing to the entry row, and a
            // check of the search words running meanwhile must wait for it.
            // The locked row's values replace the ones read before the wait (a publish or a meta change
            // committed meanwhile is kept, not written over), without a second read.
            $locked = Entry::withTrashed()->whereKey($entry->id)->lockForUpdate()->firstOrFail();
            $entry->setRawAttributes($locked->getAttributes(), true);
            if ($this->type === 'post') {
                $this->askSectionsAgain($entry);
            }

            // A post approved for later goes live as it was approved, and a scheduled one is written only by a
            // member who may publish it (SaveEntryDraft::scheduleLock): nothing until «Hủy hẹn giờ».
            $lock = app(SaveEntryDraft::class)->scheduleLock($entry, $this->user());
            if ($lock !== null) {
                if ($filled) {
                    $this->slug = '';
                }
                if ($this->status !== $entry->status) {
                    $this->takeStatus($entry);   // scheduled since the form was opened: the band and the bar say so
                }
                $this->addError('workflow', __('entries.err_'.$lock));

                return null;
            }

            // a post in a section the plan does not give is only read, and none goes into one: before anything is written
            $closed = $this->type === 'post' ? app(SectionWrites::class)->savingRefusal($entry, array_values(array_unique($this->categoryIds))) : null;
            if ($closed !== null) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->saveFailed = true;

                throw ValidationException::withMessages(['workflow' => $closed]);
            }

            // Live content whose edits this member makes into its pending change, judged now, under the lock
            // (SaveEntryDraft::holdsBack). The change this form read must still be the change: another
            // save, a move or its application came first otherwise, and nothing is written.
            $this->changeMemo = false;
            $held = app(SaveEntryDraft::class)->holdsBack($entry, $this->user());
            if ($held && $this->pendingChange($entry)?->version() !== $this->changeSeen) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->changeRefused('change_stale');

                return null;
            }

            // a legal text made an ordinary page is one more page of the website's own: refused before anything is
            // written (a change held back is asked when it is applied, EntryDraftApplier)
            $full = ! $held && ! $this->sharedLocked() && $this->kindChanged() ? app(PageCap::class)->refusalOfKind($entry, $this->kindPicked()) : null;
            if ($full !== null) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->saveFailed = true;

                throw ValidationException::withMessages(['workflow' => $full]);
            }

            // Ask before writing over someone else's save. Every writer of these values takes the
            // entry's row first, so what is read now stays as it is until this save commits. The
            // stored values decide, never a timestamp: a status change, a category moved or
            // renamed, a cover's content mark or a view count changes none of them.
            $stored = $this->storedNow($entry);
            // a form opened before «Từ khóa muốn lên top» existed holds no words for it: it leaves the stored ones as they are
            if ($this->storedPrint !== [] && ! array_key_exists('focus_keyword', $this->storedPrint)) {
                $this->focusKeyword = (string) $stored['translation']?->focus_keyword;
            }
            [$this->storedPrint, $this->overwrite] = $this->printsToCompare($stored['print']);
            if ($this->wouldReplaceAnother($stored['print'])) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->askBeforeOverwrite($entry, $stored, $action, $transition);

                return null;
            }
            // a cover this form left alone keeps what is stored, unless another save changed it and this one is kept over it
            $this->coverStoredSame = ($stored['print']['cover'] ?? null) === ($this->storedPrint['cover'] ?? null);
            // the share picture before anything is written: one gone from the library since the pick writes nothing
            $share = $this->shareToStore(($stored['print']['share'] ?? null) === ($this->storedPrint['share'] ?? null));
            if ($share === null) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->saveFailed = true;

                return null;
            }
            $this->shareWrite = $share;
            if ($held) {
                $this->refuseHeldLegal($action === 'autosave');

                return $this->persistHeld($entry, $stored['translation'], $proseBody ?? $layoutBody, $reparent, $filled);
            }
            // the page's link is part of the address the scheduled pages under it go live at: another link, or
            // the first one in this language, waits for a member they are not locked for (ScheduledSubPages)
            $below = $this->type === 'page' ? app(ScheduledSubPages::class)->heldBy($entry, $this->user(), [$this->locale => $this->slug]) : null;
            if ($below !== null) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->saveFailed = true;
                $this->addError('slug', $below);

                return null;
            }
            // not held back: no change is open (one put on the website in another tab is gone from the bar too)
            $this->changeSeen = null;
            // live content written straight onto the website: an error of «Kiểm tra trước khi đăng» refuses
            // it before anything is written, the form kept as typed (owner 01/12: «Cập nhật» is publishing)
            // (this language goes live with the save, in the page's status; another one still a draft is
            // not shown to visitors and is not judged)
            try {
                PublishBlockedException::guardLive($entry, $this->locale, $proseBody ?? $layoutBody);
            } catch (PublishBlockedException $blocked) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->saveFailed = true;
                $this->blocked($blocked);

                return null;
            }
            // the picture before anything is written (the page's move below included): one gone from the
            // library since the pick writes nothing
            $cover = $this->coverToStore($entry->cover_media_id, Cast::arr($entry->meta), $this->coverStoredSame);
            if ($cover === null) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->saveFailed = true;

                return null;
            }
            // «Thông tin tuyển dụng» as this save writes it, onto the card stored now, before anything is written
            try {
                $this->jobWritten(Cast::arr($cover[1]));
            } catch (ValidationException $e) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->saveFailed = true;

                throw $e;
            }
            // the move before anything is written, in one MovePage call (a new «Trang cha» at the place typed
            // in «Thứ tự», or the typed place alone): a refused one leaves the page as it was and the form as typed
            $placed = $reparent ? $this->moveToParent($entry, $this->typedPageIndex()) : ($this->type !== 'page' || $this->applyPageOrder($entry, false));
            if (! $placed) {
                if ($filled) {
                    $this->slug = '';
                }

                return null;
            }
            // where the post is filed, held against its stored categories under the row lock
            try {
                $filing = $this->filedUnder($entry);
            } catch (ValidationException $e) {
                if ($filled) {
                    $this->slug = '';
                }
                $this->saveFailed = true;

                throw $e;
            }
            $current = $stored['translation'] ?? $entry->translations()->make(['locale' => $this->locale]);
        }
        $this->overwrite = null;
        $this->stale = null;

        [$translation, $categoriesChanged] = $this->writeWithLegal($entry, $wasNew, $action === 'autosave', fn (): array => $this->writeForm($entry, $current, $cover, $share, $filing, $proseBody ?? $layoutBody));

        $this->saveFailed = false;
        $this->converted = false;
        // saved by the member: the link no longer follows the title
        $this->slugFresh = false;
        // The browser forgets the copy it kept of this text on the device: it is stored now.
        $this->dispatch('admin-editor-saved');
        $this->savedAt = self::iso(CarbonImmutable::now());
        $this->loadedAt = $this->savedAt;
        // What this save stored is what the next one compares against (the written model holds it).
        // The main category just written is the form's own value, so it needs no second read; nor does the share
        // picture: the one written (the other versions dropped theirs), else the one stored before, under the lock.
        $shareStored = array_key_exists('og_image_id', $share) ? $share['og_image_id'] : ($stored['share'] ?? null);
        $this->storedPrint = self::printOf($translation, $this->coverPrint($entry->cover_media_id, $entry->meta), $entry->meta, $this->type === 'post' ? $this->categoryIds : [], $entry->template_override, $entry->page_kind, $shareStored);
        $this->storedMark = EntryMark::now($entry);
        $this->coverTouched = false;
        $this->shareTouched = false;
        $this->jobSaved($entry->meta);
        $this->mayPublish = $this->user()->can('publish', $entry);
        if ($wasNew || $categoriesChanged) {
            $this->frameRights($entry);
        }
        $this->kindSaved();
        $this->frameSaved();
        $this->saved = $this->tracked();
        $this->countLegalWaiting();
        // saved from the editor: a version AI made is no longer «AI vừa dịch — chưa kiểm»
        EntryAiTranslation::forget($entry->ulid, $this->locale);
        // what this save stored moves this language's state on the bar, and the others' when it is the source
        $this->readLangBar($entry, $translation);
        // the save stores the text; «Hẹn giờ đăng» is moved after it (save → moveSchedule), so until then it is still unsaved
        $this->saved['scheduleAt'] = $this->scheduleLoaded;
        // and so is «Gỡ khỏi website lúc»: ChangeEntryExpiry writes it after the save (applyExpiry)
        $this->saved['expiresAt'] = $this->expiresLoaded;
        // so is a status picked: only the move after the save takes it (an autosave never does), so it still counts
        $this->saved['statusTo'] = '';
        if ($orderRefused) {
            $this->keepRefusedPageOrder($entry);
        }

        if ($wasNew) {
            $this->tieAiDraft($entry);
            // The address becomes this entry's edit address, so a reload (or reopening it from the
            // browser's history) keeps editing this entry instead of starting a second one. The
            // form stays as it is: no new page, the focus and the scroll where they were.
            $this->js('history.replaceState(history.state, "", '.json_encode($this->editUrl($entry)).')');
            $this->markList();
        }

        return $entry;
    }

    /**
     * The save's writes once everything was checked: the entry's row, this language's version, the post's
     * categories and tags, and the version kept of live content. Returns the version written, and whether
     * the categories changed.
     *
     * @param  array{0: int|null, 1: array<string, mixed>}  $cover  the picture and the meta to store (coverToStore)
     * @param  array<string, mixed>  $share  the share picture to store (shareToStore)
     * @param  list<int>  $filing  the categories to file under, the main one first
     * @param  list<array<string, mixed>>  $body  the blocks to store
     * @return array{0: EntryTranslation, 1: bool}
     */
    private function writeForm(Entry $entry, ?EntryTranslation $current, array $cover, array $share, array $filing, array $body): array
    {
        $categoriesChanged = false;
        // Featured/OG image: the picked picture's row in cover_media_id (the storefront resolves it to
        // an absolute og:image + card thumbnail), meta.image_url dropped in the same save (coverToStore). Any other meta key survives.
        $coverBefore = [$entry->cover_media_id, $entry->meta];
        [$coverId, $meta] = $cover;
        $entry->cover_media_id = $coverId;
        // «Thuộc tính bài»: every language's, so set in the website's default language only
        if ($this->type === 'post' && ! $this->sharedLocked() && $this->postPropsRead) {
            $meta = DisplayDate::into($meta, $this->displayDate);
            $entry->template_override = $this->formTemplate($entry->template_override);
        }
        // «Loại trang»: every language's, so set in the website's default language only; the page's own
        // layout follows it, so code that still reads template_override draws the same page
        if ($this->type === 'page' && ! $this->sharedLocked() && $this->kindChanged()) {
            $kind = $this->kindPicked();
            $entry->page_kind = $kind;
            $entry->template_override = PageKind::templateOf($kind);
        }
        // «Khung trang»: every language's too, in the meta, every other key left as it is
        $meta = $this->frameInto(Cast::arr($meta));
        // «Thông tin tuyển dụng»: this language's words, every language's boxes and deadline
        /** @var array<string, mixed> $meta */
        $meta = $this->jobMeta(Cast::arr($meta));
        $entry->meta = $meta;
        $sharedChanged = $entry->isDirty(['meta', 'template_override', 'cover_media_id', 'page_kind']);
        $coverChanged = ! EntryCover::same($coverBefore[0], $coverBefore[1], $coverId, $meta);
        $hasCover = $coverId !== null || EntryCover::metaValue($meta) !== '';
        $entry->save();

        $translation = $current ?? $entry->translations()->firstOrNew(['locale' => $this->locale]);
        // This language's body was older plain-text blocks, now written as one formatted-text block:
        // the old body is kept as a revision first, so the history can bring it back.
        if ($this->converted && $translation->exists) {
            app(RecordEntryRevision::class)->forLocale($entry, $translation, RevisionKind::Baseline, $this->user());
        }
        $translation->fill([
            'title' => $this->title,
            'slug' => $this->slug,
            'body' => ['blocks' => $body],
            'excerpt' => $this->excerpt !== '' ? $this->excerpt : null,
            'seo_title' => $this->seoTitle !== '' ? $this->seoTitle : null,
            'seo_description' => $this->seoDescription !== '' ? $this->seoDescription : null,
            'cover_alt' => $hasCover && $this->coverAlt !== '' ? $this->coverAlt : null,
            'focus_keyword' => $this->focusKeyword !== '' ? $this->focusKeyword : null,
        ] + $share);
        TranslationStatus::ofEditorSave($entry, $translation);
        $translation->save();
        // the share picture set or removed (only the default language writes it): the other versions drop their own
        $shareDropped = array_key_exists('og_image_id', $share) && EntryShareImage::clearOthers($entry, $this->locale);
        if ($coverChanged) {
            // the picture is every language's: the other languages' words described the one it replaced
            EntryCoverWords::clearOthers($entry, $this->locale);
        }

        // Materialize block image usage into mediables so it surfaces in "where is this media used".
        app(EntryBlockMediaReconciler::class)->reconcile($entry);

        if ($this->type === 'post') {
            $before = $this->saved['categoryIds'] ?? '';
            // the card shows what was stored: a category dropped above leaves it, one kept outside the
            // member's limits stays in it
            $this->categoryIds = app(EntryCategoryWriter::class)->assign($entry, $filing, $this->user());
            $this->categoryId = $this->categoryIds[0] ?? null;
            if ($before !== json_encode($this->categoryIds)) {
                $categoriesChanged = true;
                $this->choicesMemo = null;
                // a main category in another section moves the post there: its list and crumb follow
                $this->placeInList($this->sectionOf($this->categoryId !== null ? Taxonomy::query()->find($this->categoryId) : null));
                // filed under a section now, the post is no longer under a category no section is built on
                if ($this->looseHome && $this->categoryId !== null && is_string($this->sectionKeyOf($this->choices(), $this->categoryId))) {
                    $this->looseHome = false;
                }
            }
            // «Thẻ»: only what this form added or took out since it read the tags, filed onto the tags stored
            // now; the card then shows them as stored (one another save added among them)
            $this->fileTags($entry);
        }

        // A save on live content is what visitors now see: keep that version (skipped when unchanged).
        // A changed cover is shared by every language's page, so then every language is recorded.
        if ($entry->status === 'published') {
            $revisions = app(RecordEntryRevision::class);
            if ($sharedChanged || $shareDropped) {
                $revisions->forAllLocales($entry, RevisionKind::Edit, $this->user());
            } else {
                $revisions->forLocale($entry, $translation, RevisionKind::Edit, $this->user());
            }
        }

        return [$translation, $categoriesChanged];
    }

    /**
     * The save of a live entry whose edits are held back (see persist()): into its pending change,
     * nothing written to what visitors see. A new «Trang cha» is not something a change holds: it is
     * refused, as is a change of the other categories (a change holds the main one only).
     *
     * @param  list<array<string, mixed>>  $blocks  the body as it is stored
     *
     * @throws ValidationException
     */
    private function persistHeld(Entry $entry, ?EntryTranslation $live, array $blocks, bool $reparent, bool $filled): ?Entry
    {
        $refused = function () use ($filled): null {
            if ($filled) {
                $this->slug = '';
            }

            return null;
        };
        if ($reparent) {
            $this->addError('parentUlid', Cast::string(__('entries.ed.change_parent')));

            return $refused();
        }
        // its place among the pages beside it is the tree's, as the Trang list moves it: never held in the
        // change. Moved before the change is written and before the saved values are taken (resetSave), so
        // the field shows the place the page took. The move, the filing and the change are one transaction:
        // a change refused after the move (a link taken…) takes the move and its audit row back with it,
        // and the form shows the place as it was, the typed one still unsaved.
        $db = $entry->getConnection();
        $order = [$this->pageOrder, $this->pageOrderLoaded];
        $place = $entry->getAttributes();
        $undo = function () use ($db, $entry, $order, $place): void {
            $db->rollBack();
            [$this->pageOrder, $this->pageOrderLoaded] = $order;
            $entry->setRawAttributes($place, true);
        };
        $db->beginTransaction();
        try {
            $through = $this->type !== 'page' || $this->applyPageOrder($entry, false);
            $through = $through && $this->saveIntoChange($entry, $live, $blocks, $this->filedUnder($entry));
        } catch (Throwable $e) {
            $undo();
            if ($e instanceof ValidationException) {
                $refused();
                $this->saveFailed = true;
            }

            throw $e;
        }
        if (! $through) {
            $undo();
            $this->saveFailed = true;

            return $refused();
        }
        $db->commit();

        $this->overwrite = null;
        $this->stale = null;
        $this->saveFailed = false;
        $this->converted = false;
        $this->slugFresh = false;
        if ($this->heldSave === 'saved') {
            // the change holds the text now: the copy this device kept of it goes
            $this->dispatch('admin-editor-saved');
            $this->savedAt = self::iso(CarbonImmutable::now());
            $this->loadedAt = $this->savedAt;
            $held = $this->changeMemo instanceof EntryDraft ? ($this->changeMemo->content['shared']['meta'] ?? null) : null;
            $this->jobSaved(is_array($held) ? $held : null);
            EntryAiTranslation::forget($entry->ulid, $this->locale);
        }
        $this->kindSaved();
        $this->frameSaved();
        $this->resetSave();

        return $entry;
    }

    /**
     * «Hẹn giờ đăng» as the form opens: the time a scheduled entry goes live, in the website's clock; one
     * scheduled with no time yet starts on tomorrow 08:00 of that clock, as the list's «Hẹn giờ đăng» does.
     */
    private function loadSchedule(Entry $entry): void
    {
        if ($entry->status !== EntryStatus::Scheduled->value) {
            return;
        }
        $siteTime = app(SiteTime::class);
        $this->scheduleLoaded = $siteTime->forDisplay($entry->published_at)?->format('Y-m-d\TH:i') ?? '';
        $this->scheduleAt = $this->scheduleLoaded !== '' ? $this->scheduleLoaded : ScheduleInput::tomorrowEight();
    }

    /**
     * The time can be changed here: an entry scheduled, or with «Hẹn giờ đăng» picked for the next save, by a
     * member who may publish it, that no approval workflow governs (scheduling governed content is refused,
     * TransitionEntryStatus).
     */
    private function schedulable(): bool
    {
        return $this->effectiveStatus() === EntryStatus::Scheduled->value && $this->mayPublish
            && $this->governingWorkflow() === null;
    }

    /** The status the next save leaves the entry in: the one picked in «Khi lưu, bài sẽ là», else the saved one (a new entry: a draft). */
    private function effectiveStatus(): string
    {
        return $this->statusTo !== '' ? $this->statusTo : ($this->status ?? EntryStatus::Draft->value);
    }

    /**
     * Why the time in the field cannot be kept (the list's two sentences), or null: an empty field always,
     * a time changed from the one the entry was scheduled for when it is not after now (ScheduleInput, the
     * list's own sentences).
     */
    private function scheduleError(): ?string
    {
        if (trim($this->scheduleAt) === '') {
            return Cast::string(__('entries.sched_err_empty'));
        }

        return $this->scheduleAt === $this->scheduleLoaded ? null : ScheduleInput::error($this->scheduleAt);
    }

    /** Before a save: a time that cannot be kept stops it, says why under the field and puts the cursor there. */
    private function refuseSchedule(): bool
    {
        $this->resetErrorBag('scheduleAt');
        $why = $this->scheduleError();
        if ($why === null) {
            return false;
        }
        $this->addError('scheduleAt', $why);
        $this->js("document.getElementById('entry-sched-at')?.focus()");

        return true;
    }

    /**
     * Before a save: another time for a scheduled document of the library without its file stops it. Nothing of that save is stored, so a file taken off in this form can still be put
     * back; a file a colleague took off since is told by moveSchedule().
     */
    private function refuseTimeWithoutFile(): bool
    {
        if ($this->scheduleLoaded === '' || $this->scheduleAt === $this->scheduleLoaded || ! $this->libraryShown() // no stored time to keep: moveSchedule() answers
            || app(SectionWrites::class)->closed(DocumentLibrary::KEY) || $this->legalMissing() === []) { // closed by the plan: the save says so
            return false;
        }
        $this->authorizeEditing();
        $this->saveFailed = true;
        $this->addError('scheduleAt', $this->noFileWords(unsaved: true));
        $this->js("document.getElementById('entry-sched-at')?.focus()");

        return true;
    }

    /**
     * After the save: a changed time is set through TransitionEntryStatus (the publish right on the locked
     * row, a time after now). False, the reason under the field, when it refuses.
     */
    private function moveSchedule(Entry $entry): bool
    {
        if ($this->scheduleAt === $this->scheduleLoaded) {
            return true;
        }
        // its status changed since the form opened (published, a draft…): the time no longer applies, never re-scheduled
        // from here; the form takes the stored status, so the field and its unsaved count go
        if ($entry->status !== EntryStatus::Scheduled->value) {
            $this->status = $entry->status;
            $this->scheduleAt = $this->scheduleLoaded;
            $this->saved['scheduleAt'] = $this->scheduleLoaded;
            $this->dispatch('bs-toast', text: Cast::string(__('entries.ed.sched_gone', ['unit' => $this->unit()])), stay: true, close: Cast::string(__('admin.close')));

            return false;
        }
        $why = null;
        try {
            $when = ScheduleInput::parse($this->scheduleAt) ?? throw new SchedulePastException;
            app(TransitionEntryStatus::class)->handle($entry, EntryStatus::Scheduled, $this->user(), $when);
        } catch (SchedulePastException) {
            $why = Cast::string(__('entries.sched_err_past'));   // the time passed while the save waited
        } catch (WorkflowGovernedException) {
            $why = Cast::string(__('entries.workflow_governed'));
        } catch (HomePageLockedException|ExpiredContentException|PublishBlockedException $refused) {
            $why = $refused->getMessage();
        } catch (IncompleteLegalDocumentException) {
            // a library document without its file: the time it has stands, when it has one
            $why = $this->scheduleLoaded === '' ? Cast::string(__('document_library.no_file')) : $this->noFileWords();
        } catch (AuthorizationException $refused) {
            $why = SectionReadOnlyException::said($refused) ?? EntryRefusal::for($this->user(), $entry, 'status');
        } catch (Throwable $e) {
            $why = $this->conflict($e);
        }
        if ($why !== null) {
            $this->saved['scheduleAt'] = $this->scheduleLoaded;
            $this->addError('scheduleAt', $why);
            $this->js("document.getElementById('entry-sched-at')?.focus()");

            return false;
        }
        $this->scheduleLoaded = $this->scheduleAt;
        $this->saved['scheduleAt'] = $this->scheduleAt;

        return true;
    }

    /**
     * «Gỡ khỏi website lúc» (board 07, the «Đăng» card): none on the Home page (it takes no end time); read
     * only for a member who may not change the status, or in a language other than the website's own. The
     * sentence under it says what the time does, or that the entry came down at it.
     *
     * @return array{zone: string, hint: string, editable: bool}|null
     */
    private function expiryPanel(): ?array
    {
        if ($this->homePage) {
            return null;
        }
        $time = app(SiteTime::class);
        $at = ExpiryTime::parse($this->expiresAt, $time->zone());
        $shown = $at !== null ? $at->setTimezone($time->zone())->format('H:i d/m/Y') : '';
        $past = $at !== null && $at <= CarbonImmutable::now();
        $doc = $this->docNoun();
        $hint = match (true) {
            $at === null || ($past && $this->status !== EntryStatus::Archived->value) => __('entries.ed.exp_hint', ['doc' => $doc]),
            $past => __('entries.ed.exp_hint_done', ['doc' => $doc, 'time' => $shown]),
            default => __('entries.ed.exp_hint_at', ['doc' => $doc, 'time' => $shown]),
        };

        return [
            'zone' => Cast::string(__('entries.ed.exp_zone', ['zone' => app(SiteTime::class)->offsetLabel()])),
            'hint' => Cast::string($hint),
            'editable' => $this->expiryEditable(),
        ];
    }

    /** The «Ngày đăng» line of a post's «Đăng» card: the shown day when one is set, the real (or scheduled) day beside it. */
    private function pdLine(): string
    {
        $real = $this->publishedDay;
        $scheduled = $real === '' && $this->effectiveStatus() === EntryStatus::Scheduled->value
            ? (ScheduleInput::parse($this->scheduleAt) !== null ? substr($this->scheduleAt, 8, 2).'/'.substr($this->scheduleAt, 5, 2).'/'.substr($this->scheduleAt, 0, 4) : '')
            : '';
        $shown = DisplayDate::valid($this->displayDate) ? CarbonImmutable::createFromFormat('!Y-m-d', $this->displayDate)?->format('d/m/Y') ?? '' : '';
        $doc = $this->docNoun();

        return Cast::string(match (true) {
            $shown !== '' && ($real !== '' || $scheduled !== '') => __('entries.ed.pd_line_shown_real', ['doc' => $doc, 'shown' => $shown, 'real' => $real !== '' ? $real : $scheduled]),
            $shown !== '' => __('entries.ed.pd_line_shown', ['doc' => $doc, 'shown' => $shown]),
            $real !== '' => __('entries.ed.pd_line_real', ['real' => $real]),
            $scheduled !== '' => __('entries.ed.pd_line_sched', ['real' => $scheduled]),
            default => __('entries.ed.pd_line_none'),
        });
    }

    /**
     * The «Hẹn giờ đăng» field of the "Đăng" card, or null when the time cannot be changed here.
     *
     * @return array{zone: string, note: string}|null
     */
    private function schedulePanel(?Workflow $workflow): ?array
    {
        if ($this->effectiveStatus() !== EntryStatus::Scheduled->value || ! $this->mayPublish || $workflow !== null) {
            return null;
        }
        $zone = app(SiteTime::class)->offsetLabel();
        $at = preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/', $this->scheduleAt, $m) === 1
            ? $m[4].':'.$m[5].' '.$m[3].'/'.$m[2].'/'.$m[1]
            : Cast::string(__('entries.ed.sched_when_set'));

        return [
            'zone' => Cast::string(__('entries.ed.sched_zone', ['zone' => $zone])),
            'note' => Cast::string(__('entries.ed.sched_note', ['unit' => Str::ucfirst($this->unit()), 'time' => $at])),
        ];
    }

    /**
     * «Khi lưu, bài sẽ là» (board 07, the "Đăng" card; none where an approval workflow governs the entry, whose
     * steps replace it): the statuses this member may pick, in the board's order — «Bản nháp», «Gửi duyệt»
     * (only for a member who may not publish), «Hẹn giờ đăng», «Công khai», and «Gỡ khỏi website» while the
     * entry is live. A status they may not reach stays, locked, with the reason; so does every other status
     * of the live Home page, and every status in a language other than the website's own (it is shared).
     *
     * @return list<array{key: string, short: string, sub: string, why: string}>|null
     */
    private function statusOptions(?string $closed = null): ?array
    {
        if ($this->governingWorkflow() !== null) {
            return null;
        }
        $user = $this->user();
        $saved = $this->status ?? EntryStatus::Draft->value;
        $publish = $this->mayPublish;
        // Without the publish right only a draft moves (PublishEntry sends a draft for review; every other move
        // needs the publish right on the row, TransitionEntryStatus): from any other status both stay locked.
        $stuck = ! $publish && $saved !== EntryStatus::Draft->value ? Cast::string(__('entries.ed.st_why_move')) : '';
        $options = [['key' => EntryStatus::Draft->value, 'sub' => Cast::string(__('entries.ed.st_draft_sub')), 'why' => $stuck]];
        if (! $publish) {
            $options[] = ['key' => EntryStatus::Pending->value, 'sub' => '', 'why' => $user->can('entries.submit') ? $stuck : Cast::string(__('entries.ed.st_why_submit'))];
        }
        $options[] = ['key' => EntryStatus::Scheduled->value, 'sub' => '', 'why' => $publish ? '' : Cast::string(__('entries.ed.st_why_schedule'))];
        $options[] = ['key' => EntryStatus::Published->value, 'sub' => '', 'why' => $publish ? '' : Cast::string(__('entries.ed.st_why_publish'))];
        if ($saved === EntryStatus::Published->value) {
            $options[] = ['key' => EntryStatus::Archived->value, 'sub' => Cast::string(__('entries.status_menu_archived_hint')), 'why' => $publish ? '' : Cast::string(__('entries.ed.st_why_archive'))];
        }
        $homeLive = $this->homePage && $saved === EntryStatus::Published->value;
        $shared = $this->locale !== app(SiteLocale::class)->default()
            ? Cast::string(__('entries.ed.shared_guard', ['lang' => Locales::label(app(SiteLocale::class)->default())]))
            : null;

        // in a section the plan does not give, only leaving the website is offered; the strip above says why
        $strip = $closed !== null ? Cast::string(__('entries.err_plan_section_read_only', ['section' => $closed])) : null;

        return array_map(function (array $option) use ($saved, $homeLive, $shared, $strip): array {
            $why = $option['key'] === $saved ? '' : $option['why'];
            if ($option['key'] !== $saved && $homeLive) {
                $why = Cast::string(__('entries.home_trash_why'));
            }
            if ($shared !== null && $option['key'] !== $saved) {
                $why = $shared;
            }
            if ($strip !== null && ! in_array($option['key'], [$saved, EntryStatus::Archived->value], true)) {
                return ['key' => $option['key'], 'short' => Cast::string(__('entries.ed.st_'.$option['key'])), 'sub' => '', 'why' => $strip];
            }

            return ['key' => $option['key'], 'short' => Cast::string(__('entries.ed.st_'.$option['key'])), 'sub' => $why !== '' ? $why : $option['sub'], 'why' => $why];
        }, $options);
    }

    /**
     * The words for a status on the chooser's button: its option's, or (a status with no option for this member,
     * such as a publisher's entry waiting for review, or one left in a retired status) the status pill's.
     *
     * @param  list<array{key: string, short: string, sub: string, why: string}>  $options
     */
    private function statusShort(string $status, array $options): string
    {
        foreach ($options as $option) {
            if ($option['key'] === $status) {
                return $option['short'];
            }
        }
        $key = 'entries.ed.pill_'.$status;

        return Lang::has($key) ? Cast::string(__($key)) : $status;
    }

    /** The status picked for the next save when it can still be taken (offered, unlocked, not the saved one); otherwise null, the pick dropped. */
    private function statusChoice(): ?string
    {
        if ($this->statusTo === '' || $this->statusTo === ($this->status ?? EntryStatus::Draft->value)) {
            $this->statusTo = '';

            return null;
        }
        foreach ($this->statusOptions() ?? [] as $option) {
            if ($option['key'] === $this->statusTo && $option['why'] === '') {
                return $option['key'];
            }
        }
        $this->statusTo = '';

        return null;
    }

    /**
     * After the save: the entry moved to the picked status through TransitionEntryStatus (the publish right on
     * the locked row; a time after now; never the live Home page). False, the reason said, when it refuses: the
     * text is saved, the status kept, the pick left for another try.
     */
    private function moveStatus(Entry $entry, string $to): bool
    {
        $transition = app(TransitionEntryStatus::class);
        $field = 'statusTo';
        $why = null;
        try {
            if ($to === EntryStatus::Scheduled->value) {
                $field = 'scheduleAt';
                $transition->handle($entry, EntryStatus::Scheduled, $this->user(), ScheduleInput::parse($this->scheduleAt) ?? throw new SchedulePastException);
            } elseif ($to === EntryStatus::Draft->value) {
                // a schedule taken back drops its time too; anything else (moved meanwhile) is taken to a draft
                if ($entry->status !== EntryStatus::Scheduled->value || ! $transition->unschedule($entry, $this->user())) {
                    $transition->handle($entry, EntryStatus::Draft, $this->user());
                }
            } else {
                $transition->handle($entry, EntryStatus::Archived, $this->user());
            }
        } catch (SchedulePastException) {
            $why = Cast::string(__('entries.sched_err_past'));   // the time passed while the save waited
        } catch (WorkflowGovernedException) {
            $why = Cast::string(__('entries.workflow_governed'));
        } catch (HomePageLockedException|ExpiredContentException|PublishBlockedException $refused) {
            $why = $refused->getMessage();
        } catch (IncompleteLegalDocumentException) {
            $why = $this->noFileWords();   // a time for a library document without its file: as «Đăng» says it
        } catch (EntryDraftRejectedException $refused) {
            $why = $refused->userMessage();   // a schedule while a pending change is open
        } catch (AuthorizationException $refused) {
            $why = SectionReadOnlyException::said($refused) ?? EntryRefusal::for($this->user(), $entry, 'status');
        } catch (ModelNotFoundException) {
            $this->staleRow();

            return false;
        } catch (Throwable $e) {
            $why = $this->conflict($e);
        }
        if ($why !== null) {
            $this->addError($field, $why);
            if ($field === 'scheduleAt') {
                $this->js("document.getElementById('entry-sched-at')?.focus()");
            } else {
                $this->dispatch('bs-toast', text: $why, stay: true, close: Cast::string(__('admin.close')));
            }

            return false;
        }
        $entry->refresh();
        $this->takeStatus($entry);
        $this->folded = $this->changeFolded($entry);

        return true;
    }

    /** The form takes the stored status: no pick left, the live address, and «Hẹn giờ đăng» as stored (none unless scheduled). */
    private function takeStatus(Entry $entry): void
    {
        $this->status = $entry->status;
        $this->liveAddress = $this->routedAddress($entry->id);
        $this->scheduleAt = '';
        $this->scheduleLoaded = '';
        $this->loadSchedule($entry);
        $this->saved['scheduleAt'] = $this->scheduleLoaded;
        $this->statusTo = '';
        $this->saved['statusTo'] = '';
    }

    /** After «Đăng» / «Gửi duyệt»: the pick is used up, and «Hẹn giờ đăng» goes unless the entry is still scheduled. */
    private function forgetChoice(): void
    {
        $this->statusTo = '';
        $this->saved['statusTo'] = '';
        if ($this->status !== EntryStatus::Scheduled->value) {
            $this->scheduleAt = '';
            $this->scheduleLoaded = '';
            $this->saved['scheduleAt'] = '';
        }
    }

    /** How many of the fields a save writes differ from the saved entry (the status pick and its time are not text). */
    private function textChanges(): int
    {
        $count = $this->blocksHash() !== ($this->saved['blocks'] ?? '') ? 1 : 0;
        foreach ($this->tracked() as $field => $value) {
            if (! in_array($field, ['blocks', 'scheduleAt', 'statusTo'], true) && ($this->saved[$field] ?? '') !== $value) {
                $count++;
            }
        }

        return $count;
    }

    /** A new entry becomes a draft by itself only once its title, short description or body holds text (board 07). */
    private function worthKeeping(): bool
    {
        if (trim($this->title) !== '' || trim($this->excerpt) !== '') {
            return true;
        }
        if ($this->prose) {
            return trim(html_entity_decode(strip_tags($this->bodyHtml), ENT_QUOTES | ENT_HTML5)) !== '';
        }

        return $this->blocks !== [];
    }

    /**
     * Who can see the open version now: the saved status's meaning, unless the entry is live and this
     * version is not published, or its language is not open to visitors (as statusPill() tells them apart).
     *
     * @param  array<string, string>  $icons
     * @return array{icon: string, text: string}
     */
    private function visibility(string $saved, array $icons): array
    {
        $key = match (true) {
            $saved !== EntryStatus::Published->value => isset($icons[$saved]) ? $saved : 'draft',
            $this->openVersionUnpublished() => 'version_off',
            ! $this->openLanguagePublic() => 'lang_closed',
            default => $saved,
        };

        return ['icon' => $icons[$key] ?? 'ri-draft', 'text' => Cast::string(__('entries.ed.vis_'.$key))];
    }

    /**
     * The "Đăng" card's «Khi lưu, bài sẽ là», or null where it is not drawn: the label, the options, the one
     * picked, and the line under it (the saved status's meaning, or «Chưa áp dụng…» while a pick waits).
     *
     * @return array{label: string, options: list<array{key: string, short: string, sub: string, why: string}>, current: string, currentShort: string, pending: string|null, vis: array{icon: string, text: string}, homeWhy: string|null}|null
     */
    private function statusPanel(?string $closed): ?array
    {
        $options = $this->statusOptions($closed);
        if ($options === null) {
            return null;
        }
        $saved = $this->status ?? EntryStatus::Draft->value;
        $current = $this->effectiveStatus();
        $icons = ['published' => 'ri-global', 'draft' => 'ri-draft', 'pending' => 'ri-inbox-unarchive', 'scheduled' => 'ri-time', 'archived' => 'ri-archive'];

        return [
            'label' => Cast::string(__($this->type === 'page' ? 'entries.ed.st_label_page' : 'entries.ed.st_label_post')),
            'options' => $options,
            'current' => $current,
            'currentShort' => $this->statusShort($current, $options),
            'pending' => $current !== $saved ? Cast::string(__('entries.ed.st_not_yet', ['status' => $this->statusShort($current, $options)])) : null,
            'vis' => $this->visibility($saved, $icons),
            'homeWhy' => $this->homePage && $saved === EntryStatus::Published->value ? Cast::string(__('entries.home_trash_why')) : null,
            // a read-only section has no save to carry the pick: leaving the website applies at once
            'now' => $closed,
        ];
    }

    /**
     * The band of a scheduled entry (board 07): when it goes live, and «Hủy hẹn giờ» with the question the list
     * asks first. Only for a member who may publish it, where no approval workflow governs it; under one, for
     * a post approved for later, to a member who could approve it again (it goes back to waiting at its stage).
     * On an entry locked for the member ($locked): when it goes live and why it cannot be edited, the button still
     * only for a member who may cancel; the others are told whom to ask.
     *
     * @return array{head: string, sub: string, ask: array{title: string, text: string, confirm: string, cancel: string}|null}|null
     */
    private function scheduleBand(?Workflow $workflow, ?Entry $entry, bool $locked): ?array
    {
        if ($this->ulid === null || $this->status !== EntryStatus::Scheduled->value) {
            return null;
        }
        if ($workflow === null) {
            $mayCancel = $this->mayPublish;
            $step = Cast::string(__('entries.status_draft'));
        } else {
            $later = app(ApproveEntryForLater::class);
            $mayCancel = $entry instanceof Entry && $later->mayCancel($entry, $this->user(), $workflow);
            $step = $mayCancel ? $later->stepAfterCancel($entry, $workflow) : '';
        }
        if (! $mayCancel && ! $locked) {
            return null;
        }
        $at = preg_match('/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})/', $this->scheduleLoaded, $m) === 1 ? $m : null;
        $time = $at !== null ? $at[4].':'.$at[5] : '';
        $date = $at !== null ? $at[3].'/'.$at[2].'/'.$at[1] : '';
        $unit = $this->unit();
        $head = Cast::string(__('entries.ed.sched_band', ['unit' => Str::ucfirst($unit), 'time' => $at !== null ? $time.' '.$date : __('entries.ed.sched_when_set')]));
        if (! $mayCancel) {
            return ['head' => $head, 'sub' => Cast::string(__('entries.err_scheduled_later')), 'ask' => null];
        }

        return [
            'head' => $head,
            'sub' => ($locked ? Cast::string(__('entries.err_approved_later')).' ' : '').Cast::string(__('entries.ed.sched_band_sub', ['unit' => $unit, 'step' => $step])),
            'ask' => [
                'title' => Cast::string(__('entries.unsched_title')),
                'text' => Cast::string(__('entries.unsched_text', ['noun' => $unit, 'time' => $time, 'date' => $date, 'step' => $step])),
                'confirm' => Cast::string(__('entries.unsched')),
                'cancel' => Cast::string(__('entries.unsched_keep')),
            ],
        ];
    }

    private function resolveSection(?string $key): ?ContentSection
    {
        if ($key === null || $key === '') {
            return null;
        }

        return ContentSection::query()->where('key', $key)->first();
    }

    /**
     * «Thêm» / Enter in the «Thẻ» card: the names typed (several at once, split at commas) join the
     * post's tags, each once (one address, one tag). Stored on save; a name no tag has yet makes a
     * tag then, which needs nothing beyond the right to edit the post.
     */
    public function addTag(): void
    {
        $this->authorizeEditing();
        if ($this->type !== 'post') {
            return;
        }
        $this->resetErrorBag(['tagDraft', 'tags', 'tags.*']);
        $have = [];
        foreach ($this->tags as $name) {
            $have[EntryTags::slugOf($name, $this->locale)] = true;
        }
        $tags = app(EntryTags::class);
        $added = $this->tags;
        foreach (explode(',', $this->tagDraft) as $typed) {
            if (trim($typed) === '') {
                continue;
            }
            $name = EntryTags::clean($typed, $this->locale);
            if ($name === null) {
                $this->addError('tagDraft', Cast::string(__('entries.ed.tag_invalid', ['max' => EntryTags::NAME_MAX])));

                return;
            }
            $slug = EntryTags::slugOf($name, $this->locale);
            if (isset($have[$slug])) {
                continue;
            }
            if (count($added) >= EntryTags::MAX_TAGS) {
                $this->addError('tagDraft', Cast::string(__('entries.ed.tag_full', ['max' => EntryTags::MAX_TAGS])));

                return;
            }
            if (! $tags->addressFree($name, $this->locale)) {
                $this->addError('tagDraft', Cast::string(__('entries.ed.tag_taken', ['name' => $name])));

                return;
            }
            $have[$slug] = true;
            $added[] = $name;
        }
        $this->tags = $added;
        $this->tagDraft = '';
    }

    /** The «Bỏ thẻ» button on a chip: the tag leaves the post on save (the tag itself stays). */
    public function removeTag(int $index): void
    {
        $this->authorizeEditing();
        if (! array_key_exists($index, $this->tags)) {
            return;
        }
        $tags = $this->tags;
        unset($tags[$index]);
        $this->tags = array_values($tags);
    }

    /**
     * The save's «Thẻ» write (EntryTags::apply). A name it could not file (its address became another
     * page's, or the post reached its limit through another save) is not lost: it goes back into the
     * card's box with the reason, and the rest of the save stands, so a save by itself does not try
     * it again and again.
     */
    private function fileTags(Entry $entry): void
    {
        ['tags' => $stored, 'refused' => $refused] = app(EntryTags::class)->apply($entry, $this->locale, $this->tagsLoaded, $this->tags);
        $this->tags = $stored;
        $this->tagsLoaded = $stored;
        if ($refused === []) {
            return;
        }
        $names = array_column($refused, 'name');
        $draft = trim($this->tagDraft);
        $this->tagDraft = implode(', ', $draft === '' ? $names : [...$names, $draft]);
        $first = $refused[0];
        $this->addError('tagDraft', Cast::string($first['why'] === 'full'
            ? __('entries.ed.tag_full', ['max' => EntryTags::MAX_TAGS])
            : __('entries.ed.tag_taken', ['name' => $first['name']])));
    }

    /**
     * «Gỡ khỏi website lúc», as the field is left: the reason under it when the time is past or not after
     * the scheduled publish time; nothing for a time left as it was stored. A member who may not change
     * the entry's status, or a language other than the website's own (the end time is every language's),
     * gets the stored time back.
     */
    public function updatedExpiresAt(): void
    {
        $this->authorizeEditing();
        $this->resetErrorBag('expiresAt');
        if (! $this->expiryEditable()) {
            $this->expiresAt = $this->expiresLoaded;

            return;
        }
        if ($this->expiresAt === $this->expiresLoaded) {
            return;
        }
        $zone = app(SiteTime::class)->zone();
        $at = ExpiryTime::parse($this->expiresAt, $zone);
        $why = trim($this->expiresAt) === '' ? null
            : ($at === null ? Cast::string(__('entries.expiry_invalid')) : ExpiryTime::error($at, $this->formPublishAt(), $zone));
        if ($why !== null) {
            $this->addError('expiresAt', $why);
        }
    }

    /** «Bỏ giờ gỡ»: the field empties (saved with the next save) and the message offers «Hoàn tác». */
    public function clearExpiry(): void
    {
        $this->authorizeEditing();
        if (! $this->expiryEditable() || $this->expiresAt === '') {
            return;
        }
        $this->resetErrorBag('expiresAt');
        $this->formSay(Cast::string(__('entries.ed.exp_cleared', ['doc' => $this->docNoun()])), 'expiresAt', $this->expiresAt);
        $this->expiresAt = '';
    }

    /** «Dùng ngày đăng thật»: the shown day empties (saved with the next save) and the message offers «Hoàn tác». */
    public function useRealDate(): void
    {
        $this->authorizeEditing();
        if ($this->type !== 'post' || $this->sharedLocked() || $this->displayDate === '') {
            return;
        }
        $this->resetErrorBag('displayDate');
        $this->formSay(Cast::string(__('entries.ed.pd_used_real')), 'displayDate', $this->displayDate);
        $this->displayDate = '';
    }

    /** «Hoàn tác» on the «Đăng» card's message: the value it emptied comes back into the form. */
    public function undoFormClear(): void
    {
        $this->authorizeEditing();
        $undo = $this->formUndo;
        $this->formToast = '';
        $this->formUndo = null;
        if ($undo === null) {
            return;
        }
        if ($undo['field'] === 'expiresAt' && $this->expiryEditable()) {
            $this->expiresAt = $undo['value'];
        } elseif ($undo['field'] === 'displayDate' && $this->type === 'post' && ! $this->sharedLocked()) {
            $this->displayDate = $undo['value'];
        } elseif ($undo['field'] === 'jobCard') {
            $this->jobUndo($undo['value']);
        }
    }

    /** Close the «Đăng» card's message the member (or its timer) names; a newer one stays. */
    public function closeFormToast(int $seq): void
    {
        $this->authorizeEditing();
        if ($seq === $this->formToastSeq) {
            $this->formToast = '';
            $this->formUndo = null;
        }
    }

    private function formSay(string $text, string $field, string $value): void
    {
        $this->formToast = $text;
        $this->formToastSeq++;
        $this->formUndo = ['field' => $field, 'value' => $value];
    }

    /** The end time and the real publish day as stored, in the website's clock. */
    private function loadDates(Entry $entry): void
    {
        $time = app(SiteTime::class);
        $this->expiresAt = $this->expiresLoaded = $time->forDisplay($entry->expires_at)?->format(ExpiryTime::FORMAT) ?? '';
        $live = in_array($entry->status, [EntryStatus::Published->value, EntryStatus::Archived->value], true);
        $this->publishedDay = $live ? ($time->forDisplay($entry->published_at)?->format('d/m/Y') ?? '') : '';
    }

    /** Whether this member may set the end time here: the right to change the status, in the website's own language, not on the Home page. */
    private function expiryEditable(): bool
    {
        return $this->mayPublish && ! $this->sharedLocked() && ! $this->homePage;
    }

    /**
     * The publish time the end time must come after, as the entry will be after this save: the schedule picked
     * in the form when it is (or will be) scheduled; none for a draft (taking a schedule back drops its time)
     * nor for a scheduled entry put up now, by «Công khai» or by «Đăng» ($goingLive): PublishEntry writes now
     * for a schedule still to come, and the end time must come after now anyway.
     */
    private function formPublishAt(): ?CarbonImmutable
    {
        return ! $this->goingLive && $this->effectiveStatus() === EntryStatus::Scheduled->value ? ScheduleInput::parse($this->scheduleAt) : null;
    }

    /**
     * Writes a changed «Gỡ khỏi website lúc» through ChangeEntryExpiry after the save; a refusal is said
     * under the field and stops what follows. A time still to come but not after the stored schedule waits
     * for the move this save makes ($waits, the caller calling again after it) when that move frees it: a
     * schedule moved ($mayWait), a scheduled entry put up now ($mayWait: PublishEntry writes now for its
     * schedule), or a schedule taken back to a draft ($moveTo), which drops its time. A pair still wrong
     * after the move is refused before anything moves.
     */
    private function applyExpiry(Entry $entry, bool $mayWait = false, bool &$waits = false, ?string $moveTo = null): bool
    {
        if ($this->expiresAt === $this->expiresLoaded || ! $this->expiryEditable()) {
            return true;
        }
        $at = ExpiryTime::parse($this->expiresAt, app(SiteTime::class)->zone());
        $freed = $mayWait || ($moveTo === EntryStatus::Draft->value && $entry->status === EntryStatus::Scheduled->value);
        if ($freed && $at !== null && $at > now() && $entry->published_at !== null && $entry->published_at > now() && $at <= $entry->published_at) {
            $waits = true;

            return true;
        }
        try {
            app(ChangeEntryExpiry::class)->handle($entry, $at, $this->user());
        } catch (ValidationException $e) {
            $this->addError('expiresAt', Cast::string($e->validator->errors()->first('expiresAt')));

            return false;
        } catch (HomePageLockedException $refused) {
            $this->addError('expiresAt', $refused->getMessage());

            return false;
        } catch (AuthorizationException) {
            $this->addError('expiresAt', EntryRefusal::for($this->user(), $entry, 'status'));

            return false;
        } catch (ModelNotFoundException) {
            $this->staleRow();

            return false;
        } catch (Throwable $e) {
            $this->addError('expiresAt', $this->conflict($e));
            $entry->refresh();   // the end time was not stored: the caller reads the entry as it is

            return false;
        }
        $this->expiresLoaded = $this->expiresAt;
        $this->saved['expiresAt'] = $this->expiresLoaded;

        return true;
    }

    /** A page body keeps block ids (BlockIds; EditsBlockList::layoutForStorage). */
    private function keepsBlockIds(): bool
    {
        return true;
    }

    /** The seed of this language version's ids for blocks saved without one (none for a new entry). */
    private function blockSeed(): ?string
    {
        return $this->ulid !== null ? BlockIds::seed($this->ulid, $this->locale) : null;
    }

    /**
     * The gate of the save path, for an endpoint that changes the page being edited: `create` for a
     * page not saved yet, else `update` on the entry.
     */
    private function authorizeEditing(): void
    {
        if ($this->ulid === null) {
            $this->authorize('create', Entry::class);
        } else {
            $this->authorize('update', $this->resolveOrFail($this->ulid));
        }
    }

    /**
     * The entry the form opens, read with its place among the live pages beside it (loadParent): a page's
     * «Thứ tự» costs the open no query of its own. Counted in the database for a page only (a post's is null).
     * The mark of what is stored (EntryMark) is read with it too.
     */
    private function openEntry(string $ulid): Entry
    {
        return EntryMark::with(Entry::query()->where('ulid', $ulid)->select('entries.*'))->selectRaw(
            "(select count(*) from entries as beside where entries.type = 'page' and beside.site_id = entries.site_id"
            .' and beside.deleted_at is null and beside.type = \'page\''
            .' and (beside.parent_id = entries.parent_id or (beside.parent_id is null and entries.parent_id is null))'
            .' and (beside.position < entries.position or (beside.position = entries.position and beside.id < entries.id))) as page_place_before,'
            ." exists (select 1 from entry_translations as home_slug where home_slug.site_id = entries.site_id and home_slug.entry_id = entries.id and entries.type = 'page' and home_slug.slug in ('".PathBuilder::HOME_SLUG."', '')) as page_is_home"
        )->firstOrFail();
    }

    private function resolveOrFail(string $ulid): Entry
    {
        return Entry::query()->where('ulid', $ulid)->firstOrFail();
    }

    /** «Gợi ý tiêu đề & mô tả» (SuggestsSeoPair): the save path's gate. */
    private function seoAuthorize(): void
    {
        $this->authorizeEditing();
    }

    /** A scheduled post this member may not write to, one whose change waits for review, or one in a section the plan does not give, takes no edit: its save would be refused. */
    private function seoLocked(): ?string
    {
        $why = $this->ulid === null ? app(SectionWrites::class)->filingRefusal(null, array_values(array_unique($this->categoryIds))) : $this->aiItem()->replaceRefusal($this->locale);

        return $why === null ? null : Cast::string(__($why));
    }

    /** The form's text as it stands: the written body (a page's band before it), or the blocks. */
    private function seoSource(): SeoSource
    {
        return app(EntrySeoSource::class)->read($this->type, $this->title, $this->excerpt, $this->prose ? $this->proseLayout() : $this->blocks);
    }

    /**
     * The run's own test (SeoSource::hasContent) on the form as it stands, written body or blocks alike:
     * a form whose text the run would refuse (a page's band holding only a picture, blocks of pictures
     * only) keeps the button off. Reads the form only, no query.
     */
    private function seoBlank(): bool
    {
        return ! $this->seoSource()->hasContent();
    }

    /** This entry in this language; one not saved yet has no id: one at a time for its member. */
    private function seoJob(): string
    {
        return $this->ulid === null ? 'new-'.$this->user()->id.':'.$this->locale : $this->aiItem()->partKey($this->locale);
    }

    /** «Dịch bằng AI» (TranslatesWithAi): the save path's gate. */
    private function aiAuthorize(): void
    {
        $this->authorizeEditing();
    }

    /** A post in a section the plan does not give takes no AI words either; any other page or post held can be changed. */
    private function aiClosed(): ?string
    {
        return $this->sectionClosed();
    }

    /** «Dịch bằng AI»: the stored entry, read once per request, for this member («Dịch lại» writes as their save). */
    private function aiItem(): AiTranslatable
    {
        $this->aiEntry ??= $this->resolveOrFail(Cast::string($this->ulid));

        return app(EntryAiTranslation::class)->item($this->aiEntry, $this->user());
    }

    /** «Dịch bằng AI»: the blocks are counted apart from the fields the browser tracks. */
    private function aiUnsaved(): bool
    {
        $this->blocksChanged = $this->blocksHash() !== ($this->saved['blocks'] ?? '') ? 1 : 0;

        return $this->changeCount() > 0;
    }

    private function aiEditUrl(string $code): string
    {
        return route('admin.entries.edit', ['ulid' => $this->ulid, 'locale' => $code]);
    }

    private function aiRefreshBar(): void
    {
        $this->aiEntry ??= $this->resolveOrFail(Cast::string($this->ulid));
        $this->readLangBar($this->aiEntry);
    }

    /**
     * Posts and pages draw no plan lock (board 07): the bar says «Hết từ AI tháng này» once neither the plan
     * nor a paid lot has a word left, and «Còn N từ AI» while paid words are left, whatever the plan gives.
     */
    private function aiLockable(): bool
    {
        return false;
    }

    /**
     * What the write does for this member, by the very decision the write makes (SaveEntryDraft::holdsBack):
     * a version translated again becomes a change waiting for approval on a live post that has a workflow,
     * an open change, or a member without the publish right. Otherwise it is written directly, and visitors
     * see it at once when that language's version is on the website.
     */
    private function aiAgainEffect(string $code, ?Model $item = null): string
    {
        $entry = $item ?? Entry::withTrashed()->where('ulid', Cast::string($this->ulid))->first();
        if (! $entry instanceof Entry) {
            return '';
        }
        if (app(SaveEntryDraft::class)->holdsBack($entry, $this->user())) {
            return 'pending';
        }
        if ($entry->status !== EntryStatus::Published->value || $entry->trashed()) {
            return '';
        }
        foreach ($this->langBar as $version) {
            if ($version['code'] === $code) {
                return $version['live'] && $version['public'] ? 'live' : '';
            }
        }

        return '';
    }

    private function aiAgainNote(bool $done, string $effect): string
    {
        $key = match (true) {
            $effect === 'live' => $done ? 'entries.ai.done_live' : 'entries.ai.again_live',
            // «You can't publish» is only true of a member without the right; a publisher is told the outcome alone
            $effect === 'pending' => $done || $this->mayPublish ? 'entries.ai.done_pending' : 'entries.ai.again_pending',
            default => null,
        };
        if ($key === null) {
            return '';
        }

        return ($done ? ' ' : '').Cast::string(__($key, ['lang' => LangBar::name($this->locale)]));
    }

    /** The icon drawn beside the line of a confirmation (board 07): a change waiting for approval, or the website. */
    private function aiAgainNoteIcon(string $effect): string
    {
        return $effect === 'live'
            ? Blade::render('<x-bs-admin::icon name="ri-global-line" class="size-5" />')
            : Blade::render('<x-bs-admin::icon name="ri-git-pull-request" class="size-5" />');
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
