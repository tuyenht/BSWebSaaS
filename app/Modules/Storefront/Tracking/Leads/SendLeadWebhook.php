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
 *    one short read — the webhook (switched on, readable), its plan's `tracking.integrations`, the
 *    website's server switch and its plan's `tracking.server_side` (the same rule as a server-only token, SiteIntegrations::usableCredentials()),
 *    then the lead and its form — and sends after that transaction, so no connection waits on the
 *    receiver. The lead is looked up by ulid inside the website: RLS and the model's scope keep it to
 *    that website, and its site_id is checked again.
 *  - Not gated by the visitor's ads consent: the webhook hands the website's own leads to the
 *    website's own software (its processor), as the lead email does; it is not advertising.
 *  - Delivered at least once; the X-Event-Id header (the same on every try of a lead) lets the
 *    receiver drop a duplicate. While it sends, the job holds a short lock on the lead's event id
 *    (`…:sending`, kept no longer than the job's timeout), so a second job for the same lead does not
 *    send at the same time: it goes back on the queue for $timeout seconds, the lock's longest life,
 *    instead. Once the receiver has
 *    answered 2xx or a final status (a 3xx or a 4xx but 408/429), or the address resolves to a
 *    private or reserved network, the 48-hour mark
 *    (`tracking:lead:{site}:webhook:{event id}`) is written and any later job for the lead stops
 *    there. A timeout, a lost connection, 408, 429 or 5xx frees the lock, writes no mark and is tried
 *    again ($tries in all, after backoff() seconds). A worker stopped in the middle of a send (its
 *    timeout, a deploy, out of memory) writes no mark either: its lock runs out after $timeout
 *    seconds, before the queue hands the job out again (retry_after, config/queue.php), and the retry
 *    sends, even if the receiver had already taken the lead.
 *  - Logs name the receiver's host, the HTTP status and an exception's class: never the address (its
 *    path or query may hold the receiver's own secret), the key or the payload.
 */
final class SendLeadWebhook implements ShouldQueue
{
    use Queueable;

    public const string PROVIDER = 'webhook';

    public int $tries = 3;

    /**
     * One try's longest run: the lookup (at most about 20 s, SystemHostResolver) and the POST (5 s,
     * WebhookSender::TIMEOUT), about 25 s. Below the `tracking` supervisor's timeout and the queue's
     * retry_after (config/horizon.php, config/queue.php); also how long the sending lock is held at most.
     */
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
        $mark = SendLeadConversion::dedupeKey($this->siteId, self::PROVIDER, $eventId);
        $lock = Cache::lock(self::lockKey($mark), $this->timeout);
        if (! $lock->get()) {
            // another worker is sending this lead right now: not done yet, so come back once its lock
            // has surely ended (it answered and marked, or it stopped before marking), spending one try
            $this->release($this->timeout);

            return;
        }
        try {
            if (Cache::has($mark)) {
                return;    // already answered
            }
            $delivery = $sender->send($send['url'], $send['key'], $send['body'], $eventId);
            if ($delivery->outcome !== WebhookOutcome::Failed) {
                Cache::put($mark, 1, now()->addHours(SendLeadConversion::DEDUPE_HOURS));
            }
        } finally {
            $lock->release();
        }

        if ($delivery->outcome === WebhookOutcome::Delivered) {
            return;
        }
        Log::warning('A lead did not reach the website’s webhook.', ['site_id' => $this->siteId, 'attempt' => $this->attempts()] + $delivery->logContext());
        if ($delivery->outcome === WebhookOutcome::Failed) {
            throw LeadConversionNotSent::to([self::PROVIDER]);
        }
    }

    /** The lock held while a lead is being sent, next to its 48-hour mark $mark. */
    public static function lockKey(string $mark): string
    {
        return $mark.':sending';
    }

    /**
     * The address, its key and the body to send, read inside the website; null when nothing is sent.
     *
     * @return array{url: string, key: string, body: string}|null
     */
    private function read(SiteIntegrations $integrations, StorefrontSettings $settings, Entitlement $entitlement): ?array
    {
        $hook = $integrations->webhook();
        if ($hook === null || ! $hook['enabled'] || ! $entitlement->featureEnabled(SiteIntegrations::FEATURE_INTEGRATIONS)) {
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
