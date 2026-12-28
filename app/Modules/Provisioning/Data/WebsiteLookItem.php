<?php

declare(strict_types=1);

namespace App\Modules\Provisioning\Data;

/**
 * One menu item of a WebsiteLook: as it was read, and, once it is known to lead somewhere on the new website
 * too, with the columns that say where (`to`).
 *
 * @phpstan-import-type Options from WebsiteLook
 *
 * @phpstan-type To array{link_type: string, routable_type: string|null, routable_id: int|null, url: string|null, dynamic_key: string|null}
 */
final readonly class WebsiteLookItem
{
    /**
     * @param  string|null  $url  the address, when it is one a menu may show
     * @param  int|null  $category  the source's category it leads to
     * @param  bool  $contact  it leads to the source's contact page
     * @param  Options  $options  the display options, in the menu screen's shape
     * @param  list<self>  $children
     * @param  To|null  $to
     */
    public function __construct(
        public string $type,
        public ?string $dynamic,
        public ?string $url,
        public ?int $category,
        public bool $contact,
        public string $label,
        public array $options,
        public array $children,
        public ?array $to = null,
    ) {}

    /**
     * @param  To  $to
     * @param  list<self>  $children
     */
    public function leading(array $to, array $children): self
    {
        return new self($this->type, $this->dynamic, $this->url, $this->category, $this->contact, $this->label, $this->options, $children, $to);
    }

    /**
     * This item without the one above it: shown only where both were, so hidden when that one was, and on no
     * device that one was not on.
     */
    public function without(self $parent): self
    {
        [$device, $above] = [$this->options['device'], $parent->options['device']];
        $apart = $device !== 'all' && $above !== 'all' && $device !== $above;

        $options = [
            ...$this->options,
            'hidden' => $this->options['hidden'] || $parent->options['hidden'] || $apart,
            'device' => $device === 'all' ? $above : $device,
        ];

        return new self($this->type, $this->dynamic, $this->url, $this->category, $this->contact, $this->label, $options, $this->children, $this->to);
    }
}
