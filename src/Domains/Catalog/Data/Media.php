<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Catalog\Data;

/**
 * One media item of a product (`media.json`): an `image`, `video`,
 * `external_video` or `model_3d` at an absolute URL.
 */
final readonly class Media
{
    public function __construct(
        public string $url,
        public string $type = 'image',
        public ?string $altText = null,
        public ?int $width = null,
        public ?int $height = null,
    ) {}

    /**
     * @return array{type: string, url: string, alt_text?: string, width?: int, height?: int}
     */
    public function toArray(): array
    {
        $media = ['type' => $this->type, 'url' => $this->url];

        if ($this->altText !== null) {
            $media['alt_text'] = $this->altText;
        }

        if ($this->width !== null && $this->width > 0) {
            $media['width'] = $this->width;
        }

        if ($this->height !== null && $this->height > 0) {
            $media['height'] = $this->height;
        }

        return $media;
    }
}
