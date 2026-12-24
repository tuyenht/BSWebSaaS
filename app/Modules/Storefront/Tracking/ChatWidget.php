<?php

declare(strict_types=1);

namespace App\Modules\Storefront\Tracking;

use App\Modules\Theme\Chrome\FloatingContact;
use App\Modules\Theme\Theming\StorefrontSettings;

/**
 * The «Chat» button of a public page (theme::partials.chat, board 40-website-khach, part 12): shown on
 * every content page of a website that switched on Tawk.to or Zalo OA, alone in its corner or as the top
 * button of the floating contact group. The page carries only the button and, in its data-sf-chat
 * attribute, the address of the provider's script and its id; nothing of the provider's (script, frame,
 * preconnect, picture, cookie) is asked for until the visitor presses the button (resources/js/sf-chat.js),
 * whatever load strategy the tool was saved with.
 *
 * The provider writes cookies of its own, so a press opens the chat at once only for a visitor whose
 * consent choice grants the `functional` group (ConsentRecord::GROUPS, which «Đồng ý» grants with the
 * others): a live chat neither measures nor advertises, so a yes to only one of those groups is not a yes
 * to it. Everyone else first reads one sentence and agrees there, remembered for that visit alone. The
 * edge keeps one copy of the page for every visitor, so the browser decides that.
 *
 * The ids come from the query that reads the website's Google tags (GoogleTag::chats()) and the call
 * number from the page's one settings read: no query of its own. With that reader it shares every rule of
 * where outside code may run: not in a preview, for a session, on the 404 or a state page, nor without the
 * plan's `tracking.integrations`. Only one chat shows: the first of TOOLS that is switched on.
 *
 * Registered scoped (StorefrontServiceProvider): take() remembers that this response printed the button,
 * which adds the provider's hosts to its policy (Support\PageCsp) and keeps a browser from showing its copy
 * without asking first (EdgeCacheHeaders).
 */
final class ChatWidget
{
    /** The live chats, in the order they are preferred when a website switched on both. */
    public const array TOOLS = ['tawk', 'zalo_oa'];

    /** Each provider's name as a visitor knows it, a brand that is not translated. */
    private const array NAMES = ['tawk' => 'Tawk.to', 'zalo_oa' => 'Zalo OA'];

    private ?string $printed = null;

    public function __construct(private readonly GoogleTag $tags, private readonly StorefrontSettings $settings) {}

    /**
     * What the page prints, or null when it has no chat: the provider's name, the button's config (`t` the
     * tool, `s` its script's address, `o` the Zalo account) and the website's call number when it has one.
     *
     * @return array{name: string, config: string, phone: array{href: string, text: string}|null}|null
     */
    public function take(): ?array
    {
        $chats = $this->tags->chats();
        $tool = self::shown($chats);
        if ($tool === null) {
            return null;
        }
        $this->printed = $tool;

        // the ids passed TrackingProviders::accepts(): hexadecimal digits, letters, digits and one slash
        return [
            'name' => self::NAMES[$tool],
            'config' => json_encode($tool === 'tawk'
                ? ['t' => $tool, 's' => 'https://embed.tawk.to/'.$chats[$tool]]
                : ['t' => $tool, 's' => 'https://sp.zalo.me/plugins/sdk.js', 'o' => $chats[$tool]], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'phone' => FloatingContact::callNumber($this->settings->get('storefront', 'floating_contact')),
        ];
    }

    /** Whether this response printed the button. */
    public function printed(): bool
    {
        return $this->printed !== null;
    }

    /**
     * The provider's hosts for the page's policy, per directive; empty when no button was printed.
     *
     * @return array<string, list<string>>
     */
    public function sources(): array
    {
        return $this->printed === null ? [] : TrackingProviders::cspSources($this->printed);
    }

    /**
     * What a visitor of the website in context gets for $tool: `printed`, or `absent` (also for the second
     * chat of a website that switched on both). Null for a tool this class does not handle.
     */
    public static function visitorStatus(string $tool, StorefrontSettings $settings): ?string
    {
        if (! in_array($tool, self::TOOLS, true)) {
            return null;
        }

        return self::shown(GoogleTag::savedChats($settings)) === $tool ? 'printed' : 'absent';
    }

    /** @param  array<string, string>  $chats */
    private static function shown(array $chats): ?string
    {
        foreach (self::TOOLS as $tool) {
            if (isset($chats[$tool])) {
                return $tool;
            }
        }

        return null;
    }
}
