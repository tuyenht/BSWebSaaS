<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Leads;

use App\Modules\Forms\Models\Form;
use App\Modules\Forms\Models\FormSubmission;
use App\Modules\Forms\Support\FormDraft;
use App\Modules\Shared\Support\Cast;
use App\Modules\Storefront\Tracking\SiteIntegrations;
use App\Modules\Storefront\Tracking\Webhook\LeadWebhookPayload;
use App\Modules\Storefront\Tracking\Webhook\WebhookOutcome;
use App\Modules\Storefront\Tracking\Webhook\WebhookSender;
use App\Modules\Tenancy\Context\Tenancy;
use App\Modules\Tenancy\Entitlement\Entitlement;
use App\Modules\Theme\Theming\StorefrontSettings;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Sends one lead to its website's webhook («Gửi khách liên hệ sang phần mềm khác»), from a worker on
 * the `tracking` queue, signed (WebhookSender).
 *
 *  - The job carries the website's id, the lead's ulid, the host the form was sent on and the page's
 *    language: never the address, the signing key or the visitor's answers. It enters the website for
 *    one short read — the webhook (switched on, readable), the website's server switch and its plan's
 *    `tracking.server_side` (the same rule as a server-only token, SiteIntegrations::usableCredentials()),
 *    then the lead and its form — and sends after that transaction, so no connection waits on the
 *    receiver. The lead is looked up by ulid inside the website: RLS and the model's scope keep it to
 *    that website, and its site_id is checked again.
 *  - Not gated by the visitor's ads consent: the webhook hands the website's own leads to the
 *    website's own software (its processor), as the lead email does; it is not advertising.
 *  - Once per lead: a 48-hour key (`tracking:lead:{site}:webhook:{event id}`) is taken with an atomic
 *    add before the send and dropped when the send fails. A timeout, a lost connection, 408, 429 or
 *    5xx is tried again (TRIES in all, after BACKOFF seconds); any other answer, and an address that
 *    resolves to a private or reserved network, is final and only logged.
 *  - Logs name the receiver's host, the HTTP status and an exception's class: never the address (its
 *    path or query may hold the receiver's own secret), the key or the payload.
 */
final class SendLeadWebhook implements ShouldQueue
{
    use Queueable;

    public const string PROVIDER = 'webhook';

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public readonly int $siteId,
        public readonly string $leadUlid,
        public readonly string $host,
        public readonly string $locale,
    ) {
        $this->onQueue(SendLeadConversion::QUEUE);
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60];
    }

    public function handle(Tenancy $tenancy, SiteIntegrations $integrations, StorefrontSettings $settings, Entitlement $entitlement, WebhookSender $sender): void
    {
        $send = $tenancy->enter($this->siteId, fn (): ?array => $this->read($integrations, $settings, $entitlement));
        if ($send === null) {
            return;
        }

        $eventId = LeadConversions::eventId($this->leadUlid);
        $key = SendLeadConversion::dedupeKey($this->siteId, self::PROVIDER, $eventId);
        if (! Cache::add($key, 1, now()->addHours(SendLeadConversion::DEDUPE_HOURS))) {
            return;
        }

        $delivery = $sender->send($send['url'], $send['key'], $send['body'], $eventId);
        if ($delivery->outcome === WebhookOutcome::Delivered) {
            return;
        }
        Log::warning('A lead did not reach the website’s webhook.', ['site_id' => $this->siteId, 'attempt' => $this->attempts()] + $delivery->logContext());
        if ($delivery->outcome === WebhookOutcome::Failed) {
            Cache::forget($key);

            throw LeadConversionNotSent::to([self::PROVIDER]);
        }
    }

    /**
     * The address, its key and the body to send, read inside the website; null when nothing is sent.
     *
     * @return array{url: string, key: string, body: string}|null
     */
    private function read(SiteIntegrations $integrations, StorefrontSettings $settings, Entitlement $entitlement): ?array
    {
        $hook = $integrations->webhook();
        if ($hook === null || ! $hook['enabled']) {
            return null;
        }
        $config = $settings->get('tracking', 'config');
        if (! is_array($config) || ($config['server_side'] ?? false) !== true || ! $entitlement->featureEnabled(SiteIntegrations::FEATURE_SERVER_SIDE)) {
            return null;
        }

        $lead = FormSubmission::query()
            ->select(['id', 'site_id', 'form_id', 'ulid', 'data', 'is_spam', 'created_at'])
            ->where('ulid', $this->leadUlid)
            ->first();
        if (! $lead instanceof FormSubmission || $lead->site_id !== $this->siteId || $lead->is_spam) {
            return null;
        }
        $form = Form::query()->select(['id', 'site_id', 'name'])->whereKey($lead->form_id)->first();
        $created = $lead->getAttribute('created_at');

        return [
            'url' => $hook['url'],
            'key' => $hook['key'],
            'body' => LeadWebhookPayload::lead(
                $this->leadUlid,
                $form instanceof Form ? FormDraft::text($form->getAttribute('name'), $this->locale, $this->locale) : '',
                Cast::arr($lead->getAttribute('data')),
                $created instanceof DateTimeInterface ? $created : now(),
                $this->host,
            ),
        ];
    }
}
