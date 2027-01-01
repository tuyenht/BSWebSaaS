<?php

declare(strict_types=1);

namespace App\Modules\Theme\Chrome\Rows;

/**
 * The catalogue: every kind of item a header or footer row may hold, where it may sit, how it may
 * look and what it holds. An item points at its source (the company information, a menu, a branch…)
 * and never copies it; only the kinds with words() hold typed text, one per language.
 */
enum ItemType: string
{
    case Phone = 'phone';
    case Email = 'email';
    case Address = 'address';
    case Hours = 'hours';
    case Contact = 'contact';
    case Branch = 'branch';
    case Map = 'map';
    case Social = 'social';
    case Nav = 'nav';
    case Burger = 'burger';
    case Menu = 'menu';
    case Link = 'link';
    case Button = 'btn';
    case Search = 'search';
    case SearchBox = 'sbox';
    case Language = 'lang';
    case TextSize = 'size';
    case Categories = 'cats';
    case Cart = 'cart';
    case Logo = 'logo';
    case Title = 'title';
    case About = 'about';
    case Text = 'text';
    case Block = 'block';
    case Form = 'form';
    case Image = 'img';
    case App = 'app';
    case TradeSeal = 'bct';

    /** @return list<RowPlace> */
    public function places(): array
    {
        return match ($this) {
            self::Phone, self::Button, self::Language => [RowPlace::Header, RowPlace::Footer, RowPlace::PhoneRow, RowPlace::Drawer],
            self::Email, self::Address, self::Hours, self::Social, self::Link, self::Text => [RowPlace::Header, RowPlace::Footer, RowPlace::Drawer],
            self::Logo => [RowPlace::Header, RowPlace::Footer, RowPlace::PhoneRow],
            self::Menu, self::Image, self::App => [RowPlace::Header, RowPlace::Footer],
            self::Search, self::Cart => [RowPlace::Header, RowPlace::PhoneRow],
            self::SearchBox, self::TextSize => [RowPlace::Header, RowPlace::Drawer],
            self::Nav, self::Categories => [RowPlace::Header],
            self::Burger => [RowPlace::PhoneRow],
            self::Contact, self::Branch, self::Map, self::Title, self::About, self::Block, self::Form, self::TradeSeal => [RowPlace::Footer],
        };
    }

    public function sitsIn(RowPlace $place): bool
    {
        return in_array($place, $this->places(), true);
    }

    /** @return list<self> what may be added in a place, in the catalogue's order */
    public static function in(RowPlace $place): array
    {
        return array_values(array_filter(self::cases(), static fn (self $type): bool => $type->sitsIn($place)));
    }

    /** At most one in the header's rows, one in the footer's, one in the phone row and one in the phone menu. */
    public function once(): bool
    {
        return in_array($this, [
            self::Logo, self::Nav, self::Burger, self::Cart, self::Search, self::Language, self::TextSize, self::SearchBox, self::Categories,
        ], true);
    }

    /** The most the whole footer may hold; null = no limit of its own. */
    public function footerMax(): ?int
    {
        return match ($this) {
            self::Block => 3,
            self::Map, self::Form, self::App, self::TradeSeal => 1,
            default => null,
        };
    }

    /**
     * The looks it may take in a place, the first being the one of an item that names none. `auto`:
     * the page chooses by how many things there are to show. Empty: it has one look only.
     *
     * @return list<string>
     */
    public function styles(RowPlace $place): array
    {
        return match ($this) {
            self::Nav => ['plain', 'under', 'caps', 'pill', 'sep'],
            self::Button => ['solid', 'line', 'pill'],
            self::Phone => ['auto', 'plain', 'two', 'btn'],
            self::Language => ['auto', 'list', 'flag', 'code'],
            // the card of a Facebook page needs a column
            self::Social => $place === RowPlace::Footer ? ['icon', 'name', 'card'] : ['icon', 'name'],
            self::Cart => ['icon', 'total'],
            // in the header a group of links always runs along the row
            self::Menu => $place === RowPlace::Footer ? ['auto', 'plain', 'arrow', 'two', 'row'] : ['auto', 'row'],
            self::Branch => ['auto', 'card', 'line'],
            default => [],
        };
    }

    /** Whether it has a size (`s`, `m`, `l`). */
    public function sized(): bool
    {
        return in_array($this, [self::Logo, self::Image, self::SearchBox], true);
    }

    /** The most characters of its typed words in one language; null for a kind that holds none. */
    public function words(): ?int
    {
        return match ($this) {
            self::Button, self::Title => 60,
            self::Link => 120,
            self::Image => 150,
            self::Text => 300,
            default => null,
        };
    }

    /** Whether it says nothing without its words (the words of a picture describe it). */
    public function needsWords(): bool
    {
        return $this->words() !== null && $this !== self::Image;
    }

    /** Whether it opens something (`do`, a ButtonLink value). */
    public function opens(): bool
    {
        return $this->needsTarget() || $this === self::Image;
    }

    public function needsTarget(): bool
    {
        return $this === self::Button || $this === self::Link;
    }

    /** Whether the same item may show in two places of the header: the second names the first (`ref`). */
    public function shares(): bool
    {
        return in_array($this, [self::Button, self::Link, self::Text], true);
    }

    /** Whether it names one thing among several (`pick`). */
    public function picks(): bool
    {
        return in_array($this, [self::Phone, self::Menu, self::Branch, self::Map, self::Block, self::Form], true);
    }

    /** What `pick` stands at when the item names nothing; '' = nothing chosen yet, and nothing is shown. */
    public function pickDefault(): string
    {
        return match ($this) {
            self::Phone => 'main',
            self::Branch, self::Map => 'all',
            default => '',
        };
    }

    /** Whether the website has what the item needs to show at all. */
    public function suits(SiteFacts $site): bool
    {
        return match ($this) {
            self::Search, self::SearchBox => $site->search,
            self::Cart => $site->cart,
            self::Categories => $site->categories,
            self::Language => count($site->languages) > 1,
            self::TradeSeal => $site->tradeSeal,
            self::App => $site->apps,
            self::Menu => $site->menus !== [],
            self::Form => $site->forms !== [],
            self::Branch, self::Map => $site->branches !== [] || $site->headquarters,
            default => true,
        };
    }
}
