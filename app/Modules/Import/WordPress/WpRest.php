<?php

declare(strict_types=1);

namespace App\Modules\Import\WordPress;

use App\Modules\Import\Enums\WpReadProblem;
use App\Modules\Import\Exceptions\WpReadRefused;
use App\Modules\Shared\Http\SafeHttp;
use App\Modules\Shared\Http\SafeHttpException;
use App\Modules\Shared\Support\Cast;
use App\Modules\Tenancy\Context\CurrentSite;
use DateTimeImmutable;
use DateTimeZone;
use GuzzleHttp\Exception\ConnectException;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Client\Response;
use InvalidArgumentException;
use LogicException;
use UnexpectedValueException;

/**
 * Reads what a WordPress website shows everyone over its public REST. One object reads one website for one call:
 * `app()->makeWith(WpRest::class, ['host' => $host])`. It holds at most `$requests` requests (a redirect on the
 * same host is part of its request) and begins none after `$seconds`, counted from its making, whatever the
 * caller does in between. A slow name lookup (see SafeHttp) or an answer made to be slow to read can take it
 * some seconds past that time: a lock around a call has to outlive both.
 *
 * The caller chooses a host, a type and ids, never an address: the paths and the queries are ours. No password is
 * sent, and authors, comments and members are not asked for.
 *
 * https first. http only when no connection for https can be made at all, never because of a bad certificate.
 * What that costs: over http anyone on the way can read or change the texts, and can bring it about by blocking
 * https. Nothing secret is sent, what comes back is treated as untrusted either way, and it becomes a draft
 * that a person reads.
 */
final class WpRest
{
    /** Seconds for one request, and for its connection. */
    public const float REQUEST_SECONDS = 8.0;

    public const float CONNECT_SECONDS = 4.0;

    public const int MAX_BYTES = 5 * 1024 * 1024;

    public const int MAX_DEPTH = 64;

    /** The most items of one list or one question by id. */
    public const int MAX_ITEMS = 25;

    /** The types that give items, and their place in REST. Every other one is only counted. */
    public const array TYPES = ['page' => 'pages', 'post' => 'posts'];

    /** Lists and objects in one answer, and values: a few bytes each to send, some hundreds each in memory. */
    private const int MAX_LISTS = 50_000;

    private const int MAX_VALUES = 200_000;

    /** Names of values. Names chosen to collide make PHP slow, quadratically: this many cost seconds at most. */
    private const int MAX_NAMES = 10_000;

    private const int MAX_TYPES = 100;

    /** Lists of people and of what they wrote: not even counted. */
    private const array PERSONAL = ['users', 'comments'];

    /** Seconds: the longest wait taken from the old website's own word. */
    private const int MAX_RETRY_AFTER = 3600;

    private const string LIST_FIELDS = 'id,type,link,slug,title,parent,lang,translations';

    /** Of the SEO plugin only two fields: the rest of its part names the author. */
    private const string ITEM_FIELDS = self::LIST_FIELDS.',content,excerpt,date_gmt,modified_gmt,featured_media,yoast_head_json.title,yoast_head_json.description';

    private const string REST_BASE = '/\A[a-z0-9_-]{1,40}\z/';

    private readonly int $deadline;

    /** Null until the old website was reached. */
    private ?string $scheme = null;

    /** Whether REST is asked for as `/?rest_route=`, as on a website without permalinks. */
    private bool $plainAddresses = false;

    /** Whether REST has answered, so that its form of address is known. */
    private bool $found = false;

    private int $made = 0;

    public function __construct(
        private readonly SafeHttp $http,
        private readonly CurrentSite $site,
        private readonly ConnectionResolverInterface $db,
        private readonly SourceHost $host,
        private int $requests = 4,
        float $seconds = 20.0,
    ) {
        $this->deadline = hrtime(true) + (int) ($seconds * 1e9);
    }

    /** How many requests were sent so far, those that failed too. */
    public function made(): int
    {
        return $this->made;
    }

    /**
     * The kinds of content of the old website, without WordPress's own parts (menus, templates, styles).
     * `base` is what total() takes; `readable` ones give items.
     *
     * @return list<array{type: string, base: string, readable: bool}>
     *
     * @throws WpReadRefused
     */
    public function types(): array
    {
        // no `_fields`: WordPress would apply it to the list of types itself, and nothing personal is in it
        [$answer] = $this->ask('types', []);
        $types = [];
        foreach (array_slice($answer, 0, self::MAX_TYPES, true) as $type => $about) {
            $base = is_array($about) ? $about['rest_base'] ?? null : null;
            if (is_string($type) && is_string($base) && preg_match(self::REST_BASE, $type) === 1 && preg_match(self::REST_BASE, $base) === 1
                && $type !== 'nav_menu_item' && ! str_starts_with($type, 'wp_') && ! in_array($base, self::PERSONAL, true)) {
                $types[] = ['type' => $type, 'base' => $base, 'readable' => (self::TYPES[$type] ?? null) === $base];
            }
        }

        return $types;
    }

    /**
     * How many items everyone can see under a `base` of types(); null when the old website does not say, or
     * keeps this type to itself.
     *
     * @throws WpReadRefused
     */
    public function total(string $base): ?int
    {
        if (preg_match(self::REST_BASE, $base) !== 1 || in_array($base, self::PERSONAL, true)) {
            throw new InvalidArgumentException('Not a REST base.');
        }
        try {
            return $this->ask($base, ['per_page' => 1, '_fields' => 'id'])[1];
        } catch (WpReadRefused $e) {
            return $e->problem === WpReadProblem::Refused ? null : throw $e;
        }
    }

    /**
     * One page of the items of a type, newest first, without their texts. Past the last page: no items.
     *
     * @throws WpReadRefused
     */
    public function page(string $type, int $page = 1, ?string $language = null, int $perPage = self::MAX_ITEMS): WpItems
    {
        if ($page < 1 || $perPage < 1 || $perPage > self::MAX_ITEMS || ($language !== null && preg_match('/\A[a-z0-9_-]{2,20}\z/i', $language) !== 1)) {
            throw new InvalidArgumentException('Not a page of a list.');
        }
        [$answer, $total] = $this->ask(self::base($type), [
            'page' => $page,
            'per_page' => $perPage,
            'orderby' => 'id',
            '_fields' => self::LIST_FIELDS,
            ...($language === null ? [] : ['lang' => $language]),
        ]);
        [$items, $problems] = $this->read(self::entries($answer, $perPage), $type);

        return new WpItems($items, $problems, total: $total);
    }

    /**
     * The items with these ids, with their texts as the old website has them, in the order asked for. Their
     * covers take one more request, when there are any; without $covers they are not asked for.
     *
     * @param  list<int>  $ids
     *
     * @throws WpReadRefused
     */
    public function items(string $type, array $ids, bool $covers = true): WpItems
    {
        [$entries, $missing] = $this->byId(self::base($type), $ids, self::ITEM_FIELDS);

        $coverOf = [];
        foreach ($covers ? $entries : [] as $id => $entry) {
            $cover = WpRestFields::id($entry['featured_media'] ?? null);
            if ($cover !== null) {
                $coverOf[$id] = $cover;
            }
        }
        $addresses = $this->covers(array_values(array_unique($coverOf)));
        $coverOf = array_map(static fn (int $cover): ?string => $addresses[$cover] ?? null, $coverOf);

        [$items, $problems] = $this->read($entries, $type, true, $coverOf);
        $without = array_filter($items, static fn (WpItem $item): bool => $item->coverUrl === null && array_key_exists($item->id, $coverOf));

        return new WpItems($items, $problems, $missing, array_values(array_map(static fn (WpItem $item): int => $item->id, $without)));
    }

    /**
     * The addresses of items by id, for the parents of items: one the old website does not show, or gives no
     * proper address for, is left out.
     *
     * @param  list<int>  $ids
     * @return array<int, string>
     *
     * @throws WpReadRefused
     */
    public function addresses(string $type, array $ids): array
    {
        [$entries] = $this->byId(self::base($type), $ids, 'id,type,link');
        $links = [];
        foreach ($entries as $id => $entry) {
            $link = ($entry['type'] ?? null) === $type ? WpRestFields::link($entry['link'] ?? null, $this->host) : null;
            if ($link !== null) {
                $links[$id] = $link;
            }
        }

        return $links;
    }

    /**
     * @param  list<int>  $ids  of pictures
     * @return array<int, string>
     */
    private function covers(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        try {
            [$entries] = $this->byId('media', $ids, 'id,source_url');
        } catch (WpReadRefused $e) {
            // a list of pictures that is closed, broken or elsewhere must not hold back the texts; a busy website,
            // a lost connection and used-up time are for the caller to try again
            $noList = in_array($e->problem, [WpReadProblem::Refused, WpReadProblem::Moved, WpReadProblem::Unreadable, WpReadProblem::TooBig], true)
                || ($e->problem === WpReadProblem::Unreachable && $e->status !== null);

            return $noList ? [] : throw $e;
        }
        $addresses = [];
        foreach ($entries as $id => $entry) {
            $address = trim(Cast::string($entry['source_url'] ?? null));
            // the old website wrote this address: it may not point us at any port of any host. One that leaves its
            // host out is given as it is, for the item it belongs to says which host that is
            $whole = WpPicture::whole($address, '', $this->host);
            if (WpPicture::of($whole) !== null && in_array(parse_url($whole, PHP_URL_PORT), [null, 80, 443], true)) {
                $addresses[$id] = $address;
            }
        }

        return $addresses;
    }

    /**
     * What the old website has under these ids, in the order asked for, and the ids it does not show. An entry
     * nobody asked for is dropped, and of two with one id the first stays.
     *
     * @param  list<int>  $ids
     * @return array{0: array<int, array<mixed>>, 1: list<int>}
     */
    private function byId(string $base, array $ids, string $fields): array
    {
        $ids = array_values(array_unique($ids));
        if ($ids === [] || count($ids) > self::MAX_ITEMS || min($ids) < 1) {
            throw new InvalidArgumentException('Not a list of ids to read.');
        }
        [$answer] = $this->ask($base, ['include' => implode(',', $ids), 'per_page' => count($ids), 'orderby' => 'id', '_fields' => $fields]);

        $found = [];
        foreach (self::entries($answer, PHP_INT_MAX) as $entry) {
            $id = is_array($entry) ? WpRestFields::id($entry['id'] ?? null) : null;
            if (in_array($id, $ids, true)) {
                $found[$id] ??= $entry;
            }
        }
        $entries = [];
        $missing = [];
        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $entries[$id] = $found[$id];
            } else {
                $missing[] = $id;
            }
        }

        return [$entries, $missing];
    }

    /**
     * @param  array<mixed>  $entries
     * @param  array<int, string|null>  $covers
     * @return array{0: list<WpItem>, 1: list<array{id: int|null, field: string}>}
     */
    private function read(array $entries, string $type, bool $withText = false, array $covers = []): array
    {
        $items = [];
        $problems = [];
        foreach ($entries as $entry) {
            $id = is_array($entry) ? WpRestFields::id($entry['id'] ?? null) : null;
            if ($id !== null && isset($items[$id])) {
                continue;
            }
            try {
                $item = WpRestFields::item($entry, $type, $this->host, $withText, $covers[$id ?? 0] ?? null);
                $items[$item->id] = $item;
            } catch (UnexpectedValueException $e) {
                $problems[] = ['id' => $id, 'field' => $e->getMessage()];
            }
        }

        return [array_values($items), $problems];
    }

    private static function base(string $type): string
    {
        return self::TYPES[$type] ?? throw new InvalidArgumentException('Items of this type are not read.');
    }

    /**
     * @param  array<mixed>  $answer
     * @return list<mixed>
     */
    private static function entries(array $answer, int $most): array
    {
        return array_is_list($answer) ? array_slice($answer, 0, $most) : throw new WpReadRefused(WpReadProblem::Unreadable, 200);
    }

    /**
     * One question under `/wp/v2/`, in the form of address this website understands.
     *
     * @param  array<string, int|string>  $query
     * @return array{0: array<mixed>, 1: int|null} the answer and the total it names
     */
    private function ask(string $path, array $query): array
    {
        $response = $this->request($path, $query);
        // without permalinks `/wp-json/` is no address: the website shows its «not found» or its home page
        if (! $this->found && ! $this->plainAddresses && ! self::isJson($response) && ! self::isChallenge($response) && in_array($response->status(), [200, 404], true)) {
            SafeHttp::discard($response);
            $this->plainAddresses = true;
            $response = $this->request($path, $query);
        }

        $status = $response->status();
        $json = self::isJson($response);
        $refusal = match (true) {
            self::isChallenge($response) => new WpReadRefused(WpReadProblem::Refused, $status),
            $status === 429, $status === 503 => new WpReadRefused(WpReadProblem::Busy, $status, retryAfter: self::retryAfter($response->header('Retry-After'))),
            $status >= 500 => new WpReadRefused(WpReadProblem::Unreachable, $status),
            ! $json, $status !== 200 && $status !== 400 => new WpReadRefused(WpReadProblem::Refused, $status),
            default => null,
        };
        $this->found = $this->found || $json;
        if ($refusal !== null) {
            SafeHttp::discard($response);
            throw $refusal;
        }

        $answer = self::decode($response);
        if ($status === 400) {
            // WordPress's word for a page past the last one
            return ($answer['code'] ?? null) === 'rest_post_invalid_page_number' ? [[], null] : throw new WpReadRefused(WpReadProblem::Refused, $status);
        }
        $total = $response->header('X-WP-Total');

        return [$answer, preg_match('/\A\d{1,9}\z/', $total) === 1 ? (int) $total : null];
    }

    /** @param array<string, int|string> $query */
    private function request(string $path, array $query): Response
    {
        if ($this->site->hasId() || $this->db->connection()->transactionLevel() > 0) {
            throw new LogicException('An old website is read outside any website context and transaction: its answer may take seconds.');
        }
        while (true) {
            $left = $this->secondsLeft();
            if ($this->requests < 1 || $left <= 0) {
                throw new WpReadRefused(WpReadProblem::OutOfTime);
            }
            $this->requests--;
            $this->made++;
            try {
                $response = $this->http->get(
                    $this->address($path, $query),
                    ['Accept' => 'application/json', 'User-Agent' => 'Mozilla/5.0 (compatible; WebsiteImport/1.0)'],
                    timeout: min(self::REQUEST_SECONDS, $left),
                    connectTimeout: self::CONNECT_SECONDS,
                    sameHost: true,
                    maxBytes: self::MAX_BYTES,
                )['response'];
                $this->scheme ??= 'https';

                return $response;
            } catch (SafeHttpException $e) {
                [$connected, $timedOut] = self::connection($e);
                if ($this->scheme === null && ! $connected) {
                    $this->scheme = 'http';

                    continue;
                }
                // no previous exception: it names the old website's address
                throw match (true) {
                    $e->reason === 'redirect_off_host' => new WpReadRefused(WpReadProblem::Moved, host: $this->host->other((string) $e->host)),
                    // it answers, but only with ways round in a circle or to nowhere
                    in_array($e->reason, ['too_many_redirects', 'redirect_invalid'], true) => new WpReadRefused(WpReadProblem::Refused),
                    $e->reason === 'fetch_unreachable' && ($this->secondsLeft() <= 0 || ($connected && $timedOut)) => new WpReadRefused(WpReadProblem::OutOfTime),
                    default => new WpReadRefused(WpReadProblem::Unreachable),
                };
            }
        }
    }

    /** @param array<string, int|string> $query */
    private function address(string $path, array $query): string
    {
        $route = '/wp/v2/'.$path;
        $query = http_build_query($this->plainAddresses ? ['rest_route' => $route, ...$query] : $query, '', '&', PHP_QUERY_RFC3986);

        return ($this->scheme ?? 'https').'://'.$this->host->name.($this->plainAddresses ? '/' : '/wp-json'.$route).($query === '' ? '' : '?'.$query);
    }

    private function secondsLeft(): float
    {
        return ($this->deadline - hrtime(true)) / 1e9;
    }

    /**
     * Whether a connection was made before the request failed (true when nothing says it was not), and whether
     * it failed by taking too long.
     *
     * @return array{0: bool, 1: bool}
     */
    private static function connection(SafeHttpException $e): array
    {
        $cause = $e->getPrevious()?->getPrevious();
        $about = $cause instanceof ConnectException ? $cause->getHandlerContext() : [];
        $error = $about['errno'] ?? null;
        $timedOut = $error === CURLE_OPERATION_TIMEOUTED;
        // cURL gives a connection time only once TLS is agreed; that TLS had begun shows in its verify result
        $waiting = $timedOut && in_array($about['connect_time'] ?? null, [0, 0.0], true) && ($about['ssl_verify_result'] ?? null) === 0;

        return [$error !== CURLE_COULDNT_CONNECT && ! $waiting, $timedOut];
    }

    private static function isJson(Response $response): bool
    {
        return preg_match('~\Aapplication/(?:[a-z0-9.+-]+\+)?json\s*(?:;|\z)~i', trim($response->header('Content-Type'))) === 1;
    }

    /** Whether a guard in front of the website answered instead of it, with a check for robots. */
    private static function isChallenge(Response $response): bool
    {
        return $response->header('cf-mitigated') !== '';
    }

    /** @return array<mixed> */
    private static function decode(Response $response): array
    {
        [$body, $more] = SafeHttp::readUpTo($response, self::MAX_BYTES);
        // counted outside the quoted texts, before anything is built from it; a text that is never closed counts
        // to the end, or each quote in it would be tried as a new start
        $marks = $more ? '' : count_chars(preg_replace('~"(?:[^"\\\\]++|\\\\.)*+(?:"|\\\\?\z)~s', '', $body) ?? $body);
        if ($marks === '' || $marks[ord('[')] + $marks[ord('{')] > self::MAX_LISTS || $marks[ord(',')] > self::MAX_VALUES || $marks[ord(':')] > self::MAX_NAMES) {
            throw new WpReadRefused(WpReadProblem::TooBig, $response->status());
        }
        $answer = json_decode($body, true, self::MAX_DEPTH);

        return is_array($answer) ? $answer : throw new WpReadRefused(WpReadProblem::Unreadable, $response->status());
    }

    /** Seconds from a number or a date; null when it says neither. */
    private static function retryAfter(string $header): ?int
    {
        $header = trim($header);
        if (preg_match('/\A\d{1,9}\z/', $header) === 1) {
            $seconds = (int) $header;
        } else {
            $date = strlen($header) > 40 ? false : DateTimeImmutable::createFromFormat('D, d M Y H:i:s \G\M\T', $header, new DateTimeZone('UTC'));
            if ($date === false) {
                return null;
            }
            $seconds = $date->getTimestamp() - time();
        }

        return min(max($seconds, 1), self::MAX_RETRY_AFTER);
    }
}
