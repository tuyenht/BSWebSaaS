<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Settings;

use App\Modules\Admin\Support\Ai\AiPostDrafts;
use App\Modules\Admin\Support\Ai\AiSiteVoice;
use App\Modules\Audit\Facades\Audit;
use App\Modules\Shared\Ai\Content\PostText;
use App\Modules\Shared\Support\Cast;
use App\Modules\Shared\Support\EdgeCachePause;
use App\Modules\Shared\Support\PlainText;
use App\Modules\Tenancy\Models\SiteSetting;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

/**
 * Saves the website's manner of writing (AiSiteVoice): whether its notes count, and the notes, in the order given.
 * An empty note and one that is there already are left out; a note over the limit, one that holds what a note may not
 * (AiSiteVoice::note), or too many of them refuse the whole save, with nothing shortened. A website that may not have
 * AI write posts saves none, with the reason of AiPostDrafts::siteRefusal(); deleting never asks that. When and by
 * whom the notes were made moves only when they change, so turning the switch says nothing about them; the posts they
 * came from stay named.
 *
 * Runs in the website's context, under its settings lock (SettingsWrite). A change leaves an audit row with the
 * switch and the number of notes, never their words; saving the same again leaves none.
 */
final readonly class SetWebsiteVoice
{
    public function __construct(private AiPostDrafts $drafts, private EdgeCachePause $edge) {}

    /**
     * @param  array<array-key, mixed>  $notes  as a form sends them
     *
     * @throws SettingsChangeRejected
     */
    public function handle(bool $on, array $notes): void
    {
        Gate::authorize('settings.manage');
        $refusal = $this->drafts->siteRefusal();
        if ($refusal !== null) {
            throw new SettingsChangeRejected($refusal, AiSiteVoice::KEY);
        }
        $notes = self::read($notes);

        // no page a visitor sees reads it, so nothing is purged at the edge
        $changed = $this->edge->during(fn (): bool => SettingsWrite::run(AiSiteVoice::KEY, function () use ($on, $notes): bool {
            $row = SiteSetting::query()->where('group_name', AiSiteVoice::GROUP)->where('key', AiSiteVoice::KEY)->lockForUpdate()->first();
            $was = Cast::arr($row?->value);
            $same = $row !== null && ($was['notes'] ?? null) === $notes;
            if ($same && ($was['on'] ?? null) === $on) {
                return false;
            }
            SiteSetting::query()->updateOrCreate(['group_name' => AiSiteVoice::GROUP, 'key' => AiSiteVoice::KEY], ['value' => [
                'on' => $on,
                'notes' => $notes,
                'from' => Cast::arr($was['from'] ?? null),
                'made_at' => $same ? ($was['made_at'] ?? null) : CarbonImmutable::now()->toIso8601String(),
                'made_by' => $same ? ($was['made_by'] ?? null) : Auth::id(),
            ]]);

            return true;
        }));

        if ($changed) {
            Audit::record('settings.ai_voice.changed', ['meta' => ['on' => $on, 'notes' => count($notes)]]);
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
