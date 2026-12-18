<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Data;

use RefactorCircus\Barker\Exceptions\ProtocolErrorException;

/**
 * One UCP message (`message.json`): an `error` with a code and severity, a
 * `warning` with a code and optional presentation, or an `info` with an
 * optional code. Each may point at the part of the response it is about
 * with an RFC 9535 `path`.
 */
final readonly class Message
{
    public const string ERROR = 'error';

    public const string WARNING = 'warning';

    public const string INFO = 'info';

    private function __construct(
        public string $type,
        public string $content,
        public ?string $code = null,
        public ?string $severity = null,
        public ?string $path = null,
        public ?string $presentation = null,
        public ?string $url = null,
        public ?string $contentType = null,
    ) {}

    public static function error(string $code, string $content, string $severity = ProtocolErrorException::UNRECOVERABLE, ?string $path = null, ?string $contentType = null): self
    {
        return new self(self::ERROR, $content, $code, $severity, $path, contentType: $contentType);
    }

    public static function warning(string $code, string $content, ?string $path = null, ?string $presentation = null, ?string $url = null, ?string $contentType = null): self
    {
        return new self(self::WARNING, $content, $code, path: $path, presentation: $presentation, url: $url, contentType: $contentType);
    }

    public static function info(string $content, ?string $code = null, ?string $path = null, ?string $contentType = null): self
    {
        return new self(self::INFO, $content, $code, path: $path, contentType: $contentType);
    }

    public function isError(): bool
    {
        return $this->type === self::ERROR;
    }

    /**
     * The wire shape, with absent members left out.
     *
     * @return array{type: string, code?: string, content: string, severity?: string, path?: string, presentation?: string, url?: string, content_type?: string}
     */
    public function toArray(): array
    {
        $message = ['type' => $this->type];

        if ($this->code !== null) {
            $message['code'] = $this->code;
        }

        $message['content'] = $this->content;

        if ($this->severity !== null) {
            $message['severity'] = $this->severity;
        }

        if ($this->path !== null) {
            $message['path'] = $this->path;
        }

        if ($this->presentation !== null) {
            $message['presentation'] = $this->presentation;
        }

        if ($this->url !== null) {
            $message['url'] = $this->url;
        }

        if ($this->contentType !== null) {
            $message['content_type'] = $this->contentType;
        }

        return $message;
    }
}
