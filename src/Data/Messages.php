<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Data;

use Countable;

/**
 * Collects the messages of one response, in the order they were added.
 */
final class Messages implements Countable
{
    /**
     * @var list<Message>
     */
    private array $messages = [];

    /**
     * @param  iterable<Message>  $messages
     */
    public function __construct(iterable $messages = [])
    {
        foreach ($messages as $message) {
            $this->add($message);
        }
    }

    public function add(Message $message): self
    {
        $this->messages[] = $message;

        return $this;
    }

    public function merge(self $other): self
    {
        foreach ($other->all() as $message) {
            $this->add($message);
        }

        return $this;
    }

    /**
     * @return list<Message>
     */
    public function all(): array
    {
        return $this->messages;
    }

    public function isEmpty(): bool
    {
        return $this->messages === [];
    }

    public function hasErrors(): bool
    {
        foreach ($this->messages as $message) {
            if ($message->isError()) {
                return true;
            }
        }

        return false;
    }

    public function count(): int
    {
        return count($this->messages);
    }

    /**
     * @return list<array<string, string>>
     */
    public function toArray(): array
    {
        return array_map(fn (Message $message): array => $message->toArray(), $this->messages);
    }
}
