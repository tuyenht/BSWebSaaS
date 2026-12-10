<?php

declare(strict_types=1);

namespace App\Modules\Forms\Support;

use App\Modules\Forms\Models\FormField;
use App\Modules\Tenancy\Context\CurrentSite;
use App\Modules\Tenancy\Entitlement\Entitlement;
use Illuminate\Support\Facades\DB;

/**
 * The plan side of a form's file field: the drawings and pictures kinds (GATED) are the website's only
 * while it holds FEATURE; a CV is not under it (the platform's own setting, config('forms.file_kinds'),
 * decides CVs alone). FormFieldTypes::fileKinds() asks allowed() while enforced(), so every place that
 * draws, validates or keeps a file field follows it; FormFieldTypes::addableFileKinds() asks it always,
 * so a new drawing or picture field is added in «Biểu mẫu» only while the plan takes them.
 *
 * enforced() is config('forms.attachments_by_plan'), on as shipped: off, the plan is not asked for drawing and collecting,
 * and every website's existing fields take what the platform takes, as before the key existed.
 *
 * A SCOPED binding: the answer is read once per website for one request or job (a lead's request asks
 * for its fields six times) and forgotten with it under Octane. One query, the website's own value and
 * its plan's together. No website → the feature's default (off).
 */
final class FormAttachments
{
    public const string FEATURE = 'forms.attachments';

    /** @var list<string> the kinds FEATURE gates (LeadFileKinds::KINDS) */
    public const array GATED = ['cad', 'img'];

    /** @var array<int, bool> allowed() per website id, for this request only */
    private array $allowed = [];

    public function __construct(private readonly Entitlement $entitlement, private readonly CurrentSite $current) {}

    /** Whether the plans decide the GATED kinds yet; off, every website takes what the platform takes. */
    public static function enforced(): bool
    {
        return config('forms.attachments_by_plan') === true;
    }

    /** Whether the current website may take the GATED kinds. */
    public function allowed(): bool
    {
        if (! $this->current->hasId()) {
            return $this->entitlement->featureEnabled(self::FEATURE);
        }

        return $this->allowed[$this->current->id()] ??= $this->read();
    }

    /** Entitlement::featureValue's answer (own value, else the plan's, else the default) in one statement. */
    private function read(): bool
    {
        [$sql, $bindings] = $this->entitlement->featureValueExpression(self::FEATURE);

        return (bool) $this->entitlement->valueFrom(DB::scalar("select {$sql}", $bindings), self::FEATURE);
    }

    /**
     * Whether the current website has a file field of a GATED kind on any of its forms, as fileKind()
     * reads a field: a kind it does not name (or one the platform does not know) is the default, a
     * drawing. Every form counts, whatever its status. Read inside the website's context.
     */
    public static function inUse(): bool
    {
        $ungated = array_values(array_diff(array_keys(LeadFileKinds::KINDS), self::GATED));

        // BelongsToSite: the current website's fields only
        return FormField::query()
            ->where('type', FormFieldTypes::FILE)
            ->whereRaw("coalesce(options->>'accept', '') not in (".implode(', ', array_fill(0, count($ungated), '?')).')', $ungated)
            ->exists();
    }
}
