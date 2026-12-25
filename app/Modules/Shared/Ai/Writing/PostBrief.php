<?php

declare(strict_types=1);

namespace App\Modules\Shared\Ai\Writing;

/**
 * What a customer asks for: the choices from the closed lists, and the customer's own texts (topic,
 * keywords, notes, links, pasted references) with the website's brand and the lines that say what it does.
 * The texts are data to write from, never instructions. It has no field for a person: whoever builds one
 * puts no user name and no contact of a lead in it. A brief over a limit is refused whole
 * (PostBriefLimits::problem). The posts to learn the manner of writing from are named by their ulids; what is
 * read from them goes with a call as $voice, and is not stored here. Holds values only.
 */
final readonly class PostBrief
{
    /**
     * @param  string  $language  the language to write in, a code such as `vi`
     * @param  list<string>  $furtherKeywords
     * @param  list<PostExtra>  $extras  the parts ticked
     * @param  list<StyleRule>  $rules
     * @param  list<PostLink>  $links  the only addresses the list of sources may hold
     * @param  list<string>  $references  texts pasted by the customer
     * @param  list<string>  $about  what the website says of itself (its tagline, its short description)
     * @param  list<string>  $samples  the ulids of the website's posts to learn from (PostVoice::SAMPLES at most)
     * @param  bool  $siteVoice  whether the notes the website keeps on its manner count for this post
     * @param  PostVoice|null  $voice  what goes with the next call (withVoice); null: nothing
     */
    public function __construct(
        public string $topic,
        public PostKind $kind,
        public PostAudience $audience,
        public PostTone $tone,
        public PostLength $length,
        public string $language,
        public string $keyword = '',
        public array $furtherKeywords = [],
        public array $extras = [],
        public array $rules = [],
        public string $notes = '',
        public array $links = [],
        public array $references = [],
        public ?string $brand = null,
        public array $about = [],
        public array $samples = [],
        public bool $siteVoice = false,
        public ?PostVoice $voice = null,
    ) {}

    /** The brief with the manner of writing read for one call. */
    public function withVoice(PostVoice $voice): self
    {
        return clone($this, ['voice' => $voice]);
    }

    /**
     * The brief as it is stored, every field of it but $voice: payload() is what is sent, and is no form to store.
     * The two choices of a manner are written only when made: a brief without them keeps the shape it always had.
     *
     * @return array<string, mixed>
     */
    public function toStorage(): array
    {
        return [
            'topic' => $this->topic,
            'kind' => $this->kind->value,
            'audience' => $this->audience->value,
            'tone' => $this->tone->value,
            'length' => $this->length->value,
            'language' => $this->language,
            'keyword' => $this->keyword,
            'further_keywords' => $this->furtherKeywords,
            'extras' => array_column($this->extras, 'value'),
            'rules' => array_column($this->rules, 'value'),
            'notes' => $this->notes,
            'links' => array_map(static fn (PostLink $link): array => $link->toStorage(), $this->links),
            'references' => $this->references,
            'brand' => $this->brand,
            'about' => $this->about,
            ...($this->samples === [] ? [] : ['samples' => $this->samples]),
            ...($this->siteVoice ? ['site_voice' => true] : []),
        ];
    }

    /**
     * The brief toStorage() gave.
     *
     * @throws PostStorageException
     */
    public static function fromStorage(mixed $value): self
    {
        $chosen = is_array($value) ? array_intersect_key($value, ['samples' => true, 'site_voice' => true]) : [];
        $fields = StoredValue::fields(is_array($value) ? array_diff_key($value, $chosen) : $value, 'the brief', ['topic', 'kind', 'audience', 'tone', 'length', 'language', 'keyword', 'further_keywords', 'extras', 'rules', 'notes', 'links', 'references', 'brand', 'about']);

        return new self(
            topic: StoredValue::text($fields['topic'], 'the topic'),
            kind: StoredValue::choice($fields['kind'], 'the kind', PostKind::class),
            audience: StoredValue::choice($fields['audience'], 'the audience', PostAudience::class),
            tone: StoredValue::choice($fields['tone'], 'the tone', PostTone::class),
            length: StoredValue::choice($fields['length'], 'the length', PostLength::class),
            language: StoredValue::text($fields['language'], 'the language'),
            keyword: StoredValue::text($fields['keyword'], 'the keyword'),
            furtherKeywords: StoredValue::texts($fields['further_keywords'], 'the further keywords'),
            extras: StoredValue::list($fields['extras'], 'the parts', static fn (mixed $extra): PostExtra => StoredValue::choice($extra, 'a part', PostExtra::class)),
            rules: StoredValue::list($fields['rules'], 'the rules', static fn (mixed $rule): StyleRule => StoredValue::choice($rule, 'a rule', StyleRule::class)),
            notes: StoredValue::text($fields['notes'], 'the notes'),
            links: StoredValue::list($fields['links'], 'the links', PostLink::fromStorage(...)),
            references: StoredValue::texts($fields['references'], 'the references'),
            brand: $fields['brand'] === null ? null : StoredValue::text($fields['brand'], 'the brand'),
            about: StoredValue::texts($fields['about'], 'the lines about the website'),
            samples: StoredValue::texts($chosen['samples'] ?? [], 'the posts to learn from'),
            siteVoice: ($chosen['site_voice'] ?? false) === true,
        );
    }

    /** The words asked for. */
    public function words(): int
    {
        return $this->kind->words($this->length);
    }

    public function wants(PostExtra $extra): bool
    {
        return in_array($extra, $this->extras, true);
    }

    /**
     * The ticked parts the outline needs a row for, each once. Sources need the customer's links: with
     * none given there is nothing to list, so no row.
     *
     * @return list<PostExtra>
     */
    public function rowExtras(): array
    {
        return array_values(array_filter(
            PostExtra::cases(),
            fn (PostExtra $extra): bool => $this->wants($extra) && $extra->ownsRow() && ($extra !== PostExtra::Sources || $this->links !== []),
        ));
    }

    /**
     * The customer's texts as sent, the empty ones left out.
     *
     * @return array<string, mixed>
     */
    public function payload(): array
    {
        return array_filter([
            'topic' => $this->topic,
            'main_keyword' => $this->keyword,
            'further_keywords' => $this->furtherKeywords,
            'brand' => (string) $this->brand,
            'about_the_website' => $this->about,
            'notes' => $this->notes,
            'references' => $this->references,
            'links' => array_map(static fn (PostLink $link): array => ['title' => $link->title, 'url' => $link->url], $this->links),
        ], static fn (string|array $value): bool => $value !== '' && $value !== []);
    }

    /**
     * The customer's own texts as one: a figure of an answer must stand here. An address counts only by its
     * host (a number in a link proves nothing).
     */
    public function material(): string
    {
        $links = array_map(static fn (PostLink $link): string => $link->title."\n".(string) parse_url($link->url, PHP_URL_HOST), $this->links);

        return implode("\n", [
            $this->topic, $this->keyword, ...$this->furtherKeywords, (string) $this->brand, ...$this->about,
            $this->notes, ...$this->references, ...$links,
        ]);
    }
}
