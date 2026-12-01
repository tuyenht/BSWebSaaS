<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Builder;

use App\Modules\Cms\Validation\EntryContentRules;
use App\Modules\Cms\Validation\ValidPageJson;
use App\Modules\Shared\Support\PlainText;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * A layout the browser sends back (the builder's frame draws one; «Hoàn tác» / «Làm lại» put one back):
 * taken only as a save would store it — a JSON list of objects, of each only its type and props, plain
 * text fields as lines, the pictures this website's library pictures (LayoutForStorage), and what a save
 * checks (ValidPageJson: the kinds, their fields, links, the most blocks and bytes, shared blocks of this
 * website, a shared block the entry stores now kept allowed once gone).
 */
final readonly class ClientLayout
{
    public function __construct(private LayoutForStorage $layout) {}

    /**
     * The layout as a save would store it, or null when a save would refuse it.
     *
     * @return list<array{type: string, props: array<string, mixed>}>|null
     */
    public function stored(string $raw, string $entryUlid): ?array
    {
        $decoded = json_decode($raw, true, 64);
        if (! is_array($decoded) || ! array_is_list($decoded)) {
            return null;
        }
        // only what a block is (its type and props): nothing else of the client's is taken
        $blocks = [];
        foreach ($decoded as $block) {
            if (! is_array($block)) {
                return null;
            }
            $blocks[] = ['type' => $block['type'] ?? null, 'props' => $block['props'] ?? null];
        }
        try {
            $stored = $this->layout->blocks(PlainText::linesIn($blocks));
        } catch (ValidationException) {
            return null;
        }
        $rule = app(ValidPageJson::class)->keeping(EntryContentRules::storedRefs($entryUlid));

        return Validator::make(['blocks' => $stored], ['blocks' => [$rule]])->fails() ? null : $stored;
    }
}
