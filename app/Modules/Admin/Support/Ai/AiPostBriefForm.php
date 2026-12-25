<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Ai;

use App\Modules\Shared\Ai\Writing\PostAudience;
use App\Modules\Shared\Ai\Writing\PostBrief;
use App\Modules\Shared\Ai\Writing\PostExtra;
use App\Modules\Shared\Ai\Writing\PostKind;
use App\Modules\Shared\Ai\Writing\PostLength;
use App\Modules\Shared\Ai\Writing\PostLink;
use App\Modules\Shared\Ai\Writing\PostTone;
use App\Modules\Shared\Ai\Writing\PostVoice;
use App\Modules\Shared\Ai\Writing\StyleRule;
use Illuminate\Support\Str;

/**
 * The brief as the writing panel's form holds it: plain values the browser sends back, so nothing in them is
 * trusted. read() gives any array this shape: a choice that is not on its list becomes the kind's own, a part
 * the kind does not offer is dropped, and what is no text goes. No text is ever shortened or trimmed there:
 * a text over a limit is refused by AiPostDrafts::start() with the field named, and stays as it was typed.
 * `samples` (the ulids of the posts to learn from) and `site_voice` are null until the person chooses: the panel
 * then goes by what it draws. Holds no state.
 *
 * @phpstan-type Form array{topic: string, kind: string, audience: string, tone: string, length: string, keyword: string, further: list<string>, extras: list<string>, rules: list<string>, notes: string, links: list<array{url: string, title: string}>, references: list<string>, samples: list<string>|null, site_voice: bool|null}
 */
final class AiPostBriefForm
{
    /**
     * An empty form for $kind, with what that kind starts from.
     *
     * @return Form
     */
    public static function blank(string $topic = '', PostKind $kind = PostKind::Guide): array
    {
        return self::withKind([
            'topic' => $topic, 'kind' => '', 'audience' => '', 'tone' => '', 'length' => '', 'keyword' => '',
            'further' => [], 'extras' => [], 'rules' => [], 'notes' => '', 'links' => [], 'references' => [],
            'samples' => null, 'site_voice' => null,
        ], $kind);
    }

    /**
     * The form with another kind: the reader, the voice, the length, the parts and the rules go back to what
     * that kind starts from; the person's own texts stay.
     *
     * @param  Form  $form
     * @return Form
     */
    public static function withKind(array $form, PostKind $kind): array
    {
        return [
            ...$form,
            'kind' => $kind->value,
            'audience' => $kind->defaultAudience()->value,
            'tone' => $kind->defaultTone()->value,
            'length' => $kind->defaultLength()->value,
            'extras' => array_column($kind->defaultExtras(), 'value'),
            'rules' => array_column($kind->defaultRules(), 'value'),
        ];
    }

    /**
     * What the browser sent, in the form's shape.
     *
     * @param  array<array-key, mixed>  $sent
     * @return Form
     */
    public static function read(array $sent): array
    {
        $kind = PostKind::tryFrom(self::text($sent['kind'] ?? null)) ?? PostKind::Guide;
        $extras = self::texts($sent['extras'] ?? null);
        $rules = self::texts($sent['rules'] ?? null);

        return [
            'topic' => self::text($sent['topic'] ?? null),
            'kind' => $kind->value,
            'audience' => (PostAudience::tryFrom(self::text($sent['audience'] ?? null)) ?? $kind->defaultAudience())->value,
            'tone' => (PostTone::tryFrom(self::text($sent['tone'] ?? null)) ?? $kind->defaultTone())->value,
            'length' => (PostLength::tryFrom(self::text($sent['length'] ?? null)) ?? $kind->defaultLength())->value,
            'keyword' => self::text($sent['keyword'] ?? null),
            'further' => self::texts($sent['further'] ?? null),
            // in the order of the lists, each once
            'extras' => array_column(array_values(array_filter(PostExtra::cases(), static fn (PostExtra $extra): bool => $kind->offers($extra) && in_array($extra->value, $extras, true))), 'value'),
            'rules' => array_column(array_values(array_filter(StyleRule::cases(), static fn (StyleRule $rule): bool => in_array($rule->value, $rules, true))), 'value'),
            'notes' => self::text($sent['notes'] ?? null),
            'links' => self::links($sent['links'] ?? null),
            'references' => self::texts($sent['references'] ?? null),
            'samples' => is_array($sent['samples'] ?? null)
                ? array_slice(array_values(array_unique(array_filter(self::texts($sent['samples']), Str::isUlid(...)))), 0, PostVoice::SAMPLES) : null,
            'site_voice' => is_bool($sent['site_voice'] ?? null) ? $sent['site_voice'] : null,
        ];
    }

    /**
     * The form of a stored brief (`brief` of a view of AiPostDrafts), to change it and ask again. A brief that
     * names no post and no manner was written without them, so none is ticked.
     *
     * @param  array<string, mixed>  $brief
     * @return Form
     */
    public static function fromStorage(array $brief): array
    {
        return self::read([...$brief, 'further' => $brief['further_keywords'] ?? null, 'samples' => $brief['samples'] ?? [], 'site_voice' => $brief['site_voice'] ?? false]);
    }

    /**
     * The brief to write from: the texts trimmed, empty entries left out. The limits are not asked here.
     *
     * @param  array<array-key, mixed>  $sent
     * @param  list<string>  $about  what the website says of itself
     * @param  list<string>  $samples  the posts to learn from, asked of AiVoiceSamples already
     * @param  bool  $siteVoice  whether the website's own notes count
     */
    public static function brief(array $sent, string $language, ?string $brand = null, array $about = [], array $samples = [], bool $siteVoice = false): PostBrief
    {
        $form = self::read($sent);

        return new PostBrief(
            topic: trim($form['topic']),
            kind: PostKind::from($form['kind']),
            audience: PostAudience::from($form['audience']),
            tone: PostTone::from($form['tone']),
            length: PostLength::from($form['length']),
            language: $language,
            keyword: trim($form['keyword']),
            furtherKeywords: self::filled($form['further']),
            extras: array_map(PostExtra::from(...), $form['extras']),
            rules: array_map(StyleRule::from(...), $form['rules']),
            notes: trim($form['notes']),
            links: array_map(static fn (array $link): PostLink => new PostLink(trim($link['url']), trim($link['title'])), $form['links']),
            references: self::filled($form['references']),
            brand: $brand,
            about: $about,
            samples: $samples,
            siteVoice: $siteVoice,
        );
    }

    /**
     * The form with a further keyword; one it has already, in any case of letters, is not added twice.
     *
     * @param  Form  $form
     * @return Form
     */
    public static function withKeyword(array $form, string $keyword): array
    {
        $keyword = trim($keyword);
        $has = array_map(mb_strtolower(...), $form['further']);
        if ($keyword !== '' && ! in_array(mb_strtolower($keyword), $has, true)) {
            $form['further'][] = $keyword;
        }

        return $form;
    }

    /**
     * The form with what was typed or pasted as material: a lone web address is a link, anything else a text
     * to write from. An address that starts like one but is none is kept as a link, so the panel names it.
     *
     * @param  Form  $form
     * @return Form
     */
    public static function withMaterial(array $form, string $material): array
    {
        $material = trim($material);
        if ($material === '') {
            return $form;
        }
        if (preg_match('~\Ahttps?://\S*\z~iu', $material) !== 1) {
            $form['references'][] = $material;

            return $form;
        }
        $same = PostLink::key($material);
        foreach ($form['links'] as $link) {
            if ($link['url'] === $material || ($same !== null && PostLink::key($link['url']) === $same)) {
                return $form;
            }
        }
        $form['links'][] = ['url' => $material, 'title' => ''];

        return $form;
    }

    /** @return list<array{url: string, title: string}> */
    private static function links(mixed $value): array
    {
        $links = [];
        foreach (is_array($value) ? $value : [] as $link) {
            if (is_array($link) && self::text($link['url'] ?? null) !== '') {
                $links[] = ['url' => self::text($link['url'] ?? null), 'title' => self::text($link['title'] ?? null)];
            }
        }

        return $links;
    }

    private static function text(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** @return list<string> */
    private static function texts(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /**
     * @param  list<string>  $texts
     * @return list<string>
     */
    private static function filled(array $texts): array
    {
        return array_values(array_filter(array_map(trim(...), $texts), static fn (string $text): bool => $text !== ''));
    }
}
