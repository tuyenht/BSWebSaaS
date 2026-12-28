<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Admin\Support\Settings\SettingsChangeRejected;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\SiteLocale;
use App\Modules\Tenancy\Context\SiteTime;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * What the settings screen of the website's manner of writing reads: how it stands, its source posts, the posts to
 * choose from, and the sentences of every code. It changes nothing: SetWebsiteVoice, LearnWebsiteVoice,
 * StopWebsiteVoiceLearning and DeleteWebsiteVoice do. Titles are raw text, to be escaped on output; no number of the
 * database is given. A source that can no longer be learned from says why, with its title only for a member who sees
 * that post in the admin (AiVoiceSamples::gone()).
 *
 * @phpstan-import-type Post from AiVoiceSamples
 * @phpstan-import-type Gone from AiVoiceSamples
 *
 * @phpstan-type Source array{ulid: string, title: string, words: int, day: string, usable: bool, long: bool, gone: ''|'taken_off'|'deleted'|'closed'|'unseen'}
 * @phpstan-type State array{state: 'none'|'on'|'off'|'learning'|'failed', on: bool, notes: list<string>, sources: list<Source>, run: string, posts: int, reason: string, post: string, learned: array{posts: int, day: string}|null, left: int, message: string}
 * @phpstan-type Found array{posts: list<array{ulid: string, title: string, words: int, day: string, long: bool, chosen: bool}>, more: bool}
 */
final readonly class AiVoiceScreen
{
    public function __construct(private AiSiteVoice $voice, private AiVoiceSamples $samples, private AiVoiceRuns $runs, private SiteLocale $locales, private SiteTime $time) {}

    /**
     * How the website's manner of writing stands. `none`: nothing the AI could follow, though posts may be named
     * already; `learning` and `failed` say so beside `on`, `notes` and `learned`, which stay in use meanwhile. `run` is
     * what a stop names, `posts` how many it reads, `reason` and `post` why it failed and the title of the post it is
     * about, `left` how many learnings may still be started today.
     *
     * @return State
     */
    public function state(): array
    {
        $user = self::manager();
        $stored = $this->voice->stored();
        $notes = AiSiteVoice::notes($stored);
        $learned = AiSiteVoice::learned($stored);
        $run = AiSiteVoice::run($stored);
        $on = ($stored['on'] ?? null) === true;
        $ulids = AiSiteVoice::sources($stored);
        $open = $ulids === [] ? [] : $this->samples->posts($user, $this->locales->default(), $ulids);
        $state = match (true) {
            $run !== null => $run['state'] === AiSiteVoice::LEARNING ? 'learning' : 'failed',
            $notes === [] && $learned === null => 'none',
            default => $on ? 'on' : 'off',
        };
        $view = [
            'state' => $state,
            'on' => $on,
            'notes' => $notes,
            'sources' => $this->rows($user, $ulids, $open),
            'run' => $run['id'] ?? '',
            'posts' => count($run['posts'] ?? []),
            'reason' => $run['reason'] ?? '',
            'post' => $open[$run['post'] ?? '']['title'] ?? '',
            'learned' => $learned === null ? null : ['posts' => $learned['posts'], 'day' => $this->day($learned['at'])],
            'left' => $this->runs->left(),
        ];
        $kept = $notes !== [] || $learned !== null;

        return [...$view, 'message' => match ($state) {
            'none' => '',
            'learning' => self::text(match (true) {
                ! $kept => 'learning',
                $on => 'learning_again',
                default => 'learning_again_off',
            }, ['n' => $view['posts']]),
            'failed' => implode(' ', array_filter([
                // the sentence of a post too short says by itself that nothing was learned
                $view['reason'] === 'post_short' ? '' : self::text('failed'),
                self::sentence($view['reason'] === '' ? 'fault' : $view['reason'], $view['post']),
                $kept ? self::text($on ? 'kept' : 'kept_off') : '',
            ])),
            'off' => self::text('off'),
            'on' => $learned === null ? self::text('by_notes', ['n' => count($notes)]) : self::text($view['left'] > 0 ? 'learned' : 'learned_day_used', [
                'n' => $learned['posts'], 'day' => $view['learned']['day'] ?? '', 'used' => self::sentence('day_used'),
            ]),
        }];
    }

    /**
     * How the posts a form names stand, saved or not, in their order: AiSiteVoice::SOURCES at most.
     *
     * @param  list<string>  $ulids
     * @return list<Source>
     */
    public function sources(array $ulids): array
    {
        $user = self::manager();
        $ulids = array_slice($ulids, 0, AiSiteVoice::SOURCES);

        return $this->rows($user, $ulids, $ulids === [] ? [] : $this->samples->posts($user, $this->locales->default(), $ulids));
    }

    /**
     * The posts to choose sources from: AiVoiceSamples::FOUND at most, newest first, and whether more fit; those past
     * it are found by their title, or by going on after the last one shown ($after, its ulid). One too short is listed, `long` false: it cannot be chosen.
     *
     * @param  array<array-key, mixed>  $chosen  the ulids chosen on the screen
     * @return Found
     */
    public function posts(string $query = '', array $chosen = [], string $after = ''): array
    {
        $found = $this->samples->search(self::manager(), $this->locales->default(), mb_substr($query, 0, 200), $after);

        return ['posts' => array_map(fn (array $post): array => [
            'ulid' => $post['ulid'], 'title' => $post['title'], 'words' => $post['words'], 'day' => $this->day($post['at']),
            'long' => $post['words'] >= AiSiteVoice::SOURCE_WORDS, 'chosen' => in_array($post['ulid'], $chosen, true),
        ], $found['posts']), 'more' => $found['more']];
    }

    /** What a refused act says (SettingsChangeRejected of the four). */
    public static function refused(SettingsChangeRejected $refusal): string
    {
        return self::sentence($refusal->reason, $refusal->post);
    }

    /** What an act that went through says: started, stopped, saved or deleted. */
    public static function done(string $act): string
    {
        return self::text('done_'.$act);
    }

    /** The sentence of a code: of a refusal, or of why a learning failed. */
    public static function sentence(string $code, string $post = ''): string
    {
        return match ($code) {
            'note_invalid' => Cast::string(__('entries.write_ai.voice_note_invalid')),
            'post_short' => self::text($post === '' ? 'err_post_short_unnamed' : 'err_post_short', ['post' => $post, 'n' => AiSiteVoice::SOURCE_WORDS]),
            default => self::text('err_'.$code, ['notes' => AiSiteVoice::NOTES, 'chars' => AiSiteVoice::NOTE_CHARS, 'posts' => AiSiteVoice::SOURCES, 'day' => AiVoiceRuns::A_DAY]),
        };
    }

    /**
     * @param  list<string>  $ulids
     * @param  array<string, Post>  $open  those that can be learned from now
     * @return list<Source>
     */
    private function rows(User $user, array $ulids, array $open): array
    {
        $gone = $this->samples->gone($user, $this->locales->default(), array_values(array_diff($ulids, array_keys($open))));

        return array_map(fn (string $ulid): array => $this->source($ulid, $open[$ulid] ?? null, $gone[$ulid] ?? null), $ulids);
    }

    /**
     * @param  Post|null  $post
     * @param  Gone|null  $gone
     * @return Source
     */
    private function source(string $ulid, ?array $post, ?array $gone): array
    {
        $words = $post['words'] ?? 0;

        return ['ulid' => $ulid, 'title' => $post['title'] ?? $gone['title'] ?? '', 'words' => $words, 'day' => $this->day($post['at'] ?? ''), 'usable' => $post !== null, 'long' => $words >= AiSiteVoice::SOURCE_WORDS,
            'gone' => $post === null ? ($gone['reason'] ?? 'deleted') : ''];
    }

    /** A stored time as the day it fell on for the website, '' for none. */
    private function day(string $at): string
    {
        return $at === '' ? '' : $this->time->day(CarbonImmutable::parse($at), app()->getLocale());
    }

    /** @param  array<string, int|string>  $with */
    private static function text(string $key, array $with = []): string
    {
        return Cast::string(__('admin.voice.'.$key, $with));
    }

    private static function manager(): User
    {
        Gate::authorize('settings.manage');
        $user = Auth::user();

        return $user instanceof User ? $user : throw new AuthorizationException;
    }
}
