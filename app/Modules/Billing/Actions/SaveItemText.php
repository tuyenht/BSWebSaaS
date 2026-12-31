<?php

declare(strict_types=1);

namespace App\Modules\Billing\Actions;

use App\Modules\Billing\Exceptions\CatalogChangeRejected;
use App\Modules\Billing\Support\BillingAccess;
use App\Modules\Billing\Support\Catalog;
use App\Modules\Identity\Models\User;
use App\Modules\Shared\Support\Cast;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Write an item's name, «Phù hợp với» and benefits in one language (billing_item_translations,
 * billing-pricing-spec §2.2 c, §13.10 item 3). The Vietnamese text is the item's source; a text staff
 * write in another language is approved as written.
 *
 *  - a name is required, at most 80 characters, a «Phù hợp với» at most 160, at most 12 benefits (the
 *    columns' own limits);
 *  - a plan's or a feature's name is at most 40 characters and its «Phù hợp với» at most 90 (G:476), a
 *    plan has 3–12 benefits — checked only on a field staff change (#1312): a longer text already
 *    stored (copied from the canvas) is kept as it is until someone edits it;
 *  - a field left out keeps its stored value;
 *  - an AI translation (draft()) waits as «AI dịch · chờ duyệt», which customers do not see, and is stored
 *    only where the language has no text yet: it never takes the place of one a person wrote;
 *  - a change to the source text sends the approved translations of the item back to «AI dịch · chờ
 *    duyệt» in the same transaction: they no longer say what the source says.
 */
final readonly class SaveItemText
{
    public const string SOURCE_LOCALE = 'vi';

    /** Shown to customers: plans and features (G:476). */
    public const int SHORT_NAME = 40;

    public const int SHORT_FIT = 90;

    private const int NAME_MAX = 80;

    private const int FIT_MAX = 160;

    public function __construct(private BillingAccess $access) {}

    /**
     * @param  array<string, mixed>  $text  name, fit, benefits (list of lines); each optional on an existing text
     *
     * @throws AuthorizationException
     * @throws CatalogChangeRejected item_not_found · composition_plan · invalid · name_required · name_too_long · fit_too_long · benefits_count
     */
    public function handle(User $actor, string $code, string $locale, array $text): void
    {
        $this->access->authorize($actor);

        DB::transaction(fn () => $this->write($actor, $code, ['locale' => $locale] + $text, audit: true));
    }

    /**
     * A translation the AI wrote and nobody approved yet, in a language that has none. A plan's 3–12
     * benefits are asked for when it is approved.
     *
     * @param  array{name: string, fit: string, benefits: list<string>}  $text
     *
     * @throws AuthorizationException
     * @throws CatalogChangeRejected as handle() · invalid (the source language, or one that has a text)
     */
    public function draft(User $actor, string $code, string $locale, array $text): void
    {
        $this->access->authorize($actor);

        DB::transaction(fn () => $this->write($actor, $code, ['locale' => $locale] + $text, audit: true, draft: true));
    }

    /**
     * «Duyệt bản dịch»: a translation stored in another language than the source (an «AI dịch · chờ
     * duyệt» text) goes live as it is. A plan's translation needs its 3–12 benefits, as a write does.
     * Approving one already approved changes nothing.
     *
     * @throws AuthorizationException
     * @throws CatalogChangeRejected item_not_found · composition_plan · invalid (no text in that language, or the source) · benefits_count
     */
    public function approve(User $actor, string $code, string $locale): void
    {
        $this->access->authorize($actor);

        DB::transaction(function () use ($actor, $code, $locale): void {
            $locale = mb_strtolower($locale);
            $item = self::lockText($code);
            $stored = DB::table('billing_item_translations')->where('item_id', Cast::int($item->id))->where('locale', $locale)
                ->first(['id', 'status', DB::raw('cardinality(benefits) as lines')]);
            if ($stored === null || $stored->status === 'source') {
                throw new CatalogChangeRejected('invalid', ['field' => 'locale']);
            }
            if ($stored->status === 'approved') {
                return;
            }
            $lines = Cast::int($stored->lines);
            if ($item->kind === 'plan' && ($lines < 3 || $lines > 12)) {
                throw new CatalogChangeRejected('benefits_count', ['min' => 3, 'max' => 12]);
            }

            DB::table('billing_item_translations')->where('id', $stored->id)->update([
                'status' => 'approved', 'approved_by' => Cast::int($actor->getKey()), 'approved_at' => now(), 'updated_at' => now(),
            ]);
            Catalog::audit($actor, 'billing.item.text_approved', ['item' => $item->code, 'locale' => $locale]);
        });
    }

    /**
     * The write itself, inside the caller's transaction, for SaveItem's new item too.
     *
     * @param  array<string, mixed>  $text
     *
     * @throws CatalogChangeRejected
     */
    public function write(User $actor, string $code, array $text, bool $audit, bool $draft = false): void
    {
        $locale = $text['locale'] ?? null;
        if (! is_string($locale) || preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/', $locale = mb_strtolower($locale)) !== 1) {
            throw new CatalogChangeRejected('invalid', ['field' => 'locale']);
        }

        $item = self::lockText($code);
        $itemId = Cast::int($item->id);
        $short = in_array($item->kind, ['plan', 'feature'], true);
        $stored = DB::table('billing_item_translations')->where('item_id', $itemId)->where('locale', $locale)
            ->first(['id', 'name', 'fit', DB::raw('to_jsonb(benefits)::text as benefits_json')]);
        $sourceLocale = Cast::string(DB::table('billing_item_translations')->where('item_id', $itemId)->where('status', 'source')->value('locale'), self::SOURCE_LOCALE);
        $isSource = $locale === $sourceLocale;
        if ($draft && ($isSource || $stored !== null)) {
            throw new CatalogChangeRejected('invalid', ['field' => 'locale']);
        }

        $set = [];
        if (array_key_exists('name', $text)) {
            $name = is_string($text['name']) ? trim($text['name']) : null;
            if ($name === null || $name === '') {
                throw new CatalogChangeRejected('name_required');
            }
            if ($stored === null || $name !== $stored->name) {
                if (mb_strlen($name) > ($short ? self::SHORT_NAME : self::NAME_MAX)) {
                    throw new CatalogChangeRejected('name_too_long', ['max' => $short ? self::SHORT_NAME : self::NAME_MAX]);
                }
                $set['name'] = $name;
            }
        } elseif ($stored === null) {
            throw new CatalogChangeRejected('name_required');
        }

        if (array_key_exists('fit', $text)) {
            $fit = $text['fit'];
            if ($fit !== null && ! is_string($fit)) {
                throw new CatalogChangeRejected('invalid', ['field' => 'fit']);
            }
            $fit = $fit === null || trim($fit) === '' ? null : trim($fit);
            if ($fit !== ($stored?->fit)) {
                if ($fit !== null && mb_strlen($fit) > ($short ? self::SHORT_FIT : self::FIT_MAX)) {
                    throw new CatalogChangeRejected('fit_too_long', ['max' => $short ? self::SHORT_FIT : self::FIT_MAX]);
                }
                $set['fit'] = $fit;
            }
        }

        if (array_key_exists('benefits', $text)) {
            if (! is_array($text['benefits'])) {
                throw new CatalogChangeRejected('invalid', ['field' => 'benefits']);
            }
            $lines = [];
            foreach ($text['benefits'] as $line) {
                if (! is_string($line)) {
                    throw new CatalogChangeRejected('invalid', ['field' => 'benefits']);
                }
                if (trim($line) !== '') {
                    $lines[] = trim($line);
                }
            }
            $literal = self::pgArray($lines);
            $was = $stored === null ? [] : json_decode(Cast::string($stored->benefits_json, '[]'), true, 4, JSON_THROW_ON_ERROR);
            if ($lines !== $was) {
                $min = $item->kind === 'plan' && ! $draft ? 3 : 0;
                if (count($lines) < $min || count($lines) > 12) {
                    throw new CatalogChangeRejected('benefits_count', ['min' => $min, 'max' => 12]);
                }
                $set['benefits'] = $literal;
            }
        }

        if ($stored !== null && $set === []) {
            return;
        }

        $status = $isSource ? 'source' : ($draft ? 'ai_draft' : 'approved');
        $approved = $status === 'approved';
        $row = [...$set, 'status' => $status, 'updated_at' => now(),
            'approved_by' => $approved ? Cast::int($actor->getKey()) : null, 'approved_at' => $approved ? now() : null];
        if ($stored === null) {
            DB::table('billing_item_translations')->insert(['item_id' => $itemId, 'locale' => $locale, ...$row]);
        } else {
            DB::table('billing_item_translations')->where('id', $stored->id)->update($row);
        }

        if ($isSource) {
            DB::table('billing_item_translations')->where('item_id', $itemId)->where('status', 'approved')
                ->update(['status' => 'ai_draft', 'approved_by' => null, 'approved_at' => null, 'updated_at' => now()]);
        }

        if ($audit) {
            Catalog::audit($actor, 'billing.item.text_saved', ['item' => $item->code, 'locale' => $locale, 'fields' => array_keys($set)] + ($draft ? ['ai' => true] : []));
        }
    }

    /**
     * A PostgreSQL text[] literal, every element quoted.
     *
     * @param  list<string>  $values
     */
    private static function pgArray(array $values): string
    {
        return '{'.implode(',', array_map(static fn (string $v): string => '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $v).'"', $values)).'}';
    }

    /**
     * The item whose texts are written, locked. The custom plan's names come from the catalog data file
     * (CustomPlan), in every language at once, so they are not edited or approved one by one here.
     *
     * @throws CatalogChangeRejected item_not_found · composition_plan
     */
    private static function lockText(string $code): stdClass
    {
        $item = Catalog::lockItem($code);
        if ((bool) $item->is_composition) {
            throw new CatalogChangeRejected('composition_plan', ['code' => $item->code]);
        }

        return $item;
    }
}
