<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Concerns;

use App\Modules\Admin\Support\Entries\DocumentFileLabel;
use App\Modules\Admin\Support\Entries\PostCategoryChoices;
use App\Modules\Admin\Support\LangBar;
use App\Modules\Admin\Support\Locales;
use App\Modules\Admin\Support\SectionWords;
use App\Modules\Cms\Actions\SaveLegalDocument;
use App\Modules\Cms\Data\LegalDocumentData;
use App\Modules\Cms\Enums\EntryStatus;
use App\Modules\Cms\Enums\LegalDocumentValidity;
use App\Modules\Cms\Exceptions\DuplicateLegalDocumentException;
use App\Modules\Cms\Exceptions\IncompleteLegalDocumentException;
use App\Modules\Cms\Exceptions\LegalDocumentRejectedException;
use App\Modules\Cms\Models\Entry;
use App\Modules\Cms\Models\LegalDocumentDetail;
use App\Modules\Cms\Queries\LegalDocumentList;
use App\Modules\Cms\Support\DocumentLibrary;
use App\Modules\Cms\Support\LegalDocumentFiles;
use App\Modules\Cms\Support\LegalDocumentPublication;
use App\Modules\Cms\Support\LegalDocumentSection;
use App\Modules\Cms\Support\SectionWrites;
use App\Modules\Media\Models\Media;
use App\Modules\Shared\Support\Bytes;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use App\Modules\Workflow\Models\WorkflowState;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;

/**
 * «Thông tin văn bản» and «Tệp văn bản» in the post editor (board 07): the facts and the files of an
 * official document, drawn while the post's main category lies in the «Văn bản» section and the website
 * has that section.
 *
 * They are saved with the post, in one transaction (SaveLegalDocument, LegalDocumentFiles): refused, the
 * post is not written either, the form keeps what was typed and says why beside the box. They are written
 * only when this form changed them, so a save of the text never puts old facts over newer ones. Facts
 * changed here and by somebody else since wait for the member's answer ($legalNewer): the card shows both
 * versions, a save the member asked for is refused until one is chosen, and a draft saving itself stores the
 * text without them.
 *
 * One value for every language: like the cover they are changed in the website's default language only.
 *
 * A post of the document library (DocumentLibrary) has the files' half alone, as «Tệp tài liệu»: one file,
 * where a second takes the place of the first (LegalDocumentFiles::attachOne). It has no facts of its own:
 * those kept from a time in «Văn bản» are neither shown, compared nor written there.
 *
 * A live post whose edits wait for approval keeps its facts and files as they are: a pending change does not
 * hold them, and writing them at once would go round the approval.
 */
trait EditsLegalDocument
{
    public string $legalNumber = '';

    /** The day issued and the day in force (Y-m-d), '' for none. */
    public string $legalIssued = '';

    public string $legalEffective = '';

    public string $legalIssuer = '';

    /** A LegalDocumentValidity value. */
    public string $legalValidity = 'in_force';

    /**
     * The ulids of the document's files, the main one first. Changed by the card's own buttons only.
     *
     * @var list<string>
     */
    #[Locked]
    public array $legalFiles = [];

    /**
     * The facts and files as this form read or last wrote them: what a change is measured against.
     *
     * @var array<string, string|list<string>>
     */
    #[Locked]
    public array $legalLoaded = [];

    /**
     * The file just taken off, for «Hoàn tác»: its name, and the files as they were before. The offer outlives
     * a save by itself, and ends with one the member presses.
     *
     * @var array{name: string, files?: list<string>}|null
     */
    #[Locked]
    public ?array $legalUndo = null;

    /** The member asked to publish: what is still missing is marked until it is filled in. */
    #[Locked]
    public bool $legalTried = false;

    /**
     * The other document that already has this number: the sentence, and where to open it when this member may.
     *
     * @var array{text: string, url: string|null, trash: bool}|null
     */
    #[Locked]
    public ?array $legalClash = null;

    /**
     * Somebody else changed the facts or files after this form read them, and they were changed here too: what
     * was found stored, and what the member had typed once they took that version (null: not answered yet).
     *
     * @var array{theirs: array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>}, mine: array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>}|null}|null
     */
    #[Locked]
    public ?array $legalNewer = null;

    /**
     * What the save under way found stored in the place of what this form read: the form is put back as it was
     * when a save is refused, so it is noted beside it.
     *
     * @var array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>}|null
     */
    private ?array $legalFound = null;

    /** What the open picker is for: `add`, or the ulid of the file to replace. */
    #[Locked]
    public string $legalPick = '';

    /** The opening of the picker (pickerOpens) $legalPick belongs to: a later opening is somebody else's. */
    #[Locked]
    public int $legalPickAt = 0;

    /** The most issuers suggested. */
    private const int LEGAL_ISSUERS = 50;

    /** The form's fields of the two cards and the fact each holds. */
    private const array LEGAL_FIELDS = ['legalNumber' => 'number', 'legalIssued' => 'issued', 'legalEffective' => 'effective', 'legalIssuer' => 'issuer', 'legalValidity' => 'validity', 'legalFiles' => 'files'];

    /** Each box and the id of its field, in the order they are asked. */
    private const array LEGAL_BOXES = ['type' => 'entry-legal-type', 'number' => 'entry-legal-number', 'issued_on' => 'entry-legal-issued', 'issuer' => 'entry-legal-issuer', 'summary' => 'entry-title'];

    /**
     * «Loại văn bản»: the document's type is the post's main category; '' puts it back to the section's own
     * one. Answers the type the post has now, so a refused pick does not stay in the list.
     */
    public function setLegalType(string $ulid): string
    {
        $this->authorizeEditing();
        $choices = $this->choices();
        abort_unless($this->legalShown(), 404);
        $this->legalFocus('entry-legal-type');   // the list is drawn anew with the type it holds
        $rest = array_slice($this->categoryIds, 1);
        if ($ulid === '') {
            $root = $choices->rootOf($this->sectionKey);
            $this->categoriesChanged($choices, $root !== null ? [$root, ...$rest] : $rest);

            return $this->legalType($choices);
        }
        $id = $choices->idOf($ulid);
        abort_unless($id !== null && ! $choices->isSectionRoot($id) && $this->ownCategory($choices, $id), 404);
        if (! $this->refuseFiling($choices, $id)) {
            $this->categoriesChanged($choices, [$id, ...array_values(array_filter($rest, static fn (int $at): bool => $at !== $id))]);
        }

        return $this->legalType($choices);
    }

    /** The document's type by its key, '' while the post has only the section's own category. */
    private function legalType(PostCategoryChoices $choices): string
    {
        return $this->categoryId !== null && ! $choices->isSectionRoot($this->categoryId) ? $choices->ulidOf($this->categoryId) ?? '' : '';
    }

    /** A box was left: say at once a day that cannot be, and a number another document already has. */
    public function checkLegal(): void
    {
        $this->authorizeEditing();
        if (! $this->legalShown() || $this->legalWhy() !== null) {
            return;
        }
        $this->tidyLegal();
        $this->resetErrorBag(['legalNumber', 'legalIssued', 'legalEffective', 'legalIssuer', 'legalValidity']);
        $this->legalClash = null;
        $errors = $this->legalErrors();
        foreach ($errors as $box => $why) {
            $this->addError($box, $why);
        }
        if ($errors === [] && $this->legalChanged()) {
            $entry = $this->ulid !== null ? $this->resolveOrFail($this->ulid) : null;
            $clash = app(SaveLegalDocument::class)->clashOf($this->legalData(), $entry);
            if ($clash !== null) {
                $this->legalClash = $this->clashShown($clash);
            }
        }
    }

    /**
     * The issuers this website already wrote, for the suggestions: read when the box is first used.
     *
     * @return list<string>
     */
    #[Renderless]
    public function legalIssuerNames(): array
    {
        $this->authorizeEditing();

        return $this->legalShown() ? app(LegalDocumentList::class)->issuers(self::LEGAL_ISSUERS) : [];
    }

    /**
     * «Tải tệp văn bản lên» / «Thêm phụ lục» ($replace '') and «Thay tệp» (the file's ulid): the shared
     * picker, on its upload for who may add files.
     */
    public function openLegalPicker(string $replace = ''): void
    {
        $this->authorizeEditing();
        abort_unless(Gate::allows('media.view'), 403);
        if ($this->legalFilesHeld()) {
            return;
        }
        if ($this->libraryShown()) {
            $replace = '';   // its one file: whatever is picked takes its place
        }
        abort_unless($replace === '' || in_array($replace, $this->legalFiles, true), 404);
        if ($replace === '' && ! $this->libraryShown() && count($this->legalFiles) >= LegalDocumentFiles::MAX_FILES) {
            $this->addError('legalFiles', Cast::string(__('legal_documents.too_many_files')));

            return;
        }
        $this->blockImagePickerPath = '';   // the pick is the document's, not a block's
        $this->openImagePicker('single');
        $this->pickerType = 'all';
        $this->legalPick = $replace === '' ? 'add' : $replace;
        $this->legalPickAt = $this->pickerOpens;
        if (Gate::allows('media.upload')) {
            $this->setPickerTab('upload');
            $this->openPickerSource('device');
        }
    }

    /** «Đặt làm tệp chính»: the file goes first, the others keep their order. */
    public function makeMainLegalFile(string $ulid): void
    {
        $this->authorizeEditing();
        if ($this->legalFilesHeld() || ! in_array($ulid, $this->legalFiles, true)) {
            return;
        }
        $this->legalFiles = [$ulid, ...array_values(array_diff($this->legalFiles, [$ulid]))];
        $this->legalUndo = null;
        $this->legalFocus($this->legalFilesSpot());
    }

    /**
     * «Bỏ»: the file leaves the document (stored so with the next save; it stays in the library). A post of the
     * document library has no other file then: annexes from its time in «Văn bản», which its card does not
     * show, do not take the place of the one taken off.
     */
    public function dropLegalFile(string $ulid): void
    {
        $this->authorizeEditing();
        if ($this->legalFilesHeld() || ! in_array($ulid, $this->legalFiles, true)) {
            return;
        }
        $this->legalUndo = ['name' => $this->legalFileRow($ulid)?->downloadName() ?? '', 'files' => $this->legalFiles];
        $this->legalFiles = $this->libraryShown() ? [] : array_values(array_diff($this->legalFiles, [$ulid]));
        $this->resetErrorBag('legalFiles');
        $this->legalFocus('entry-legal-undo');
    }

    /** «Hoàn tác»: the files as they were before «Bỏ». Every other change of the files ends the offer, and so does a save the member presses. */
    public function undoLegalFile(): void
    {
        $this->authorizeEditing();
        $undo = $this->legalUndo;
        if ($undo === null || $this->legalFilesHeld()) {
            return;
        }
        $this->legalUndo = null;
        if (! isset($undo['files'])) {
            return;   // an offer kept by a form opened before the list was part of it
        }
        $this->legalFiles = $undo['files'];
        $this->legalFocus($this->legalFilesSpot());
    }

    /** What the offer of «Hoàn tác» says: whether the file is only off this form, or off the stored document too (a draft that saved by itself). Null without an offer. */
    private function legalDropped(): ?string
    {
        if ($this->legalUndo === null) {
            return null;
        }
        $stored = $this->loadedLegal()['files'];
        $waits = array_intersect(array_diff($this->legalUndo['files'] ?? $stored, $this->legalFiles), $stored) !== [];

        return Cast::string(__($waits ? 'legal_documents.ed.dropped' : 'legal_documents.ed.dropped_saved', ['name' => $this->legalUndo['name']]));
    }

    /** Where the focus goes after a change of the files or a refusal about them: the button that adds one (the library's, that picks its file), or the card's name while that button is locked or not drawn. */
    private function legalFilesSpot(): string
    {
        return $this->legalFilesRead() || (! $this->libraryShown() && count($this->legalFiles) >= LegalDocumentFiles::MAX_FILES) || ! Gate::allows('media.view') ? 'entry-legal-files-h' : 'entry-legal-add';
    }

    /** Whether the files are only read here, as legalCard() and libraryCard() draw them: no button that changes them stands. */
    private function legalFilesRead(): bool
    {
        return $this->legalWhy() !== null || $this->editsHeldBack() || $this->scheduleLocked();
    }

    /** Whether the open picker was opened for a file of the document. */
    private function legalPicking(): bool
    {
        return $this->legalPick !== '' && $this->legalPickAt === $this->pickerOpens;
    }

    /** The file picked for the document: added, or in the place of the one it replaces. */
    private function pickedLegalFile(Media $media): void
    {
        $this->authorizeEditing();
        abort_unless(Gate::allows('media.view'), 403);
        $for = $this->legalPick;
        $this->legalPick = '';
        if ($this->legalFilesHeld()) {
            return;
        }
        $this->resetErrorBag('legalFiles');
        $one = $this->libraryShown();
        $why = match (true) {
            ! in_array($media->mime, LegalDocumentFiles::MIMES, true) => 'type',
            $media->size > LegalDocumentFiles::MAX_BYTES => 'size',
            ! $one && $for !== $media->ulid && in_array($media->ulid, $this->legalFiles, true) => 'twice',
            default => null,
        };
        if ($why !== null) {
            $this->addError('legalFiles', $this->docWords('ed.file_'.$why, ['name' => $media->downloadName(), 'size' => Bytes::size($media->size)]));
            $this->legalFocus($this->legalFilesSpot());

            return;
        }
        $files = $this->legalFiles;
        $at = array_search($for, $files, true);
        if ($one) {
            $files = [$media->ulid];
        } elseif (is_int($at)) {
            $files[$at] = $media->ulid;
        } elseif (count($files) < LegalDocumentFiles::MAX_FILES) {
            $files[] = $media->ulid;
        }
        $this->legalFiles = $files;
        $this->legalUndo = null;
        $this->legalFocus($this->legalFilesSpot());
    }

    /**
     * «Lấy bản mới»: the boxes and files take what is stored now. What was typed stays written in the card, and
     * «Hoàn tác» puts it back (keepMyLegal), until a save the member presses or a still newer version, which asks
     * anew about what is in the boxes then. Nothing is stored, and the post's text is left as typed.
     */
    public function takeNewerLegal(): void
    {
        $this->authorizeEditing();
        if ($this->legalNewer === null || $this->ulid === null || ! $this->docShown() || $this->legalWhy() !== null) {
            return;
        }
        $mine = $this->legalNewer['mine'] ?? $this->typedLegal();
        $stored = $this->storedLegal($this->resolveOrFail($this->ulid));
        $this->takeLegal($stored);
        $this->legalNewer = ['theirs' => $stored, 'mine' => $mine];
        $this->legalAnswered();
    }

    /**
     * «Giữ bản của tôi», or «Hoàn tác» after «Lấy bản mới»: what the member typed is in the boxes, and the next
     * save writes it over exactly the version the card showed; a newer one asks again.
     */
    public function keepMyLegal(): void
    {
        $this->authorizeEditing();
        $newer = $this->legalNewer;
        if ($newer === null || ! $this->docShown() || $this->legalWhy() !== null) {
            return;
        }
        $mine = $newer['mine'] ?? $this->typedLegal();
        if ($newer['mine'] === null) {
            $this->takeLegal($newer['theirs']);   // taken already: the form knows what is stored, its own saves since included
        }
        $this->fillLegal($mine);
        $this->legalNewer = null;
        $this->legalAnswered();
    }

    /** The question answered: its refusal goes, and the focus leaves the button that is no longer there. */
    private function legalAnswered(): void
    {
        $this->resetErrorBag(['workflow', 'legalFiles', 'legalNumber', 'legalIssued', 'legalEffective', 'legalIssuer', 'legalValidity']);
        $this->saveFailed = false;
        $this->legalClash = null;
        $this->legalUndo = null;
        $this->legalFocus($this->docCardId());
    }

    /** Read the facts and files of the post the form opens; a post outside the two sections reads nothing. */
    private function loadLegal(?Entry $entry): void
    {
        $this->legalUndo = null;
        $this->legalClash = null;
        $this->legalTried = false;
        $this->legalPick = '';
        $this->legalNewer = null;
        $this->takeLegal($entry !== null && $this->docShown() ? $this->storedLegal($entry) : self::blankLegal());
    }

    /**
     * The form holds $facts as stored: nothing of them counts as unsaved.
     *
     * @param  array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>}  $facts
     */
    private function takeLegal(array $facts): void
    {
        $this->fillLegal($facts);
        $this->legalLoaded = $facts;
        $this->countLegalFrom($facts);
    }

    /** @param  array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>}  $facts */
    private function fillLegal(array $facts): void
    {
        $this->legalNumber = $facts['number'];
        $this->legalIssued = $facts['issued'];
        $this->legalEffective = $facts['effective'];
        $this->legalIssuer = $facts['issuer'];
        $this->legalValidity = $facts['validity'];
        $this->legalFiles = $facts['files'];
    }

    /**
     * Unsaved changes of the cards are counted against $facts, written as Editor::tracked() writes them.
     *
     * @param  array<string, string|list<string>>  $facts
     */
    private function countLegalFrom(array $facts): void
    {
        foreach (self::LEGAL_FIELDS as $field => $fact) {
            $value = $facts[$fact] ?? '';
            $this->saved[$field] = is_array($value) ? (string) json_encode($value) : $value;
        }
    }

    /** Whether the card asks which version to use. */
    private function legalAsked(): bool
    {
        return $this->legalNewer !== null && $this->legalNewer['mine'] === null;
    }

    /** After a save that stored the text alone: the facts waiting for the member's answer still count as unsaved. */
    private function countLegalWaiting(): void
    {
        if ($this->legalAsked()) {
            $this->countLegalFrom($this->legalLoaded === [] ? self::blankLegal() : $this->legalLoaded);
        }
    }

    /** How many unsaved changes wait for the member's answer: a save by itself cannot store them, so they start none. */
    private function legalWaiting(): int
    {
        if (! $this->legalAsked()) {
            return 0;
        }
        $now = $this->tracked();

        return count(array_filter(array_keys(self::LEGAL_FIELDS), fn (string $field): bool => ($this->saved[$field] ?? '') !== $now[$field]));
    }

    /** A save by itself puts back the messages shown before it; the files are judged by the save alone, so what it refuses of them is said. */
    private function sayLegalFiles(ValidationException $refused): void
    {
        $why = $refused->validator->errors()->first('legalFiles');
        if ($why !== '') {
            $this->resetErrorBag('legalFiles');
            $this->addError('legalFiles', $why);
        }
    }

    /** @return array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>} */
    private static function blankLegal(): array
    {
        return ['number' => '', 'issued' => '', 'effective' => '', 'issuer' => '', 'validity' => LegalDocumentValidity::InForce->value, 'files' => []];
    }

    /** @return array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>} */
    private function storedLegal(Entry $entry): array
    {
        if ($this->libraryShown()) {
            return $this->withFile(array_column(app(LegalDocumentFiles::class)->of([$entry->id])[$entry->id] ?? [], 'ulid'));
        }
        $facts = LegalDocumentDetail::query()->find($entry->id);

        return [
            'number' => $facts->doc_number ?? '',
            'issued' => $facts?->issued_on?->toDateString() ?? '',
            'effective' => $facts?->effective_on?->toDateString() ?? '',
            'issuer' => $facts->issuer ?? '',
            'validity' => ($facts->validity ?? LegalDocumentValidity::InForce)->value,
            'files' => array_column(app(LegalDocumentFiles::class)->of([$entry->id])[$entry->id] ?? [], 'ulid'),
        ];
    }

    /** @return array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>} */
    private function typedLegal(): array
    {
        if ($this->libraryShown()) {
            return $this->withFile($this->legalFiles);
        }

        return [
            'number' => LegalDocumentData::normalized($this->legalNumber),
            'issued' => $this->legalIssued,
            'effective' => $this->legalEffective,
            'issuer' => LegalDocumentData::normalized($this->legalIssuer),
            'validity' => $this->legalValidity,
            'files' => $this->legalFiles,
        ];
    }

    /** Whether this form holds other facts or files than it read. */
    private function legalChanged(): bool
    {
        return $this->typedLegal() !== $this->loadedLegal();
    }

    /** @return array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>} what this form read or last wrote, as the section it is in holds it */
    private function loadedLegal(): array
    {
        /** @var array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>} $loaded */
        $loaded = $this->legalLoaded === [] ? self::blankLegal() : $this->legalLoaded;

        return $this->libraryShown() ? $this->withFile($loaded['files']) : $loaded;
    }

    /**
     * A post of the document library: its one file (the first of $files, when it was an official document with
     * annexes), and the facts as the form read them, so that only the file is ever a change.
     *
     * @param  list<string>  $files
     * @return array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>}
     */
    private function withFile(array $files): array
    {
        /** @var array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>} $loaded */
        $loaded = $this->legalLoaded === [] ? self::blankLegal() : $this->legalLoaded;

        return [...$loaded, 'files' => array_slice($files, 0, 1)];
    }

    /** Whether the form shows a document's files: an official document's, or the library's one. */
    private function docShown(): bool
    {
        return $this->legalShown() || $this->libraryShown();
    }

    /** Whether the post's main category as the form has it lies in the document library. */
    private function libraryShown(): bool
    {
        return $this->type === 'post' && $this->categoryId !== null
            && DocumentLibrary::is($this->sectionKeyOf($this->choices(), $this->categoryId));
    }

    /**
     * A sentence about the document (`legal_documents.<key>`), in the words of the library where it has its own.
     *
     * @param  array<string, string|int>  $replace
     */
    private function docWords(string $key, array $replace = []): string
    {
        return SectionWords::text($this->libraryShown() ? DocumentLibrary::KEY : null, 'legal_documents.'.$key, $replace);
    }

    /** The name of the card a refusal that has no box of its own leads to. */
    private function docCardId(): string
    {
        return $this->libraryShown() ? 'entry-legal-files-h' : 'entry-legal-h';
    }

    /**
     * Why the library's post may not be on the website as the form stands: the sentence for its card, by what the
     * member asked. In another language, where the file is only read, it names the version that chooses it.
     *
     * @param  bool  $unsaved  a scheduled document whose save was stopped, so what was typed is not stored either
     */
    private function noFileWords(bool $unsaved = false): string
    {
        $key = match ($this->status) {
            EntryStatus::Published->value => 'document_library.ed_live_no_file',
            EntryStatus::Scheduled->value => $unsaved ? 'document_library.ed_time_no_file' : 'document_library.ed_sched_no_file',   // no draft: the time it has stands
            default => 'document_library.ed_no_file',
        };

        return Cast::string($this->sharedLocked()
            ? __($key.'_lang', ['lang' => LangBar::name(app(SiteLocale::class)->default())])
            : __($key));
    }

    /**
     * The way from another language to the version where the file is chosen, with the words the unsaved-changes
     * dialog says for it: the default language's own link in the language bar. Null in that version.
     *
     * @return array{href: string, label: string, ask: array<string, string>}|null
     */
    private function legalSourceLink(): ?array
    {
        $source = null;
        $current = null;
        foreach ($this->langBar as $version) {
            $source = $version['source'] ? $version : $source;
            $current = $version['current'] ? $version : $current;
        }

        return ! $this->sharedLocked() || $source === null || $current === null ? null : [
            'href' => $source['href'],
            'label' => Cast::string(__('document_library.open_source', ['lang' => LangBar::name($source['code'])])),
            'ask' => LangBar::switchWords($current['label'], $source['label']),
        ];
    }

    /**
     * Whether the cards are drawn: the post's main category as the form has it lies in the section, and the
     * website has the section, or its plan lets its posts be read.
     */
    private function legalShown(): bool
    {
        if ($this->type !== 'post' || $this->categoryId === null
            || $this->sectionKeyOf($this->choices(), $this->categoryId) !== LegalDocumentSection::KEY) {
            return false;
        }

        return app(LegalDocumentSection::class)->enabled() || app(SectionWrites::class)->closed(LegalDocumentSection::KEY);
    }

    /** Why the facts and files are only read in this form, whatever the post's state, or null. */
    private function legalWhy(): ?string
    {
        if ($this->libraryShown()) {
            $closed = app(SectionWrites::class)->say(DocumentLibrary::KEY);
            if ($closed !== null) {
                return $closed;
            }
        } elseif (! app(LegalDocumentSection::class)->enabled() || app(SectionWrites::class)->closed(LegalDocumentSection::KEY)) {
            return app(SectionWrites::class)->say(LegalDocumentSection::KEY) ?? Cast::string(__('legal_documents.ed.off'));
        }

        return $this->sharedLocked()
            ? Cast::string(__('entries.ed.shared_guard', ['lang' => Locales::label(app(SiteLocale::class)->default())]))
            : null;
    }

    /** The file buttons' own gate: the cards are not drawn, or only read (said in a toast). */
    private function legalFilesHeld(): bool
    {
        if (! $this->docShown()) {
            return true;
        }
        $why = $this->legalWhy();
        if ($why !== null) {
            $this->dispatch('bs-toast', text: $why, stay: true, close: Cast::string(__('admin.close')));
        }

        return $why !== null;
    }

    private function tidyLegal(): void
    {
        $this->legalNumber = LegalDocumentData::normalized(PlainText::line($this->legalNumber));
        $this->legalIssuer = LegalDocumentData::normalized(PlainText::line($this->legalIssuer));
        $this->legalIssued = trim($this->legalIssued);
        $this->legalEffective = trim($this->legalEffective);
    }

    /**
     * What the table or the rules of the facts would refuse, by box.
     *
     * @return array<string, string>
     */
    private function legalErrors(): array
    {
        $errors = [];
        if (mb_strlen($this->legalNumber) > 100) {
            $errors['legalNumber'] = Cast::string(__('legal_documents.ed.too_long', ['max' => 100]));
        }
        if (mb_strlen($this->legalIssuer) > 255) {
            $errors['legalIssuer'] = Cast::string(__('legal_documents.ed.too_long', ['max' => 255]));
        }
        foreach (['legalIssued' => $this->legalIssued, 'legalEffective' => $this->legalEffective] as $box => $day) {
            if ($day !== '' && self::legalDay($day) === null) {
                $errors[$box] = Cast::string(__('legal_documents.ed.day_invalid'));
            }
        }
        if (! isset($errors['legalIssued']) && $this->legalIssued > $this->legalToday()) {
            $errors['legalIssued'] = Cast::string(__('legal_documents.ed.future'));
        }
        if (LegalDocumentValidity::tryFrom($this->legalValidity) === null) {
            $errors['legalValidity'] = Cast::string(__('legal_documents.ed.validity_invalid'));
        }

        return $errors;
    }

    private static function legalDay(string $day): ?CarbonImmutable
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $day, $part) !== 1 || (int) $part[1] < 1 || ! checkdate((int) $part[2], (int) $part[3], (int) $part[1])) {
            return null;
        }

        return CarbonImmutable::parse($day);
    }

    private function legalToday(): string
    {
        return app(SiteTime::class)->now()->toDateString();
    }

    private function legalData(): LegalDocumentData
    {
        return new LegalDocumentData(
            docNumber: $this->legalNumber,
            issuedOn: self::legalDay($this->legalIssued),
            issuer: $this->legalIssuer,
            effectiveOn: self::legalDay($this->legalEffective),
            validity: LegalDocumentValidity::tryFrom($this->legalValidity) ?? LegalDocumentValidity::InForce,
        );
    }

    /**
     * What the document still lacks to be on the website, as the form stands (LegalDocumentPublication::PARTS,
     * or its FILE for a post of the library: one no longer among the website's files is none).
     *
     * @return list<string>
     */
    private function legalMissing(): array
    {
        if ($this->libraryShown()) {
            // where the file is only read, the stored one counts: it may have been chosen since this form was opened
            $files = $this->sharedLocked() && $this->ulid !== null
                ? $this->storedLegal($this->resolveOrFail($this->ulid))['files'] : $this->legalFiles;

            return $this->legalMedia(array_slice($files, 0, 1))->isEmpty() ? [LegalDocumentPublication::FILE] : [];
        }
        $blank = [
            'type' => $this->categoryId === null || $this->choices()->isSectionRoot($this->categoryId),
            'number' => trim($this->legalNumber) === '',
            'issued_on' => $this->legalIssued === '',
            'issuer' => trim($this->legalIssuer) === '',
            'summary' => trim($this->title) === '',
        ];

        return array_keys(array_filter($blank));
    }

    /**
     * Stops a publish, a schedule or a send for approval of a document that is not complete, before anything
     * is saved: the card says what is missing, and the first of those boxes takes the focus.
     */
    private function legalUnready(): bool
    {
        if ($this->libraryShown()) {
            if (app(SectionWrites::class)->closed(DocumentLibrary::KEY) || $this->legalMissing() === []) {
                return false;
            }
            $this->authorizeEditing();
            $this->saveFailed = true;
            $this->resetErrorBag('legalFiles');
            $this->addError('legalFiles', $this->noFileWords());
            $this->legalFocus($this->legalFilesSpot());

            return true;
        }
        if (! $this->legalShown() || ! app(LegalDocumentSection::class)->enabled() || app(SectionWrites::class)->closed(LegalDocumentSection::KEY)
            || ($missing = $this->legalMissing()) === []) {
            return false;
        }
        $this->authorizeEditing();
        $this->legalTried = true;
        $this->saveFailed = true;
        $this->dispatch('bs-toast', text: Cast::string(__('legal_documents.ed.t_missing')));
        $this->legalFocus(self::LEGAL_BOXES[$missing[0]]);

        return true;
    }

    /** legalUnready() for a workflow step: only one that puts the post on the website asks for everything. */
    private function legalStepUnready(string $transition): bool
    {
        if (! $this->docShown() || $this->legalMissing() === []) {
            return false;
        }
        $workflow = $this->governingWorkflow();
        if ($workflow === null) {
            return false;
        }
        $to = $workflow->states()->whereIn('key', $workflow->transitions()->where('key', $transition)->pluck('to_state')->all())->first();

        return $to instanceof WorkflowState && $to->is_published && $this->legalUnready();
    }

    /**
     * Runs a save ($save stores all of it or nothing: Editor::savedWhole) of a post whose cards are drawn: what
     * the cards cannot store is refused before it, and what refuses it on the way is said beside its box. $quiet:
     * a save by itself takes no focus.
     *
     * @param  Closure(): ?Entry  $save
     *
     * @throws ValidationException
     * @throws ModelNotFoundException the post went to the Trash or was deleted meanwhile
     */
    private function savingLegal(Closure $save, bool $quiet): ?Entry
    {
        if (! $this->docShown()) {
            return $save();
        }
        $this->tidyLegal();
        if ($this->legalChanged()) {
            $why = $this->legalWhy();
            $errors = $why !== null ? ['workflow' => $why] : ($this->legalShown() ? $this->legalErrors() : []);
            if ($errors !== []) {
                $this->refuseLegal($errors, $quiet);
            }
        }

        try {
            $entry = $save();
        } catch (DuplicateLegalDocumentException|LegalDocumentRejectedException|ValidationException $refused) {
            $this->saveFailed = true;
            if ($this->legalFound !== null) {
                $this->legalNewer = ['theirs' => $this->legalFound, 'mine' => null];
            }
            if ($refused instanceof DuplicateLegalDocumentException) {
                $this->legalClash = $this->clashShown($refused);
                $this->refuseLegal(['legalNumber' => $refused->userMessage()], $quiet);
            }
            if ($refused instanceof LegalDocumentRejectedException) {
                $this->refuseLegal(match ($refused->reason) {
                    'issued_in_future' => ['legalIssued' => Cast::string(__('legal_documents.ed.future'))],
                    'off', 'not_in_section' => ['workflow' => $this->docWords('ed.'.$refused->reason)],
                    default => ['legalFiles' => $this->docWords($refused->reason)],
                }, $quiet);
            }
            if ($refused instanceof IncompleteLegalDocumentException && $refused->lacksFile() && $this->libraryShown()) {
                $this->refuseLegal(['legalFiles' => $this->noFileWords()], $quiet);
            }
            if ($refused instanceof IncompleteLegalDocumentException) {
                $this->legalTried = true;
                if (! $quiet) {
                    $this->legalFocus(self::LEGAL_BOXES[$refused->missing[0] ?? 'number'] ?? 'entry-legal-number');
                }
            }

            throw $refused;
        } finally {
            $this->legalFound = null;
        }
        if ($entry !== null && ! $quiet) {
            $this->legalUndo = null;   // the member saved the files as they stand
            if (! $this->legalAsked()) {
                $this->legalNewer = null;   // the member saved with the version they took: what they typed before is let go
            }
        }

        return $entry;
    }

    /**
     * @param  array<string, string>  $errors
     *
     * @throws ValidationException
     */
    private function refuseLegal(array $errors, bool $quiet): never
    {
        $this->saveFailed = true;
        if (! $quiet) {
            $this->legalFocus(match (array_key_first($errors)) {
                'legalNumber' => 'entry-legal-number',
                'legalIssued' => 'entry-legal-issued',
                'legalEffective' => 'entry-legal-effective',
                'legalIssuer' => 'entry-legal-issuer',
                'legalValidity' => 'entry-legal-validity',
                'legalFiles' => $this->legalFilesSpot(),
                default => $this->docCardId(),
            });
        }

        throw ValidationException::withMessages($errors);
    }

    /**
     * The facts and files changed here are refused when the save goes into a pending change, which does not
     * hold them. $quiet: a save by itself takes no focus.
     *
     * @throws ValidationException
     */
    private function refuseHeldLegal(bool $quiet): void
    {
        if ($this->docShown() && $this->legalChanged()) {
            $this->refuseLegal(['workflow' => $this->docWords('ed.held')], $quiet);
        }
    }

    /**
     * Writes the post through $write together with its document, when this form changed the document: the facts
     * first (a live post is judged with them), the files once its category stands. A post made by this very
     * save ($new) is written first: it has no category yet for the member's limits to be judged by.
     * Facts somebody else changed since are never written over unseen: a save the member asked for is
     * refused, and one by itself ($quiet) stores the post without them; either way the card asks.
     *
     * @template T
     *
     * @param  Closure(): T  $write
     * @return T
     *
     * @throws ValidationException
     */
    private function writeWithLegal(Entry $entry, bool $new, bool $quiet, Closure $write): mixed
    {
        if (! $this->docShown() || ! $this->legalChanged()) {
            return $write();
        }
        $stored = $new ? null : $this->storedLegal($entry);
        if ($stored !== null && $stored === $this->typedLegal()) {
            // somebody else stored just what is typed here: nothing to write, nothing to ask
            $this->takeLegal($stored);
            if (! $quiet || $this->legalAsked()) {
                $this->legalNewer = null;
            }

            return $write();
        }
        if ($stored !== null && $stored !== $this->loadedLegal()) {
            $this->legalFound = $stored;
            if (! $quiet) {
                $this->refuseLegal(['workflow' => $this->docWords('ed.changed_since')], false);
            }
            $this->legalNewer = ['theirs' => $stored, 'mine' => null];

            return $write();
        }
        $files = $this->legalFiles;
        $written = null;
        $post = static function () use ($write, &$written): void {
            $written = $write();
        };
        if ($new) {
            $post();
            $post = null;
        }
        if ($this->libraryShown()) {
            app(LegalDocumentFiles::class)->attachOne($entry, $files[0] ?? null, $this->user(), $post);
        } else {
            app(SaveLegalDocument::class)->handle($entry, $this->legalData(), $this->user(), $post);
            app(LegalDocumentFiles::class)->sync($entry, $files, $this->user());
        }
        // as stored: an issuer already known here keeps its spelling
        $this->takeLegal($this->storedLegal($entry));
        $this->legalClash = null;
        $this->legalTried = false;
        if (! $quiet || $this->legalAsked()) {
            $this->legalNewer = null;   // a save by itself leaves what the member typed before in sight
        }

        /** @var T $written */
        return $written;
    }

    /**
     * The boxes kept on this device put back: only those the kept form had changed are in the copy
     * (admin-kept.js), so the others stay as stored now. The files are not among them.
     *
     * @param  array<array-key, mixed>  $kept
     */
    private function restoreKeptLegal(array $kept): void
    {
        if (! $this->legalShown() || $this->legalWhy() !== null) {
            return;
        }
        foreach (['legalNumber', 'legalIssued', 'legalEffective', 'legalIssuer', 'legalValidity'] as $box) {
            if (is_string($kept[$box] ?? null)) {
                $this->{$box} = $kept[$box];
            }
        }
        $this->tidyLegal();
    }

    /** @return array{text: string, url: string|null, trash: bool} */
    private function clashShown(DuplicateLegalDocumentException $clash): array
    {
        $other = $clash->otherEntryUlid !== null ? Entry::withTrashed()->where('ulid', $clash->otherEntryUlid)->first() : null;
        $url = null;
        if ($other !== null && Gate::allows($clash->otherInTrash ? 'restore' : 'update', $other)) {
            $url = $clash->otherInTrash
                ? route('admin.entries.index', ['section' => LegalDocumentSection::KEY, 'tab' => 'trash'])
                : route('admin.entries.edit', ['ulid' => $other->ulid]);
        }

        return ['text' => $clash->userMessage(), 'url' => $url, 'trash' => $clash->otherInTrash];
    }

    private function legalFileRow(string $ulid): ?Media
    {
        return Media::query()->where('ulid', $ulid)->first();
    }

    /**
     * Those of the files still in this website's library, by ulid.
     *
     * @param  list<string>  $ulids
     * @return Collection<array-key, Media>
     */
    private function legalMedia(array $ulids): Collection
    {
        return $ulids === [] ? new Collection : Media::query()->whereIn('ulid', $ulids)
            ->get(['id', 'site_id', 'ulid', 'slug', 'original_filename', 'mime', 'size', 'storage_key'])->keyBy('ulid');
    }

    /** Focus once the browser drew the answer. $id is one of this card's fixed ids. */
    private function legalFocus(string $id): void
    {
        $this->js('document.getElementById('.json_encode($id).')?.focus()');
    }

    /**
     * What the two cards draw, or null when they are not. $locked: the schedule locks the post for this member
     * (its band says why); $held: this member's edits go into a pending change.
     *
     * @return array{types: list<array{ulid: string, label: string}>, type: string, typeRead: bool, read: bool, why: string|null, today: string, missing: list<string>, missingText: string, newer: array{taken: bool, rows: list<array{label: string, mine: string, theirs: string}>}|null, effHint: string, validityHint: string, warn: string|null, files: list<array{ulid: string, name: string, kind: string, size: string}>, dropped: string|null, mayPick: bool}|null
     */
    private function legalCard(bool $locked, bool $held): ?array
    {
        if (! $this->legalShown()) {
            return null;
        }
        $choices = $this->choices();
        $why = $this->legalWhy() ?? ($held ? Cast::string(__('legal_documents.ed.held')) : null);
        $today = $this->legalToday();
        $missing = $this->legalTried ? $this->legalMissing() : [];
        $later = self::legalDay($this->legalEffective) !== null && $this->legalEffective > $today;
        $state = LegalDocumentValidity::tryFrom($this->legalValidity) ?? LegalDocumentValidity::InForce;

        return [
            'types' => $this->legalTypes($choices),
            'type' => $this->legalType($choices),
            'typeRead' => $locked || app(SectionWrites::class)->closed(LegalDocumentSection::KEY),
            'read' => $locked || $why !== null,
            'why' => $why,
            'today' => $today,
            'missing' => $missing,
            'missingText' => Cast::string(__('legal_documents.ed.missing', ['missing' => implode(', ', array_map(static fn (string $part): string => Cast::string(__('legal_documents.part_'.$part)), $missing))])),
            'newer' => $this->legalNewer === null ? null : [
                'taken' => ! $this->legalAsked(),
                'rows' => $this->legalRows($this->legalNewer['mine'] ?? $this->typedLegal(), $this->legalNewer['theirs']),
            ],
            'effHint' => Cast::string(__($this->legalEffective !== '' && $this->legalIssued !== '' && $this->legalEffective < $this->legalIssued ? 'legal_documents.ed.eff_before' : 'legal_documents.ed.eff_hint')),
            'validityHint' => $state === LegalDocumentValidity::InForce && $later
                ? Cast::string(__('legal_documents.ed.val_not_yet', ['date' => $this->dayName($this->legalEffective)]))
                : Cast::string(__('legal_documents.ed.val_'.$state->value)),
            'warn' => $state !== LegalDocumentValidity::InForce && $later
                ? Cast::string(__('legal_documents.ed.warn', ['state' => Cast::string(__('legal_documents.validity.'.$state->value))]))
                : null,
            'files' => $this->legalFileRows(),
            'dropped' => $this->legalDropped(),
            'mayPick' => Gate::allows('media.view'),
        ];
    }

    /**
     * What «Tệp tài liệu» draws for a post of the document library, or null; $locked and $held as in legalCard().
     *
     * @return array{read: bool, why: string|null, source: array{href: string, label: string, ask: array<string, string>}|null, newer: array{taken: bool, rows: list<array{label: string, mine: string, theirs: string}>}|null, files: list<array{ulid: string, name: string, kind: string, size: string}>, dropped: string|null, mayPick: bool}|null
     */
    private function libraryCard(bool $locked, bool $held): ?array
    {
        if (! $this->libraryShown()) {
            return null;
        }
        $why = $this->legalWhy() ?? ($held ? $this->docWords('ed.held') : null);

        return [
            'read' => $locked || $why !== null,
            'why' => $why,
            'newer' => $this->legalNewer === null ? null : [
                'taken' => ! $this->legalAsked(),
                'rows' => $this->legalRows($this->legalNewer['mine'] ?? $this->typedLegal(), $this->legalNewer['theirs']),
            ],
            'source' => $this->legalSourceLink(),
            'files' => array_slice($this->legalFileRows(), 0, 1),
            'dropped' => $this->legalDropped(),
            'mayPick' => Gate::allows('media.view'),
        ];
    }

    /**
     * What differs between the member's version and the one somebody else stored, as the card shows them.
     *
     * @param  array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>}  $mine
     * @param  array{number: string, issued: string, effective: string, issuer: string, validity: string, files: list<string>}  $theirs
     * @return list<array{label: string, mine: string, theirs: string}>
     */
    private function legalRows(array $mine, array $theirs): array
    {
        $files = $this->legalMedia(array_values(array_unique([...$mine['files'], ...$theirs['files']])));
        $empty = Cast::string(__('entries.ed.stale_empty'));
        $rows = [];
        foreach (self::LEGAL_FIELDS as $fact) {
            if ($mine[$fact] === $theirs[$fact]) {
                continue;
            }
            [$left, $right] = array_map(fn (string|array $value): string => match (true) {
                is_array($value) => implode(', ', array_map(static fn (string $ulid): string => $files->get($ulid)?->downloadName() ?? Cast::string(__('legal_documents.ed.file_gone')), $value)),
                $fact === 'validity' && LegalDocumentValidity::tryFrom($value) !== null => Cast::string(__('legal_documents.validity.'.$value)),
                in_array($fact, ['issued', 'effective'], true) && self::legalDay($value) !== null => $this->dayName($value),
                default => $value,
            }, [$mine[$fact], $theirs[$fact]]);
            $rows[] = ['label' => $this->docWords('ed.'.$fact), 'mine' => $left === '' ? $empty : $left, 'theirs' => $right === '' ? $empty : $right];
        }

        return $rows;
    }

    /**
     * The types the member may file the document under, and the one it has.
     *
     * @return list<array{ulid: string, label: string}>
     */
    private function legalTypes(PostCategoryChoices $choices): array
    {
        $types = [];
        /** @var list<array{ulid: string, label: string, depth: int, main: bool, locked: bool}> $rows */
        $rows = $this->categoryCard()['rows'] ?? [];
        foreach ($rows as $row) {
            $id = $choices->idOf($row['ulid']);
            if ($row['main'] || (! $row['locked'] && $id !== null && $choices->sectionOf($id) === LegalDocumentSection::KEY)) {
                $types[] = ['ulid' => $row['ulid'], 'label' => str_repeat("\u{2014} ", $row['depth']).$row['label']];
            }
        }

        return $types;
    }

    /**
     * The files as drawn, in one read; one no longer in the library has no name.
     *
     * @return list<array{ulid: string, name: string, kind: string, size: string}>
     */
    private function legalFileRows(): array
    {
        if ($this->legalFiles === []) {
            return [];
        }
        $found = $this->legalMedia($this->legalFiles);
        $rows = [];
        foreach ($this->legalFiles as $ulid) {
            $media = $found->get($ulid);
            $rows[] = [
                'ulid' => $ulid,
                'name' => $media?->downloadName() ?? Cast::string(__('legal_documents.ed.file_gone')),
                'kind' => DocumentFileLabel::kind($media?->mime),
                'size' => $media !== null ? Bytes::size($media->size) : '',
            ];
        }

        return $rows;
    }
}
