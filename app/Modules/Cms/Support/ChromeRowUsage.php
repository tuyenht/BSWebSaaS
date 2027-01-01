<?php

declare(strict_types=1);

namespace App\Modules\Cms\Support;

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSettingPlacement;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Theme\Chrome\Rows\RowSources;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Marks what the rows of the website's header or footer show as used: its shared blocks (`block_usages`),
 * its forms (`form_setting_placements`) and its pictures and files (`mediables`). Whoever writes
 * `storefront.header` or `storefront.footer` calls sync() with the saved row, in the same transaction, so
 * the marks never drift from the rows; blocks:reconcile-usage calls it for what never passed through a save.
 *
 * Everything is looked up in the current website: what another website owns, or nobody does, is not marked.
 * A settings row of another website, or one that holds no such rows, is refused (a LogicException: the save
 * rolls back). Holds no state (Octane-safe).
 */
final readonly class ChromeRowUsage
{
    public function __construct(
        private CurrentSite $site,
        private BlockUsageIndex $blocks,
        private BlockMediaUsage $files,
    ) {}

    /** @param  Model  $setting  the website's `storefront.header` or `storefront.footer` row, as it is saved now */
    public function sync(Model $setting): void
    {
        $sources = $this->sourcesOf($setting);
        $this->blocks->syncSiteSetting($setting, $setting->getAttribute('value'));
        $this->forms(Cast::int($setting->getKey()), $sources->forms);
        $this->files->sync('site_setting', Cast::int($setting->getKey()), [], $sources->files);
    }

    /** The pictures and files alone (media:reconcile-content-usage). */
    public function syncFiles(Model $setting): void
    {
        $this->files->sync('site_setting', Cast::int($setting->getKey()), [], $this->sourcesOf($setting)->files);
    }

    private function sourcesOf(Model $setting): RowSources
    {
        $this->blocks->own($setting);

        return RowSources::of(BlockUsageIndex::chromeSetting($setting), $setting->getAttribute('value'));
    }

    /** @param  list<string>  $ulids */
    private function forms(int $settingId, array $ulids): void
    {
        $want = $ulids === [] ? [] : array_map(Cast::int(...), Form::query()->whereIn('ulid', $ulids)->pluck('id')->all());
        $have = array_map(Cast::int(...), FormSettingPlacement::query()->where('site_setting_id', $settingId)->pluck('form_id')->all());

        $gone = array_values(array_diff($have, $want));
        if ($gone !== []) {
            FormSettingPlacement::query()->where('site_setting_id', $settingId)->whereIn('form_id', $gone)->delete();
        }
        $new = array_values(array_diff($want, $have));
        if ($new !== []) {
            // as EntryFormPlacements::write(): from the forms as they are now, row-locked, so a form deleted or
            // switched to `deleting` at the same moment gets no row and never fails the save
            DB::affectingStatement(
                'insert into form_setting_placements (site_id, form_id, site_setting_id)
                 select f.site_id, f.id, ? from forms f where f.site_id = ? and f.id = any(?::bigint[]) and f.status <> ? for key share
                 on conflict do nothing',
                [$settingId, $this->site->id(), '{'.implode(',', $new).'}', Form::DELETING],
            );
        }
    }
}
