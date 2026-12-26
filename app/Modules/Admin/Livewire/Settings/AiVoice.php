<?php

declare(strict_types=1);

namespace App\Modules\Admin\Livewire\Settings;

use App\Modules\Admin\Livewire\Concerns\ShowsSettingsToast;
use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiSiteVoice;
use App\Modules\Admin\Support\Ai\AiVoiceRuns;
use App\Modules\Admin\Support\Ai\AiVoiceScreen;
use App\Modules\Admin\Support\Settings\DeleteWebsiteVoice;
use App\Modules\Admin\Support\Settings\LearnWebsiteVoice;
use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Admin\Support\Settings\SettingsWrite;
use App\Modules\Admin\Support\Settings\SetWebsiteVoice;
use App\Modules\Admin\Support\Settings\StopWebsiteVoiceLearning;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\PlainText;
use Closure;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Number;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Renderless;
use Livewire\Component;

/**
 * «Cài đặt › Văn phong thương hiệu»: how AI writes for the website (AiSiteVoice). A switch and up to ten short notes,
 * saved with the save bar; up to five source posts AI learns from, started at once by «Học lại» or by the picker; and
 * deleting all of it. A website that may not have AI write has no such page, unless something is stored: it is then
 * shown locked, and can still be deleted.
 *
 * The form keeps what it read (`saved`) beside what it shows. Every draw takes over what somebody else changed
 * meanwhile, except in a part changed here: an act that would write over such a change is refused once, and says so.
 * The browser sets none of the properties but the note being typed; the ulids it names go through
 * AiVoiceRuns::choose() before anything is kept, and the page holds no title but those AiVoiceScreen gives this member.
 *
 * @phpstan-type Form array{on: bool, notes: list<string>, sources: list<string>}
 */
#[Layout('admin::layouts.app')]
final class AiVoice extends Component
{
    use ShowsSettingsToast;

    /** The most posts the picker lists; past them a post is found by its name. */
    public const int LISTED = 60;

    #[Locked]
    public bool $on = true;

    /** @var list<string> */
    #[Locked]
    public array $notes = [];

    /** @var list<string> the ulids of the source posts */
    #[Locked]
    public array $sources = [];

    /** @var Form what the form was filled from */
    #[Locked]
    public array $saved = ['on' => true, 'notes' => [], 'sources' => []];

    /** The form was opened on a website that has no manner of writing yet. */
    #[Locked]
    public bool $writing = false;

    /** A note being typed, not on the form yet: a change like the others, taken along by a save. */
    public string $draft = '';

    /** What is wrong with the notes, as a sentence. */
    #[Locked]
    public string $noteError = '';

    /** What is wrong with the source posts, as a code: its sentence may name a post, so it is made at every draw. */
    #[Locked]
    public string $sourceError = '';

    /** The learning under way as it was last drawn, '' without one. */
    #[Locked]
    public string $run = '';

    public function boot(): void
    {
        // the livewire/update endpoint does not pass through the route's middleware
        abort_unless(Gate::allows('settings.manage'), 403);
    }

    public function mount(AiSiteVoice $voice): void
    {
        abort_if($this->refusal() !== null && $voice->stored() === null, 404);
        $this->load();
    }

    /** Open the form with nothing in it, to write notes. */
    public function write(): void
    {
        $this->writing = $this->refusal() === null;
    }

    public function toggle(): void
    {
        if ($this->refusal() === null) {
            $this->on = ! $this->on;
        }
    }

    /** One more note on the form. False: nothing was added, and the field keeps its text. */
    public function addNote(string $text): bool
    {
        $this->noteError = '';
        $text = PostText::clean($text);
        if ($this->refusal() !== null || ! PlainText::hasVisible($text) || in_array($text, $this->notes, true)) {
            return false;
        }
        $wrong = match (true) {
            count($this->notes) >= AiSiteVoice::NOTES => 'notes_too_many',
            mb_strlen($text) > AiSiteVoice::NOTE_CHARS => 'note_too_long',
            default => null,
        };
        if ($wrong !== null) {
            $this->noteError = AiVoiceScreen::sentence($wrong);

            return false;
        }
        $this->notes[] = $text;
        if (PostText::clean($this->draft) === $text) {
            $this->draft = '';   // not what was typed on meanwhile
        }

        return true;
    }

    /** @param  string  $key  noteKey() of the note */
    public function removeNote(string $key): void
    {
        if ($this->refusal() === null) {
            $this->notes = array_values(array_filter($this->notes, static fn (string $note): bool => self::noteKey($note) !== $key));
            $this->noteError = '';
        }
    }

    public function removeSource(string $ulid): void
    {
        if ($this->refusal() === null) {
            $this->sources = array_values(array_diff($this->sources, [$ulid]));
            $this->sourceError = '';
        }
    }

    public function save(): bool
    {
        if (PlainText::hasVisible($this->draft) && ! $this->addNote($this->draft) && $this->noteError !== '') {
            return false;
        }
        $refusal = $this->attempt(function (array $now): void {
            app(SetWebsiteVoice::class)->handle(
                $this->on === $this->saved['on'] ? $now['on'] : $this->on,
                $this->notes === $this->saved['notes'] ? $now['notes'] : $this->notes,
                $this->sources === $this->saved['sources'] ? null : $this->sources,
            );
        }, ['on', 'notes', 'sources']);
        if ($refusal !== null) {
            match (true) {
                str_starts_with($refusal->reason, 'note') => $this->noteError = AiVoiceScreen::refused($refusal),
                str_starts_with($refusal->reason, 'post') => $this->sourceError = $refusal->reason,
                default => $this->notify(AiVoiceScreen::refused($refusal), 'error'),
            };

            return false;
        }
        $this->writing = false;
        $this->load();
        $this->notify(AiVoiceScreen::done('saved'));

        return true;
    }

    /** Back to what is stored (the save bar's «Bỏ thay đổi»). */
    public function resetChanges(): void
    {
        $this->dismissToast();
        $this->clearErrors();
        $this->writing = false;
        $this->load();
    }

    /** «Học lại»: learn from the source posts on the form that can still be read; the others are taken out. */
    public function relearn(): bool
    {
        $usable = array_filter(app(AiVoiceScreen::class)->sources($this->sources), static fn (array $post): bool => $post['usable']);
        $this->sourceError = $this->learn(array_column($usable, 'ulid'))->reason ?? '';

        return $this->sourceError === '';
    }

    /**
     * The picker's «Dùng n bài»: learn from these posts at once. While one learning runs, or with none left today,
     * they are only put on the form, to be saved. Gives why not as a sentence, '' when it went through.
     *
     * @param  array<array-key, mixed>  $posts  ulids, as the browser names them
     */
    public function usePosts(array $posts): string
    {
        $state = app(AiVoiceScreen::class)->state();
        if ($state['state'] === 'learning' || $state['left'] === 0) {
            $refusal = $this->refusal();
            $user = Auth::user();
            if ($refusal !== null || $posts === [] || ! $user instanceof User) {
                return AiVoiceScreen::sentence($refusal ?? 'posts_none');
            }
            try {
                $this->sources = app(AiVoiceRuns::class)->choose($user, $posts, [], toLearn: false)['named'];
            } catch (SettingsChangeRejected $e) {
                return AiVoiceScreen::refused($e);
            }
            $this->sourceError = '';
            $this->notify(self::text($state['state'] === 'learning' ? 'chosen_learning' : 'chosen_day_used', ['n' => count($this->sources)]), 'info');

            return '';
        }

        $refusal = $this->learn($posts);

        return $refusal === null ? '' : AiVoiceScreen::refused($refusal);
    }

    /** @param  string  $run  the run on the screen: a newer one is left alone */
    public function stop(string $run): void
    {
        try {
            if (app(StopWebsiteVoiceLearning::class)->handle($run)) {
                $this->notify(AiVoiceScreen::done('stopped'));
            }
        } catch (SettingsChangeRejected $e) {
            $this->notify(AiVoiceScreen::refused($e), 'error');
        }
    }

    public function delete(): bool
    {
        $refusal = $this->attempt(static fn () => app(DeleteWebsiteVoice::class)->handle(), [], all: true);
        if ($refusal !== null) {
            $this->notify(AiVoiceScreen::refused($refusal), 'error');

            return false;
        }
        $this->writing = false;
        $this->load();
        $this->notify(AiVoiceScreen::done('deleted'));

        return true;
    }

    /**
     * What the picker lists: posts by the beginning of the words of their name, those after the last one shown.
     * `full`: there are more, but no more are listed. `none`: the member has no post long enough to learn from, said
     * only once every post was seen ($long: one long enough is listed already).
     *
     * @return array{posts: list<array{ulid: string, title: string, meta: string, long: bool}>, more: bool, full: bool, none: bool}
     */
    #[Renderless]
    public function posts(string $query = '', string $after = '', int $shown = 0, bool $long = false): array
    {
        if ($this->refusal() !== null || $shown >= self::LISTED) {
            return ['posts' => [], 'more' => false, 'full' => $shown >= self::LISTED, 'none' => false];
        }
        if (Gate::denies('entries.view')) {
            return ['posts' => [], 'more' => false, 'full' => false, 'none' => true];   // no search can find one
        }
        $found = app(AiVoiceScreen::class)->posts($query, [], $after);
        $full = $found['more'] && $shown + count($found['posts']) >= self::LISTED;

        return [
            'posts' => array_map(static fn (array $post): array => [
                'ulid' => $post['ulid'], 'title' => $post['title'], 'meta' => self::meta($post['words'], $post['day']), 'long' => $post['long'],
            ], $found['posts']),
            'more' => $found['more'] && ! $full,
            'full' => $full,
            'none' => trim($query) === '' && ! $long && ! $found['more'] && ! in_array(true, array_column($found['posts'], 'long'), true)
                // a list that ends because its last post went away has not shown every post
                && ($after === '' || $found['posts'] !== []),
        ];
    }

    public function render(): View
    {
        $screen = app(AiVoiceScreen::class);
        $refusal = $this->refusal();
        $state = $screen->state();
        $now = self::form($state['state'] === 'none', $state['on'], $state['notes'], array_column($state['sources'], 'ulid'));
        $this->follow($now);
        $this->run = $state['state'] === 'learning' ? $state['run'] : '';
        $sources = $this->sources === $now['sources'] ? $state['sources'] : $screen->sources($this->sources);
        $usable = count(array_filter($sources, static fn (array $post): bool => $post['usable']));
        $changes = $this->changes();

        $view = view('admin::livewire.settings.ai-voice', [
            'locked' => $refusal === null ? null : AiVoiceScreen::sentence($refusal),
            'empty' => $state['state'] === 'none' && ! $this->writing && $changes === 0,
            'state' => $state,
            'changes' => $changes,
            'rows' => array_map(static fn (string $note): array => ['key' => self::noteKey($note), 'text' => $note, 'bad' => AiSiteVoice::note($note) === null], $this->notes),
            'posts' => array_map(static fn (array $post): array => [
                'ulid' => $post['ulid'],
                'title' => $post['title'] === '' ? self::text('a_source') : $post['title'],
                'meta' => $post['usable'] ? self::meta($post['words'], $post['day']) : self::text('gone_'.$post['gone']),
                'usable' => $post['usable'],
            ], $sources),
            'usable' => $usable,
            // the post too short is the first such one on the list, named only while this member may read it
            'sourceWhy' => $this->sourceError === '' ? '' : AiVoiceScreen::sentence($this->sourceError, array_find($sources, static fn (array $post): bool => $post['usable'] && ! $post['long'])['title'] ?? ''),
            'gone' => count($sources) - $usable,
            'chosen' => array_column(array_filter($sources, static fn (array $post): bool => $post['usable'] && $post['long']), 'ulid'),
            'max' => ['notes' => AiSiteVoice::NOTES, 'chars' => AiSiteVoice::NOTE_CHARS, 'posts' => AiSiteVoice::SOURCES, 'words' => AiSiteVoice::SOURCE_WORDS, 'listed' => self::LISTED],
            'sees' => Gate::allows('entries.view'),
        ]);
        $view->title(self::text('title'));

        return $view;
    }

    public static function noteKey(string $note): string
    {
        return hash('xxh128', $note);
    }

    /**
     * Gives why nothing was started, null when it was.
     *
     * @param  array<array-key, mixed>  $posts
     */
    private function learn(array $posts): ?SettingsChangeRejected
    {
        $refusal = $this->attempt(static function () use ($posts): void {
            app(LearnWebsiteVoice::class)->handle($posts);
        }, ['sources']);
        if ($refusal !== null) {
            return $refusal;
        }
        $this->sources = $this->saved['sources'] = $this->stored()['sources'];   // the start stored them itself
        $this->notify(AiVoiceScreen::done('started'));

        return null;
    }

    /**
     * Make a change to what is stored, unless somebody else changed one of $parts this form would write over. Behind
     * the website's settings lock, so nobody changes it between the look and the write. The second try goes through:
     * by then the person was told. $all: the act takes away everything stored, so any change of theirs counts. An act
     * that ends a learning is refused the same way while that learning was not on this screen yet. Gives the refusal,
     * null when the change was made.
     *
     * @param  Closure(Form): void  $act
     * @param  list<'on'|'notes'|'sources'>  $parts
     */
    private function attempt(Closure $act, array $parts, bool $all = false): ?SettingsChangeRejected
    {
        $this->dismissToast();
        $this->clearErrors();
        try {
            SettingsWrite::run(AiSiteVoice::KEY, function () use ($act, $parts, $all): void {
                $now = $this->stored();
                $run = AiSiteVoice::run(app(AiSiteVoice::class)->stored());
                $ends = $all || (in_array('sources', $parts, true) && $this->sources === [] && $this->saved['sources'] !== []);
                if (($all && $now !== $this->saved) || ($ends && $run !== null && $run['state'] === AiSiteVoice::LEARNING && $run['id'] !== $this->run)) {
                    throw new SettingsChangeRejected('changed', AiSiteVoice::KEY);
                }
                $mine = ['on' => $this->on, 'notes' => $this->notes, 'sources' => $this->sources];
                foreach ($parts as $part) {
                    // a start writes the posts it names, whether they were changed on the form or not
                    if ($now[$part] !== $this->saved[$part] && ($parts === ['sources'] || $mine[$part] !== $this->saved[$part])) {
                        throw new SettingsChangeRejected('changed', AiSiteVoice::KEY);
                    }
                }
                $act($now);
            });
        } catch (SettingsChangeRejected $e) {
            if ($e->reason === 'changed') {
                $now = $this->stored();
                $this->follow($now);
                $this->saved = $now;   // what was changed here stays on the form, now beside theirs
            }

            return $e;
        }

        return null;
    }

    /**
     * Take over what is stored now in every part not changed on this form.
     *
     * @param  Form  $now
     */
    private function follow(array $now): void
    {
        if ($this->on === $this->saved['on'] || $this->on === $now['on']) {
            $this->on = $this->saved['on'] = $now['on'];
        }
        if ($this->notes === $this->saved['notes'] || $this->notes === $now['notes']) {
            $this->notes = $this->saved['notes'] = $now['notes'];
        }
        if ($this->sources === $this->saved['sources'] || $this->sources === $now['sources']) {
            $this->sources = $this->saved['sources'] = $now['sources'];
        }
    }

    private function load(): void
    {
        $this->draft = '';
        $this->saved = $this->stored();
        ['on' => $this->on, 'notes' => $this->notes, 'sources' => $this->sources] = $this->saved;
    }

    /** @return Form what is stored now */
    private function stored(): array
    {
        $row = app(AiSiteVoice::class)->stored();
        $notes = AiSiteVoice::notes($row);

        return self::form($notes === [] && AiSiteVoice::learned($row) === null && AiSiteVoice::run($row) === null,
            ($row['on'] ?? null) === true, $notes, AiSiteVoice::sources($row));
    }

    /**
     * The form of a website with nothing to follow yet starts switched on.
     *
     * @param  list<string>  $notes
     * @param  list<string>  $sources
     * @return Form
     */
    private static function form(bool $none, bool $on, array $notes, array $sources): array
    {
        return ['on' => $none || $on, 'notes' => $notes, 'sources' => $sources];
    }

    /** How many things differ from what is stored: the switch, a note being typed, each note and each post added or taken out. */
    private function changes(): int
    {
        $count = ($this->on === $this->saved['on'] ? 0 : 1) + (PlainText::hasVisible($this->draft) ? 1 : 0);
        foreach ([[$this->notes, $this->saved['notes']], [$this->sources, $this->saved['sources']]] as [$now, $was]) {
            // the same ones in another order are one change
            $count += $now === $was ? 0 : max(1, count(array_diff($now, $was)) + count(array_diff($was, $now)));
        }

        return $count;
    }

    /** Why the website may not have AI write its posts, as a code; null when it may. */
    private function refusal(): ?string
    {
        return app(AiPostDrafts::class)->siteRefusal();
    }

    private function clearErrors(): void
    {
        $this->noteError = $this->sourceError = '';
    }

    /** «1.240 chữ · đăng 02/11/2026» */
    private static function meta(int $words, string $day): string
    {
        return self::text($day === '' ? 'post_meta_words' : 'post_meta', ['n' => (string) Number::format($words, locale: app()->getLocale()), 'day' => $day]);
    }

    /** @param  array<string, int|string>  $with */
    private static function text(string $key, array $with = []): string
    {
        return Cast::string(__('admin.voice.'.$key, $with));
    }
}
