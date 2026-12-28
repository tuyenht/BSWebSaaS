<?php

declare(strict_types=1);

namespace App\Modules\Admin\Support\Leads;

use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Tracking\Leads\LeadAttribution;

/**
 * «Khách đến từ đâu», as a contact's detail and the downloaded file say it: the ad platform's name
 * and the campaign tags of the page the contact was sent from (lead_attributions).
 *
 * The click ids, the event id and the page's path stay out: the database answers only which
 * platform an id is of, and only the campaign tags are taken from last_touch.
 */
final class LeadSource
{
    /** The six things said of a source, in the order the screen and the file give them. */
    public const array FIELDS = ['ad', 'utm_campaign', 'utm_source', 'utm_medium', 'utm_term', 'utm_content'];

    /** Each field's label: its key under leads.* (the detail's row and the file's column). */
    public const array LABELS = [
        'ad' => 'source_ad',
        'utm_campaign' => 'source_campaign',
        'utm_source' => 'source_source',
        'utm_medium' => 'source_medium',
        'utm_term' => 'source_term',
        'utm_content' => 'source_content',
    ];

    private const string PLATFORM_SQL = "case when gclid is not null then 'Google' when fbclid is not null then 'Facebook' when ttclid is not null then 'TikTok' end as platform";

    /**
     * The sources of these contacts of the current website, in one statement. A contact with
     * nothing to say has no entry; a field with nothing stored is ''.
     *
     * @param  list<int>  $leadIds
     * @return array<int, array<string, string>> contact id => FIELDS
     */
    public static function of(array $leadIds): array
    {
        if ($leadIds === []) {
            return [];
        }

        $rows = LeadAttribution::query()->whereIn('form_submission_id', $leadIds)
            ->select(['form_submission_id', 'last_touch'])->selectRaw(self::PLATFORM_SQL)
            ->toBase()->get();

        $out = [];
        foreach ($rows as $row) {
            $touch = Cast::arr(json_decode(Cast::string($row->last_touch), true));
            $source = [];
            foreach (self::FIELDS as $field) {
                $source[$field] = Cast::string($field === 'ad' ? $row->platform : ($touch[$field] ?? ''));
            }
            if (implode('', $source) !== '') {
                $out[Cast::int($row->form_submission_id)] = $source;
            }
        }

        return $out;
    }
}
