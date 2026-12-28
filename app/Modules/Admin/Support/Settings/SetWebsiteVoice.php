<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiSiteVoice;
use App\Modules\Admin\Support\Ai\AiVoiceRuns;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Support\PlainText;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Saves the website's manner of writing (AiSiteVoice): whether its notes count, and the notes, in the order given.
 * An empty note and one that is there already are left out; a note over the limit, one that holds what a note may not
 * (AiSiteVoice::note), or too many of them refuse the whole save, with nothing shortened. A website that may not have
 * AI write posts saves none, with the reason of AiPostDrafts::siteRefusal(); deleting never asks that. When and by
 * whom the notes were made moves only when they change, so turning the switch says nothing about them.
 *
 * The source posts are saved with them, nothing being learned here: what was learned stays until the next learning,
 * whichever posts are named, and goes with the last of them, as does a learning under way. A learning that failed is
 * forgotten once other posts are named.
 *
 * Runs in the website's context, under its settings lock (WebsiteVoiceRow). A change leaves an audit row with the
 * switch and the number of notes and posts, never their words; saving the same again leaves none.
 */
final readonly class SetWebsiteVoice
{
    public function __construct(private AiPostDrafts $drafts, private AiVoiceRuns $runs, private WebsiteVoiceRow $row) {}

    /**
     * @param  array<array-key, mixed>  $notes  as a form sends them
     * @param  array<array-key, mixed>|null  $posts  the ulids of the source posts, as a form sends them; null: as they are
     *
     * @throws SettingsChangeRejected
     */
    public function handle(bool $on, array $notes, ?array $posts = null): void
    {
        Gate::authorize('settings.manage');
        $user = Auth::user();
        if (! $user instanceof User) {
            throw new AuthorizationException;
        }
        $refusal = $this->drafts->siteRefusal();
        if ($refusal !== null) {
            throw new SettingsChangeRejected($refusal, AiSiteVoice::KEY);
        }
        $notes = self::read($notes);

        $named = 0;
        $changed = $this->row->change(function (?array $was) use ($user, $on, $notes, $posts, &$named): ?array {
            $had = AiSiteVoice::sources($was);
            $from = $posts === null ? $had : $this->runs->choose($user, $posts, $had, toLearn: false)['named'];
            $named = count($from);
            $same = $was !== null && ($was['notes'] ?? null) === $notes;
            if ($same && ($was['on'] ?? null) === $on && $from === $had) {
                return null;
            }
            $gone = match (true) {
                $from === [] => ['learned' => true, 'run' => true],
                $from !== $had && (AiSiteVoice::run($was)['state'] ?? null) === AiSiteVoice::FAILED => ['run' => true],
                default => [],
            };

            return [
                ...array_diff_key($was ?? [], $gone),
                'on' => $on,
                'notes' => $notes,
                'from' => $from,
                'made_at' => $same ? ($was['made_at'] ?? null) : CarbonImmutable::now()->toIso8601String(),
                'made_by' => $same ? ($was['made_by'] ?? null) : $user->id,
            ];
        });

        if ($changed) {
            Audit::record('settings.ai_voice.changed', ['meta' => ['on' => $on, 'notes' => count($notes), 'posts' => $named]]);
        }
    }

    /**
     * @param  array<array-key, mixed>  $sent
     * @return list<string>
     */
    private static function read(array $sent): array
    {
        $notes = [];
        foreach ($sent as $note) {
            if (! is_string($note)) {
                throw new SettingsChangeRejected('note_invalid', AiSiteVoice::KEY);
            }
            $text = PostText::clean($note);
            if (mb_strlen($text) > AiSiteVoice::NOTE_CHARS) {
                throw new SettingsChangeRejected('note_too_long', AiSiteVoice::KEY);
            }
            if (! PlainText::hasVisible($text) || in_array($text, $notes, true)) {
                continue;
            }
            $notes[] = AiSiteVoice::note($note) ?? throw new SettingsChangeRejected('note_invalid', AiSiteVoice::KEY);
        }

        return count($notes) <= AiSiteVoice::NOTES ? $notes : throw new SettingsChangeRejected('notes_too_many', AiSiteVoice::KEY);
    }
}
