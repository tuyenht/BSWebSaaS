<?php

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Media\PictureSources;
use App\Modules\Admin\Support\MediaDeleteRights;
use App\Modules\Admin\Support\MediaUsageLocator;
use App\Modules\Cms\Support\SitePersonName;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Support\SupportSession;
use App\Modules\Media\Actions\PurgeMedia;
use App\Modules\Media\Actions\RegisterMediaUpload;
use App\Modules\Media\Actions\TrashMedia;
use App\Modules\Media\Exceptions\MediaRejectedException;
use App\Modules\Media\Models\Media;
use App\Modules\Media\Models\MediaFolder;
use App\Modules\Media\Services\ExternalImageFetcher;
use App\Modules\Media\Services\MediaUrlResolver;
use App\Modules\Media\Support\MediaKey;
use App\Modules\Media\Support\SvgIconCheck;
use App\Modules\Shared\Contracts\PublishedFiles;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\VideoEmbed;
use App\Modules\Shared\Support\WaitingPlaces;
use App\Modules\Tenancy\Context\BrandMediaIds;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Models\Site;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Renderless;
use RuntimeException;

/**
 * The shared media-library picker for admin Livewire components (rich editors, galleries, image slots).
 * Three pick modes: `editor` resolves the media to a CDN url and dispatches
 * `admin-editor-insert-image` back to the rich-editor island (which inserts it at the caret);
 * `gallery` hands the id to the component's own addGalleryImage() hook when it defines one;
 * `single` (one picture for one slot: a cover, a block image) opens on pictures, keeps one picked
 * and hands that live picture to the host's pickedSingleImage() hook, then closes.
 * Every path re-gates media.view (the livewire/update endpoint bypasses route middleware) and
 * only LIVE media of THIS site resolve (the model's global scope filters site + trashed).
 * Render the modal with @include('admin::partials.media-picker-modal').
 */
trait WithMediaLibraryPicker
{
    /** Whether the library picker is open (its media grid is only queried while true). */
    public bool $showImagePicker = false;

    /** Where a picked image goes: `gallery` (component hook), `single` (one picture, host hook) or `editor` (insert at caret). */
    public string $imagePickerMode = 'gallery';

    /**
     * Full-page management surface (the /admin/media page) vs. the insert-picker modal. In manage
     * mode the modal chrome + "Chèn ảnh" footer are gone, clicking a tile opens its detail (not a
     * pick), and the library content is always shown (no showImagePicker toggle).
     */
    public bool $pickerManageMode = false;

    /**
     * Counts the opens: the dialog is keyed by it, so each open draws a fresh dialog in the browser
     * (one closed there stays hidden until the server opens the picker again).
     */
    #[Locked]
    public int $pickerOpens = 0;

    public function openImagePicker(string $mode = 'gallery'): void
    {
        abort_unless(Gate::allows('media.view'), 403);
        $this->pickerOpens++;

        $this->imagePickerMode = in_array($mode, ['editor', 'single'], true) ? $mode : 'gallery';
        // Fresh modal per open — stale filters/selection from a previous pick would surprise;
        // the view/sort preference survives within the component's lifetime.
        $this->reset('pickerTab', 'pickerType', 'pickerFormat', 'pickerSearch', 'pickerFolderId',
            'pickerTrash', 'pickerSelected', 'pickerPage', 'pickerNewFolderOpen', 'pickerNewFolderName',
            'pickerNewFolderSlug', 'pickerNewFolderSlugEdited', 'pickerNewFolderSlugFallback',
            'pickerSource', 'pickerUrlInput', 'pickerUrlPreview',
            'pickerDetailUlid', 'pickerDetailAlt');
        if ($this->imagePickerMode === 'single') {
            $this->pickerType = 'image';   // a slot takes a picture, nothing else
        }
        $this->showImagePicker = true;
    }

    /**
     * ✕, «Hủy», Escape and the backdrop hide the dialog in the browser first; this only drops the
     * server's state (and a staged URL preview's bytes), so nothing is drawn again.
     */
    #[Renderless]
    public function closeImagePicker(): void
    {
        $this->discardStagedUrlPreview();
        $this->showImagePicker = false;
    }

    /** Drop an un-inserted URL-preview's staged bytes eagerly (the _incoming/ lifecycle backstops). */
    private function discardStagedUrlPreview(): void
    {
        if ($this->pickerUrlPreview !== null) {
            Storage::disk(MediaKey::disk())->delete($this->pickerUrlPreview['tempKey']);
            $this->pickerUrlPreview = null;
        }
    }

    public function pickImage(int $mediaId): void
    {
        abort_unless(Gate::allows('media.view'), 403);
        $this->forceRender(); // the pick changes the host, not just the picker

        // Only ids from THIS site's LIVE library — never an arbitrary id from the wire payload.
        $media = Media::query()->choosable()->whereKey($mediaId)->first();
        if ($media === null) {
            return;
        }

        if ($this->imagePickerMode === 'editor') {
            $this->dispatch('admin-editor-insert-image', url: $this->editorImageUrl($media));
            $this->showImagePicker = false;

            return;
        }
        if ($this->imagePickerMode === 'single') {
            $this->showImagePicker = false;
            $this->pickedSingleImage($media);

            return;
        }

        $this->addGalleryImage($media->id);
    }

    /**
     * Video-embed dialog (rich editor): paste a youtube/vimeo URL, then the player options — play on
     * its own (muted), play again from the start, show the player's bar — and the frame shape.
     */
    public bool $showVideoDialog = false;

    public string $videoUrl = '';

    public bool $videoAutoplay = false;

    public bool $videoLoop = false;

    public bool $videoControls = true;

    /** One of VideoEmbed::RATIOS' keys. */
    public string $videoRatio = '16/9';

    /**
     * Set while the dialog edits a video already in the text: the editor's own number for the card
     * that was pressed, sent back with the answer so it changes that card and no other.
     */
    #[Locked]
    public ?int $videoEditing = null;

    /** The dialog's fields, whose errors it clears (never the host form's). */
    private const array VIDEO_FIELDS = ['videoUrl', 'videoAutoplay', 'videoLoop', 'videoControls', 'videoRatio'];

    public function openVideoDialog(): void
    {
        abort_unless(Gate::allows('media.view'), 403);
        $this->resetVideoDialog();
        $this->showVideoDialog = true;
    }

    /**
     * The dialog for a video in the text, opened from its card: the address and the options are read
     * here from the frame's player address, by VideoEmbed's strict reading. $src and $classes are the
     * pressed frame's address and its wrapper's classes; an address that is no youtube or vimeo video
     * opens an empty field that says so.
     */
    public function openVideoEdit(mixed $edit, mixed $src, mixed $classes = ''): void
    {
        abort_unless(Gate::allows('media.view'), 403);
        if (! is_int($edit) || $edit < 1 || ! is_string($src) || strlen($src) > 2048 || ! is_string($classes)) {
            return;
        }

        $this->resetVideoDialog();
        $this->videoEditing = $edit;
        $this->showVideoDialog = true;

        $src = str_starts_with($src, '//') ? 'https:'.$src : $src;
        $player = VideoEmbed::player($src);
        if ($player === null) {
            $this->addError('videoUrl', __('catalog.video_unsupported'));

            return;
        }

        $flags = VideoEmbed::flags($src);
        $this->videoUrl = $player['watch'];
        $this->videoAutoplay = $flags['autoplay'];
        $this->videoLoop = $flags['loop'];
        $this->videoControls = $flags['controls'] || $flags['autoplay'];
        foreach (VideoEmbed::RATIOS as $ratio => $modifier) {
            if ($modifier !== null && in_array($modifier, explode(' ', $classes), true)) {
                $this->videoRatio = $ratio;
            }
        }
    }

    /** «Xóa video» in the dialog: the editor takes out the card it was opened from. */
    public function removeEmbeddedVideo(): void
    {
        abort_unless(Gate::allows('media.view'), 403);
        if ($this->videoEditing === null) {
            return;
        }

        $this->dispatch('admin-editor-replace-video', edit: $this->videoEditing, html: null, gone: __('catalog.video_gone'));
        $this->resetVideoDialog();
        $this->showVideoDialog = false;
    }

    public function closeVideoDialog(): void
    {
        $this->resetErrorBag(self::VIDEO_FIELDS);
        $this->showVideoDialog = false;
        $this->videoEditing = null;
        $this->dispatch('admin-editor-video-closed');
    }

    private function resetVideoDialog(): void
    {
        $this->reset('videoUrl', 'videoAutoplay', 'videoLoop', 'videoControls', 'videoRatio', 'videoEditing');
        $this->resetErrorBag(self::VIDEO_FIELDS);
    }

    /** Build the canonical responsive embed server-side and hand it to the editor island. */
    public function insertVideo(): void
    {
        abort_unless(Gate::allows('media.view'), 403);
        // the switches and the frame shape come from the browser: only the offered values are taken
        // (checked here rather than with validate(), which would clear the host form's own errors)
        $options = Validator::make(
            ['videoRatio' => $this->videoRatio, 'videoAutoplay' => $this->videoAutoplay, 'videoLoop' => $this->videoLoop, 'videoControls' => $this->videoControls],
            [
                'videoRatio' => ['required', 'string', Rule::in(array_keys(VideoEmbed::RATIOS))],
                'videoAutoplay' => ['boolean'],
                'videoLoop' => ['boolean'],
                'videoControls' => ['boolean'],
            ],
        );
        if ($options->fails()) {
            // plain words, not the validator's field names: each wrong choice is named in the dialog
            foreach (array_keys($options->errors()->messages()) as $field) {
                $this->addError($field, __($field === 'videoRatio' ? 'catalog.video_ratio_invalid' : 'catalog.video_option_invalid'));
            }

            return;
        }

        // an edit keeps the start second or private hash of the address the field shows
        $html = VideoEmbed::html($this->videoUrl, $this->videoAutoplay, $this->videoLoop, $this->videoControls, $this->videoRatio, keepPlace: $this->videoEditing !== null);
        if ($html === null) {
            // A full web address the embedder cannot play names what it can play; anything else is not an address yet.
            $isAddress = preg_match('~^https?://~i', trim($this->videoUrl)) === 1;
            $this->addError('videoUrl', __($isAddress ? 'catalog.video_unsupported' : 'catalog.video_invalid'));

            return;
        }

        if ($this->videoEditing === null) {
            $this->dispatch('admin-editor-insert-html', html: $html);
        } else {
            // what the editor says once it is done, or when the card is no longer in the text
            $this->dispatch('admin-editor-replace-video', edit: $this->videoEditing, html: $html, saved: __('catalog.video_saved'), gone: __('catalog.video_gone'));
        }
        $this->resetVideoDialog();
        $this->showVideoDialog = false;
    }

    /** Gallery-mode hook — components that carry a gallery override this; default: no-op. */
    protected function addGalleryImage(int $mediaId): void {}

    /**
     * Library ids the picker marks as already attached (a host's gallery). The picker draws on its
     * own (a Livewire island), so it asks the host here rather than reading the including view.
     *
     * @return list<int>
     */
    protected function pickerPickedIds(): array
    {
        return [];
    }

    /**
     * Single-mode hook: the one live picture of THIS site that was picked (re-resolved through the
     * site's scope, never the wire's word). The host checks its own rights and the file's type; the
     * picker is already closed. Default: no-op.
     */
    protected function pickedSingleImage(Media $media): void {}

    /**
     * The footer words of a single pick, as the host's slot names them (design 13: «Dùng ảnh này»,
     * «Chọn một ảnh làm ảnh đại diện»); null keeps the picker's own words.
     *
     * @return array{insert: string, note: string}|null
     */
    protected function singlePickWords(): ?array
    {
        return null;
    }

    /** The address a picked library picture is inserted at in the rich editor (a host may need one it can read back). */
    protected function editorImageUrl(Media $media): string
    {
        // Wide enough for article bodies; the CDN resizes on demand anyway.
        return app(MediaUrlResolver::class)->url($media->storage_key, 1200);
    }

    /*
    |------------------------------------------------------------------------
    | Picker v2 (docs/design_handoff_media_picker) — two-tab modal state
    |------------------------------------------------------------------------
    | Server-side filters/sort/pagination over the site library. Every mutating
    | action re-gates (the livewire/update endpoint bypasses route middleware);
    | every id from the wire is re-resolved through the RLS-scoped query so a
    | foreign site's id can never select, move, delete or insert.
    */

    public string $pickerTab = 'library';

    public string $pickerView = 'grid';

    public string $pickerSort = 'recent';

    public string $pickerType = 'all';

    public string $pickerFormat = 'all';

    public string $pickerSearch = '';

    public ?int $pickerFolderId = null;

    /**
     * Trash view (onlyTrashed) — a virtual "folder", not a media_folders row. Locked: only
     * openPickerTrash() (gated to media.delete.own or .any) may switch it on; a client write would list the
     * trashed files to someone who may only view the library.
     */
    #[Locked]
    public bool $pickerTrash = false;

    /** @var list<int> */
    public array $pickerSelected = [];

    public int $pickerPage = 1;

    public bool $pickerNewFolderOpen = false;

    public string $pickerNewFolderName = '';

    /**
     * The ulid of the media whose detail panel is open (null = closed). Locked and set only by
     * openPickerDetail() after a site-scoped lookup: the alt save writes to this row, so the
     * browser must not be able to point it elsewhere — and it never carries the bigint id.
     */
    #[Locked]
    public ?string $pickerDetailUlid = null;

    /** Editable alt text for the open detail, in the site's default content locale. */
    public string $pickerDetailAlt = '';

    /** Live slug preview under the name field (editable via the pencil). */
    public string $pickerNewFolderSlug = '';

    /** True once the admin hand-edits the slug — stop auto-deriving it from the name. */
    public bool $pickerNewFolderSlugEdited = false;

    /** The name didn't transliterate to Latin (CJK/emoji) → show the amber "sửa tay" hint. */
    public bool $pickerNewFolderSlugFallback = false;

    private const int PICKER_PER_PAGE = 24;

    public function updatedPickerSearch(): void
    {
        $this->pickerPage = 1;
    }

    public function updatedPickerSort(): void
    {
        $this->pickerPage = 1;
    }

    public function updatedPickerType(): void
    {
        $this->pickerPage = 1;
    }

    public function updatedPickerFormat(): void
    {
        $this->pickerPage = 1;
    }

    /** The narrow-screen folder dropdown binds pickerFolderId directly — re-validate + reset page. */
    public function updatedPickerFolderId(mixed $value): void
    {
        $this->pickerFolderId = ($value === null || $value === '')
            ? null
            : MediaFolder::query()->whereKey($value)->first()?->id;
        $this->pickerTrash = false;
        $this->pickerPage = 1;
    }

    public function setPickerTab(string $tab): void
    {
        abort_unless(Gate::allows('media.view'), 403);

        // the upload tab is for those who may add files (design 13: tabs="library" otherwise)
        $this->pickerTab = $tab === 'upload' && Gate::allows('media.upload') ? 'upload' : 'library';
        $this->pickerSource = null;   // tab switch always lands on the source grid (handoff behavior)
        $this->pickerTrash = false;   // …and out of the trash view
        $this->closePickerDetail();   // …and closes the detail panel
    }

    public function setPickerView(string $view): void
    {
        $this->pickerView = $view === 'list' ? 'list' : 'grid';
    }

    public function setPickerFolder(?int $folderId): void
    {
        abort_unless(Gate::allows('media.view'), 403);

        // Re-resolve through the scoped query — a foreign site's folder id falls back to "all".
        $this->pickerFolderId = $folderId === null
            ? null
            : MediaFolder::query()->whereKey($folderId)->first()?->id;
        $this->pickerTrash = false; // leaving the trash view
        $this->pickerSelected = [];
        $this->pickerPage = 1;
        $this->closePickerDetail();
    }

    /**
     * The virtual "Thùng rác" sidebar entry — shows onlyTrashed, swaps the bulk actions. Gated to
     * either delete right like every trash action (the sidebar entry is only rendered for those);
     * with media.delete.own it lists only this person's own files.
     */
    public function openPickerTrash(): void
    {
        abort_unless(MediaDeleteRights::some(), 403);

        $this->pickerTrash = true;
        $this->pickerFolderId = null;
        $this->pickerSelected = [];
        $this->pickerPage = 1;
        $this->closePickerDetail();
    }

    public function togglePickerItem(int $mediaId): void
    {
        abort_unless(Gate::allows('media.view'), 403);
        abort_unless(! $this->pickerTrash || MediaDeleteRights::some(), 403);

        // Live library resolves live rows; the trash view resolves the trashed rows this person
        // sees. Either way the id is re-checked against THIS site's scoped query — never trusted.
        $exists = $this->pickerTrash
            ? MediaDeleteRights::visibleTrash(Media::onlyTrashed())->whereKey($mediaId)->exists()
            : Media::query()->choosable()->whereKey($mediaId)->exists();
        if (! $exists) {
            return;
        }

        if (in_array($mediaId, $this->pickerSelected, true)) {
            $this->pickerSelected = array_values(array_diff($this->pickerSelected, [$mediaId]));

            return;
        }

        // Editor and single modes insert ONE image — selecting replaces. Gallery + trash (restore/purge) stack.
        $this->pickerSelected = ($this->imagePickerMode !== 'gallery' && ! $this->pickerTrash)
            ? [$mediaId]
            : [...$this->pickerSelected, $mediaId];
    }

    public function clearPickerSelection(): void
    {
        $this->pickerSelected = [];
    }

    /*
    |------------------------------------------------------------------------
    | Detail panel (handoff screen 8) — preview + per-locale alt text
    |------------------------------------------------------------------------
    */

    public function openPickerDetail(string $ulid): void
    {
        abort_unless(Gate::allows('media.view'), 403);

        // RLS-scoped: never trusted from the wire — a foreign/trashed/malformed ulid resolves to null.
        $media = $this->pickerDetailMedia($ulid);
        if ($media === null) {
            return;
        }

        $this->pickerDetailUlid = (string) $media->ulid;
        $this->pickerDetailAlt = $media->alt[$this->pickerContentLocale()] ?? '';
        $this->resetErrorBag('pickerDetailAlt');   // a refusal shown for the previous image
    }

    public function closePickerDetail(): void
    {
        $this->pickerDetailUlid = null;
        $this->pickerDetailAlt = '';
    }

    /** Save the alt text for the site's default content locale (metadata write → media.upload). */
    public function savePickerDetailAlt(): void
    {
        abort_unless(Gate::allows('media.upload'), 403);
        $this->forceRender(); // the host may show this file's text too

        $media = $this->pickerDetailMedia($this->pickerDetailUlid);
        if ($media === null) {
            return;
        }

        $this->resetErrorBag('pickerDetailAlt');
        $text = trim($this->pickerDetailAlt);
        if (mb_strlen($text) > Media::ALT_MAX_LENGTH) {
            $this->addError('pickerDetailAlt', __('media.picker_detail_alt_too_long', ['max' => Media::ALT_MAX_LENGTH]));

            return;
        }

        // Per-locale JSONB — only this locale's key changes; other locales' alt survive, read again
        // under a row lock so a save of another language meanwhile (the library drawer) is kept.
        $locale = $this->pickerContentLocale();
        // The file can go to the Trash between the read above and the lock: then nothing is written
        // and nothing is said to be saved.
        $saved = DB::transaction(function () use ($media, $locale, $text): bool {
            $locked = Media::query()->whereKey($media->id)->lockForUpdate()->first();
            if ($locked === null) {
                return false;
            }
            $alt = $locked->alt;
            $alt[$locale] = $text;
            $locked->update(['alt' => $alt]);

            return true;
        });

        if ($saved) {
            session()->flash('media-status', __('media.picker_detail_saved'));
        }
    }

    /** The live media of this site the detail panel shows, by ulid (null when it does not resolve). */
    protected function pickerDetailMedia(?string $ulid, bool $withFolder = false): ?Media
    {
        if ($ulid === null || ! Str::isUlid($ulid)) {
            return null;
        }
        $query = Media::query()->where('ulid', $ulid);

        return ($withFolder ? $query->with('folder') : $query)->first();
    }

    /** The site's default content locale — alt is storefront copy, not the admin UI language. */
    private function pickerContentLocale(): string
    {
        return app(SiteLocale::class)->default();
    }

    /*
    |------------------------------------------------------------------------
    | "Ảnh từ URL" source (handoff §1b) — server fetch through the SSRF gate
    |------------------------------------------------------------------------
    */

    /** Upload-tab screen: null = source grid; 'device', 'camera', 'gdrive' or 'url' (the other clouds in a later phase). */
    public ?string $pickerSource = null;

    public string $pickerUrlInput = '';

    /**
     * Set only by the server's URL fetch. Locked because its tempKey is deleted from storage when
     * the preview is dropped: a client able to write it could name any site's file.
     *
     * @var array{tempKey: string, url: string, filename: string, mime: string, size: int, width: int|null, height: int|null}|null
     */
    #[Locked]
    public ?array $pickerUrlPreview = null;

    /**
     * Read by nothing: the copy is always kept. A page opened before its switch went away still sends
     * it, and a field Livewire does not know would refuse that page's every later save. To be removed
     * a release later.
     */
    public bool $pickerUrlSaveCopy = true;

    public function openPickerSource(string $source): void
    {
        abort_unless(Gate::allows('media.view'), 403);

        if ($source === 'device' || $source === 'camera') {
            // both write real media: a photo taken goes up through the device pane's uploader
            abort_unless(Gate::allows('media.upload'), 403);
            $this->pickerSource = $source;

            return;
        }
        if ($source === 'gdrive') {
            // the pictures come from the member's own Google account and become real media
            abort_unless(Gate::allows('media.upload'), 403);
            app(SupportSession::class)->forbid();
            abort_unless(app(PictureSources::class)->driveReady(), 404);
            $this->pickerSource = $source;

            return;
        }
        if ($source === 'url') { // the other sources are not open yet
            $this->pickerSource = 'url';
        }
    }

    /**
     * The device uploader island finished a batch (browser → R2 → register). Land on the library
     * tab so the freshly-uploaded masters (newest-first) are right there to pick — unless a file in
     * the upload list failed ($failed, counted by the island): the list stays, as the board keeps it.
     */
    #[On('media-uploaded')]
    public function onPickerMediaUploaded(int $failed = 0): void
    {
        if (! $this->showImagePicker) {
            return;
        }
        if ($failed > 0) {
            // a file did not go up: stay on the upload list, where its reason and «Thử lại» are
            unset($this->mediaPickerState);

            return;
        }
        $this->pickerTab = 'library';
        $this->pickerSource = null;
        $this->pickerTrash = false;
        $this->pickerPage = 1;
        unset($this->mediaPickerState); // drop the request-cached computed so the grid re-queries
    }

    public function backToPickerSources(): void
    {
        $this->discardStagedUrlPreview();
        $this->pickerSource = null;
    }

    /** Server fetches are gated to media.upload and capped per user — see previewPickerUrl. */
    private const int URL_PREVIEW_MAX_PER_MINUTE = 20;

    /** How long such a fetch keeps its place at most: past the longest a request may run (octane.max_execution_time). */
    private const int URL_PREVIEW_PLACE_SECONDS = 60;

    /**
     * "Xem trước": the SERVER fetches the URL (SSRF-guarded) and stages it. Gated to media.upload,
     * not just view — a fetch spends network egress + a real R2 write and is the SSRF surface, so
     * a view-only actor must not drive it — and rate-limited so it can't be a scanner / egress DoS.
     * The page waits for the other server, so the fetch takes one of the places long waits share
     * (WaitingPlaces); with none free nothing is fetched or counted, and an earlier preview stays.
     */
    public function previewPickerUrl(): void
    {
        abort_unless(Gate::allows('media.upload'), 403);

        $this->resetErrorBag('pickerUrlInput');
        $url = trim($this->pickerUrlInput);

        // Fast client-shape check before any network: public http(s) URL with an image extension.
        if (preg_match('#^https?://\S+\.(jpe?g|png|webp|gif)([?\#]\S*)?$#i', $url) !== 1) {
            $this->addError('pickerUrlInput', __('media.picker_url_invalid'));

            return;
        }

        $rlKey = 'media:url-preview:'.(Auth::id() ?? 'guest');
        if (RateLimiter::tooManyAttempts($rlKey, self::URL_PREVIEW_MAX_PER_MINUTE)) {
            $this->addError('pickerUrlInput', __('media.picker_url_throttled', ['seconds' => RateLimiter::availableIn($rlKey)]));

            return;
        }
        $place = null;
        try {
            $place = WaitingPlaces::take(app(CurrentSite::class)->id(), self::URL_PREVIEW_PLACE_SECONDS);
            if ($place === null) {
                $this->addError('pickerUrlInput', __('media.picker_url_busy'));

                return;
            }
            RateLimiter::hit($rlKey, 60);
            // Replacing a previous preview? Its staged bytes are abandoned — clean them eagerly.
            $this->discardStagedUrlPreview();
            $this->pickerUrlPreview = app(ExternalImageFetcher::class)
                ->handle($url, (string) Site::query()->find(app(CurrentSite::class)->id())?->name);
            // The URL source lives on the upload tab — land there so the preview screen shows.
            $this->pickerTab = 'upload';
            $this->pickerSource = 'url';
        } catch (MediaRejectedException $e) {
            $this->pickerUrlPreview = null;
            $this->addError('pickerUrlInput', $e->userMessage());
        } catch (RuntimeException $e) {
            // Not the link's fault (storage not configured, an SDK error): log it, keep its text out of the screen.
            report($e);
            $this->pickerUrlPreview = null;
            $this->addError('pickerUrlInput', __('media.err_unexpected'));
        } finally {
            WaitingPlaces::giveBack($place ?? []);
        }
    }

    /** The URL screen's preview counts as the pick — it feeds the footer's "Chèn ảnh". */
    public function hasUrlPick(): bool
    {
        return $this->pickerTab === 'upload' && $this->pickerSource === 'url' && $this->pickerUrlPreview !== null;
    }

    /**
     * Insert the previewed URL image: always a copy in the library. By default a page shows library
     * pictures only (the storefront's CSP), and a picture on another server can go away.
     */
    private function insertUrlPreview(): void
    {
        $preview = $this->pickerUrlPreview;
        if ($preview === null) {
            return;
        }
        abort_unless(Gate::allows('media.upload'), 403);

        try {
            $media = app(RegisterMediaUpload::class)->handle(
                $preview['tempKey'],
                $preview['filename'],
                is_int(Auth::id()) ? Auth::id() : null,
                mayRestore: Gate::allows('media.delete.any'),
            );
        } catch (MediaRejectedException $e) {
            // Register may already have deleted the staged bytes: drop the preview so a second
            // "Chèn" asks for a fresh preview instead of failing on a missing upload.
            $this->discardStagedUrlPreview();
            $this->addError('pickerUrlInput', $e->userMessage());

            return;
        } catch (RuntimeException $e) {
            report($e);
            $this->discardStagedUrlPreview();
            $this->addError('pickerUrlInput', __('media.err_unexpected'));

            return;
        }

        $this->reset('pickerUrlInput', 'pickerUrlPreview');
        $this->showImagePicker = false;
        match ($this->imagePickerMode) {
            'editor' => $this->dispatch('admin-editor-insert-image', url: $this->editorImageUrl($media)),
            'single' => $this->pickedSingleImage($media),
            default => $this->addGalleryImage($media->id),
        };
    }

    /** Footer "Chèn ảnh": editor → caret insert (first pick); gallery → host hook, picked order. */
    public function insertPicked(): void
    {
        abort_unless(Gate::allows('media.view'), 403);
        $this->forceRender(); // the insert changes the host, not just the picker

        if ($this->hasUrlPick()) {
            $this->insertUrlPreview();

            return;
        }

        $items = Media::query()->choosable()->whereIn('id', $this->pickerSelected)->get()
            ->sortBy(fn (Media $m): int => (int) array_search($m->id, $this->pickerSelected, true))
            ->values();
        if ($items->isEmpty()) {
            return;
        }

        if ($this->imagePickerMode === 'single') {
            $this->showImagePicker = false;
            $this->pickedSingleImage($items->firstOrFail());

            return;
        }
        if ($this->imagePickerMode === 'editor') {
            $first = $items->firstOrFail();
            $this->dispatch('admin-editor-insert-image', url: $this->editorImageUrl($first));
        } else {
            foreach ($items as $media) {
                $this->addGalleryImage($media->id);
            }
        }

        $this->showImagePicker = false;
    }

    public function pickerPrev(): void
    {
        $this->pickerPage = max(1, $this->pickerPage - 1);
    }

    public function pickerNext(): void
    {
        $this->pickerPage++; // clamped against the real last page in mediaPickerState()
    }

    /**
     * Soft-delete the selection (Thùng rác) — per-model, through TrashMedia (the Trash total). With
     * media.delete.own only the chosen files this person uploaded and nobody uses go; the rest stay.
     * The website's brand images always stay (they are only replaced), and so does the file of a published
     * library document. The message says which stayed and why.
     */
    public function pickerBulkDelete(): void
    {
        abort_unless(MediaDeleteRights::some(), 403);
        $this->forceRender(); // the host may show a file that goes

        $gone = app(TrashMedia::class)->trash(app(MediaDeleteRights::class)->trashable(Media::query()->whereIn('id', $this->pickerSelected))->get());
        $brand = Media::query()->whereIn('id', $this->pickerSelected)->whereIn('id', BrandMediaIds::query())->count();
        $documents = app(PublishedFiles::class)->only(BrandMediaIds::exclude(Media::query()->whereIn('id', $this->pickerSelected)))->count();
        // what else stayed: with media.delete.any there is no such reason
        $others = MediaDeleteRights::any() ? 0 : Media::query()->whereIn('id', $this->pickerSelected)->count() - $brand - $documents;
        $this->pickerSelected = [];
        $kept = array_filter([
            $brand > 0 ? __('media.lib.ask_trash_kept_brand', ['n' => $brand]) : '',
            $documents > 0 ? MediaDeleteRights::documentsKept($documents, (string) $documents) : '',
            $others > 0 ? __($gone->isEmpty() && $brand + $documents === 0 ? 'media.lib.trash_none_mine' : 'media.lib.ask_trash_kept', ['n' => $others]) : '',
        ]);
        if ($kept !== []) {
            // its own key: «media-status» lights the detail panel's «Đã lưu» tick, which this is not
            session()->flash('media-notice', implode("\n", $kept));
        }
    }

    /*
    |------------------------------------------------------------------------
    | Trash actions (onlyTrashed) — restore / permanent purge
    |------------------------------------------------------------------------
    | Restore is gated to the delete rights (same as sending to trash); deleting for
    | good — a selection or the whole Trash — is the website admin's media.purge.
    | Purge goes through PurgeMedia: per-instance so MediaObserver fires (drops
    | attachments + the R2 object), and the storage totals go down with it.
    */

    public function restorePickerSelection(): void
    {
        abort_unless(MediaDeleteRights::some(), 403);
        $this->forceRender(); // the host may show a file that comes back

        // restore() clears deleted_at → the row returns to its original folder (folder_id was
        // kept; if that folder was itself deleted the FK already SET NULL it to the root view).
        // With media.delete.own only what this person put in the Trash comes back out.
        app(TrashMedia::class)->restore(MediaDeleteRights::restorable(Media::onlyTrashed()->whereIn('id', $this->pickerSelected))->get());
        $this->pickerSelected = [];
        session()->flash('media-status', __('media.picker_trash_restored'));
    }

    public function purgePickerSelection(): void
    {
        abort_unless(Gate::allows('media.purge'), 403);
        app(SupportSession::class)->forbid();   // support staff never delete a member's files for good
        $this->forceRender(); // the host may show a file that goes

        app(PurgeMedia::class)->handle(Media::onlyTrashed()->whereIn('id', $this->pickerSelected)->get());
        // the website's brand images stay in the Trash (PurgeMedia): the message says how many, and why
        $brand = Media::onlyTrashed()->whereIn('id', $this->pickerSelected)->whereIn('id', BrandMediaIds::query())->count();
        $this->pickerSelected = [];
        session()->flash('media-status', $this->pickerPurgedMessage($brand));
    }

    public function emptyPickerTrash(): void
    {
        abort_unless(Gate::allows('media.purge'), 403);
        app(SupportSession::class)->forbid();   // support staff never delete a member's files for good
        $this->forceRender(); // the host may show a file that goes

        app(PurgeMedia::class)->purgeAll(Media::onlyTrashed()); // a page at a time: a whole Trash is never loaded at once
        // a brand image left there means the Trash is not empty: never «Đã đổ sạch»
        $brand = Media::onlyTrashed()->whereIn('id', BrandMediaIds::query())->count();
        $this->pickerSelected = [];
        session()->flash('media-status', $brand > 0 ? $this->pickerPurgedMessage($brand) : __('media.picker_trash_emptied'));
    }

    /** «Đã xóa vĩnh viễn.», plus how many brand images stayed in the Trash and why when some did. */
    private function pickerPurgedMessage(int $brandKept): string
    {
        $said = __('media.picker_trash_purged');

        return $brandKept > 0 ? $said.' '.__('media.lib.purge_kept_brand', ['n' => $brandKept]) : $said;
    }

    /** Move the selection into a folder (null = back to the root "Tất cả ảnh" view). */
    public function pickerBulkMove(?int $folderId): void
    {
        abort_unless(Gate::allows('media.upload'), 403);
        $this->forceRender(); // a host listing files by folder redraws too

        $target = $folderId === null ? null : MediaFolder::query()->whereKey($folderId)->first()?->id;
        if ($folderId !== null && $target === null) {
            return; // foreign/vanished folder — never a cross-site write
        }

        Media::query()->whereIn('id', $this->pickerSelected)->update(['folder_id' => $target]);
        $this->pickerSelected = [];
    }

    /** Typing the name re-derives the slug preview — until the admin hand-edits it (pencil). */
    public function updatedPickerNewFolderName(): void
    {
        if ($this->pickerNewFolderSlugEdited) {
            return;
        }
        $suggested = (new MediaFolder)->suggestSlugBase(trim($this->pickerNewFolderName));
        $this->pickerNewFolderSlug = trim($this->pickerNewFolderName) === '' ? '' : $suggested['slug'];
        $this->pickerNewFolderSlugFallback = $suggested['fallback'];
    }

    /** Opening the slug field (pencil) freezes auto-derivation; the admin owns it from here. */
    public function editPickerFolderSlug(): void
    {
        $this->pickerNewFolderSlugEdited = true;
        $this->pickerNewFolderSlugFallback = false;
    }

    /** A new folder is the website admin's media.folders; moving files into one stays media.upload. */
    public function createPickerFolder(): void
    {
        abort_unless(Gate::allows('media.folders'), 403);

        $name = trim($this->pickerNewFolderName);
        if ($name === '' || mb_strlen($name) > 100) {
            $this->addError('pickerNewFolderName', __('media.picker_folder_name_required'));

            return;
        }

        // Hand-edited slug wins (sanitized to ASCII); otherwise derive from the name. uniqueSlug
        // forces the [a-z0-9-] shape and appends -2/-3… on a same-site collision — never an error.
        // A top-level folder, at the end of the top level, under the site's folder-list lock like
        // every folder write (the library's own form is where a sub-folder is made); the slug is
        // picked inside the lock so two people adding the same name at once get -2, not an error.
        $candidate = $this->pickerNewFolderSlugEdited ? $this->pickerNewFolderSlug : $name;
        $folder = DB::transaction(function () use ($name, $candidate): MediaFolder {
            MediaFolder::lockTree(app(CurrentSite::class)->id());
            $slug = (new MediaFolder)->uniqueSlug($candidate, $name);
            $maxPosition = MediaFolder::query()->whereNull('parent_id')->max('position');

            return MediaFolder::query()->create([
                'name' => $name,
                'slug' => $slug,
                'position' => (is_numeric($maxPosition) ? (int) $maxPosition : 0) + 1,
            ]);
        });

        $this->reset('pickerNewFolderOpen', 'pickerNewFolderName', 'pickerNewFolderSlug',
            'pickerNewFolderSlugEdited', 'pickerNewFolderSlugFallback');
        $this->pickerFolderId = $folder->id;
        $this->pickerPage = 1;
    }

    /**
     * Everything the picker modal renders, in one request-cached bundle (the Blade partial
     * reads $this->mediaPickerState). Empty shell while closed, so hidden modals cost nothing.
     *
     * @return array{open: bool, page?: LengthAwarePaginator<int, Media>, folders?: Collection<int, MediaFolder>, total?: int, formats?: array<int, string>, selectedPreview?: EloquentCollection<int, Media>, urls?: MediaUrlResolver, detail?: Media|null, detailUsages?: list<array{kind: string, role: string, label: string, url: string|null, sub?: string|null}>, detailMore?: array{gallery: int, description: int, cover: int, content: int}, detailUploader?: string|null, contentLocale?: string, trashTotal?: int, words?: array{insert: string, note: string}|null}
     */
    #[Computed]
    public function mediaPickerState(): array
    {
        // The modal is queried only while open; the manage page always shows its content.
        if (! $this->showImagePicker && ! $this->pickerManageMode) {
            return ['open' => false];
        }

        $page = $this->pickerQuery()->paginate(self::PICKER_PER_PAGE, ['*'], 'pickerPage', $this->pickerPage);
        if ($this->pickerPage > $page->lastPage()) {
            // A filter change / bulk delete shrank the set below the current page — snap back.
            $this->pickerPage = max(1, $page->lastPage());
            $page = $this->pickerQuery()->paginate(self::PICKER_PER_PAGE, ['*'], 'pickerPage', $this->pickerPage);
        }

        $formats = Media::query()->choosable()->select('mime')->distinct()->pluck('mime')
            ->map(fn (mixed $mime): string => is_string($mime) ? (Media::MIME_EXT_LABELS[$mime] ?? Str::after($mime, '/')) : '')
            ->filter(fn (string $ext): bool => $ext !== '')
            ->unique()->sort()->values()->all();

        $detail = $this->pickerDetailMedia($this->pickerDetailUlid, withFolder: true);
        $places = $detail === null ? ['listed' => [], 'more' => ['gallery' => 0, 'description' => 0, 'cover' => 0, 'content' => 0]] : app(MediaUsageLocator::class)->placesOf($detail, $this->pickerContentLocale());
        $uploaderName = null;
        if ($detail?->created_by !== null) {
            $uploaderName = SitePersonName::named([$detail->created_by], $detail->site_id)[$detail->created_by] ?? SitePersonName::left();
        }

        return [
            'open' => true,
            'page' => $page,
            'folders' => self::pickerFolders(),
            'total' => Media::query()->choosable()->count(),
            'formats' => $formats,
            'selectedPreview' => Media::query()->whereIn('id', array_slice($this->pickerSelected, 0, 3))->get(),
            'urls' => app(MediaUrlResolver::class),
            'detail' => $detail,
            'detailUsages' => $places['listed'],
            'detailMore' => $places['more'],
            'detailUploader' => $uploaderName,
            'contentLocale' => $this->pickerContentLocale(),
            'trashTotal' => MediaDeleteRights::some() ? MediaDeleteRights::visibleTrash(Media::onlyTrashed())->count() : 0,
            'words' => $this->imagePickerMode === 'single' ? $this->singlePickWords() : null,
        ];
    }

    /**
     * The folders in tree order (each top-level folder, then its sub-folders), each with
     * media_count = its files and, for a top-level folder, its sub-folders' files too.
     *
     * @return Collection<int, MediaFolder>
     */
    private static function pickerFolders(): Collection
    {
        $all = MediaFolder::query()->withCount(['media' => fn (Builder $query) => $query->where('mime', '<>', SvgIconCheck::MIME)])->orderBy('position')->orderBy('name')->orderBy('id')->get();
        $kidsN = [];
        foreach ($all as $f) {
            if ($f->parent_id !== null) {
                $kidsN[$f->parent_id] = ($kidsN[$f->parent_id] ?? 0) + Cast::int($f->getAttribute('media_count'));
            }
        }
        foreach ($all as $f) {
            if (isset($kidsN[$f->id])) {
                $f->setAttribute('media_count', Cast::int($f->getAttribute('media_count')) + $kidsN[$f->id]);
            }
        }

        return MediaFolder::inTreeOrder($all);
    }

    /**
     * The filtered/sorted library query — folder ∧ type ∧ format ∧ search, then one sort.
     *
     * @return Builder<Media>
     */
    protected function pickerQuery(): Builder
    {
        // Trash view: onlyTrashed, flat (no folder), newest-binned first — a distinct surface.
        if ($this->pickerTrash) {
            // Defence in depth behind the locked property: the trash list is a delete-right surface,
            // and with media.delete.own it holds only this person's own files.
            abort_unless(MediaDeleteRights::some(), 403);

            $query = MediaDeleteRights::visibleTrash(Media::onlyTrashed());
            $term = trim($this->pickerSearch);
            if ($term !== '') {
                $query->where('original_filename', 'ilike', '%'.addcslashes($term, '%_\\').'%');
            }

            return $query->orderByDesc('deleted_at')->orderByDesc('id');
        }

        $query = Media::query()->choosable(); // an SVG is only ever a contact channel's icon

        if ($this->pickerFolderId !== null) {
            // a folder holds its sub-folders' files too, as in the library
            // the ids first, then one IN list: an OR with a sub-select cannot use the folder index
            $query->whereIn('folder_id', [$this->pickerFolderId,
                ...MediaFolder::query()->where('parent_id', $this->pickerFolderId)->pluck('id')->map(fn (mixed $id): int => Cast::int($id))->all()]);
        }

        match ($this->pickerType) {
            'image' => $query->where('mime', 'like', 'image/%'),
            'video' => $query->where('mime', 'like', 'video/%'),
            'audio' => $query->where('mime', 'like', 'audio/%'),
            'doc' => $query->where('mime', 'like', 'application/%'),
            'used' => app(MediaUsageLocator::class)->constrain($query, true, liveOwners: true),
            'unused' => app(MediaUsageLocator::class)->constrain($query, false, liveOwners: true),
            default => null,
        };

        if ($this->pickerFormat !== 'all') {
            $mimes = array_keys(Media::MIME_EXT_LABELS, $this->pickerFormat, true);
            $mimes === []
                ? $query->where('mime', 'like', '%/'.$this->pickerFormat) // unmapped ext (built from real data)
                : $query->whereIn('mime', $mimes);
        }

        $term = trim($this->pickerSearch);
        if ($term !== '') {
            $query->where('original_filename', 'ilike', '%'.addcslashes($term, '%_\\').'%');
        }

        return match ($this->pickerSort) {
            'oldest' => $query->orderBy('created_at')->orderBy('id'),
            'nameAsc' => $query->orderBy('original_filename'),
            'nameDesc' => $query->orderByDesc('original_filename'),
            'sizeDesc' => $query->orderByDesc('size'),
            'sizeAsc' => $query->orderBy('size'),
            'ext' => $query->orderBy('mime')->orderBy('original_filename'),
            default => $query->orderByDesc('created_at')->orderByDesc('id'),
        };
    }
}
