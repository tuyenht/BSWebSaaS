<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking\Webhook;

use DateTimeInterface;

/**
 * The JSON a website's webhook receives for a lead: only what the website itself holds about it.
 *
 *     {"event":"lead.created","test":false,"lead_id":"<ulid>","form":"<form name>",
 *      "fields":{<the answers as the form stored them>},"created_at":"2026-12-09T03:04:05Z","site":"<domain>"}
 *
 *  - lead_id is the lead's ulid, never its numeric id;
 *  - fields are the form's answers as stored (form_submissions.data), the consent box included;
 *  - created_at is when the lead was stored, ISO 8601 in UTC;
 *  - site is the domain the visitor sent the form on.
 * Not sent: the visitor's IP address or browser, the page's query, any tracking cookie.
 *
 * «Gửi sự kiện thử» sends the same shape with "test": true and a made-up lead, so a receiver can tell
 * it apart and a Zap or scenario can be built from it.
 */
final class LeadWebhookPayload
{
    public const string EVENT = 'lead.created';

    private const int FLAGS = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;

    /** @param array<array-key, mixed> $fields */
    public static function lead(string $leadUlid, string $formName, #[\SensitiveParameter] array $fields, DateTimeInterface $createdAt, string $domain): string
    {
        return self::encode(false, $leadUlid, $formName, $fields, $createdAt, $domain);
    }

    /** A clearly marked sample for «Gửi sự kiện thử». */
    public static function test(string $leadUlid, DateTimeInterface $now, string $domain): string
    {
        return self::encode(true, $leadUlid, 'Test', [
            'name' => 'Test lead',
            'email' => 'test@example.com',
            'phone' => '0900000000',
            'message' => 'A test sent from the integrations page. It is not a real lead.',
        ], $now, $domain);
    }

    /** @param array<array-key, mixed> $fields */
    private static function encode(bool $test, string $leadUlid, string $formName, #[\SensitiveParameter] array $fields, DateTimeInterface $createdAt, string $domain): string
    {
        return json_encode([
            'event' => self::EVENT,
            'test' => $test,
            'lead_id' => $leadUlid,
            'form' => $formName,
            // an empty answer set stays a JSON object
            'fields' => $fields === [] ? new \stdClass : $fields,
            'created_at' => \DateTimeImmutable::createFromInterface($createdAt)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            'site' => $domain,
        ], self::FLAGS);
    }
}
