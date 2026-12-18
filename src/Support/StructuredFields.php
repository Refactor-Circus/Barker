<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Support;

use RefactorCircus\Barker\Exceptions\InvalidStructuredFieldException;
use RefactorCircus\Barker\Support\StructuredFields\ByteSequence;
use RefactorCircus\Barker\Support\StructuredFields\InnerList;
use RefactorCircus\Barker\Support\StructuredFields\Item;
use RefactorCircus\Barker\Support\StructuredFields\Token;

/**
 * RFC 8941 Structured Field Values: parsing (§4.2) and serialising (§4.1)
 * Dictionaries, Lists, Inner Lists, Parameters and bare items (String,
 * Token, Integer, Decimal, Boolean, Byte Sequence).
 *
 * `UCP-Agent`, `Signature-Input`, `Signature` and `Content-Digest` are
 * Dictionaries. Malformed input throws `InvalidStructuredFieldException`;
 * a parser never guesses.
 */
final class StructuredFields
{
    private const int MAX_INTEGER = 999_999_999_999_999;

    private int $position = 0;

    private function __construct(private readonly string $input) {}

    /**
     * @return array<string, Item|InnerList>
     */
    public static function parseDictionary(string $input): array
    {
        $parser = new self($input);
        $parser->skipSpaces();
        $dictionary = [];

        while (! $parser->atEnd()) {
            $key = $parser->parseKey();

            if ($parser->peek() === '=') {
                $parser->position++;
                $dictionary[$key] = $parser->parseItemOrInnerList();
            } else {
                $dictionary[$key] = new Item(true, $parser->parseParameters());
            }

            if (! $parser->afterMember()) {
                break;
            }
        }

        $parser->assertEnd();

        return $dictionary;
    }

    /**
     * @return list<Item|InnerList>
     */
    public static function parseList(string $input): array
    {
        $parser = new self($input);
        $parser->skipSpaces();
        $list = [];

        while (! $parser->atEnd()) {
            $list[] = $parser->parseItemOrInnerList();

            if (! $parser->afterMember()) {
                break;
            }
        }

        $parser->assertEnd();

        return $list;
    }

    public static function parseItem(string $input): Item
    {
        $parser = new self($input);
        $parser->skipSpaces();
        $item = $parser->parseSingleItem();
        $parser->skipSpaces();
        $parser->assertEnd();

        return $item;
    }

    /**
     * @param  array<string, Item|InnerList|int|float|string|bool|Token|ByteSequence>  $dictionary
     */
    public static function serializeDictionary(array $dictionary): string
    {
        $members = [];

        foreach ($dictionary as $key => $member) {
            $member = self::wrap($member);
            $serialized = self::serializeKey((string) $key);

            if ($member instanceof Item && $member->value === true) {
                $serialized .= self::serializeParameters($member->parameters);
            } else {
                $serialized .= '='.self::serializeMember($member);
            }

            $members[] = $serialized;
        }

        return implode(', ', $members);
    }

    /**
     * @param  list<Item|InnerList|int|float|string|bool|Token|ByteSequence>  $list
     */
    public static function serializeList(array $list): string
    {
        return implode(', ', array_map(fn (mixed $member): string => self::serializeMember(self::wrap($member)), $list));
    }

    public static function serializeItem(Item|int|float|string|bool|Token|ByteSequence $item): string
    {
        $item = $item instanceof Item ? $item : new Item($item);

        return self::serializeBareItem($item->value).self::serializeParameters($item->parameters);
    }

    public static function serializeInnerList(InnerList $list): string
    {
        return '('.implode(' ', array_map(self::serializeItem(...), $list->items)).')'.self::serializeParameters($list->parameters);
    }

    /**
     * @param  array<string, int|float|string|bool|Token|ByteSequence>  $parameters
     */
    public static function serializeParameters(array $parameters): string
    {
        $serialized = '';

        foreach ($parameters as $key => $value) {
            $serialized .= ';'.self::serializeKey((string) $key);

            if ($value !== true) {
                $serialized .= '='.self::serializeBareItem($value);
            }
        }

        return $serialized;
    }

    public static function serializeBareItem(int|float|string|bool|Token|ByteSequence $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '?1' : '?0',
            is_int($value) => self::serializeInteger($value),
            is_float($value) => self::serializeDecimal($value),
            is_string($value) => self::serializeString($value),
            $value instanceof Token => self::serializeToken($value),
            default => ':'.base64_encode($value->bytes).':',
        };
    }

    private static function wrap(Item|InnerList|int|float|string|bool|Token|ByteSequence $member): Item|InnerList
    {
        return $member instanceof Item || $member instanceof InnerList ? $member : new Item($member);
    }

    private static function serializeMember(Item|InnerList $member): string
    {
        return $member instanceof InnerList ? self::serializeInnerList($member) : self::serializeItem($member);
    }

    private static function serializeKey(string $key): string
    {
        if (preg_match('/^[a-z*][a-z0-9_\-.*]*$/', $key) !== 1) {
            throw InvalidStructuredFieldException::unserialisable(sprintf('[%s] is not a valid key.', $key));
        }

        return $key;
    }

    private static function serializeInteger(int $value): string
    {
        if ($value > self::MAX_INTEGER || $value < -self::MAX_INTEGER) {
            throw InvalidStructuredFieldException::unserialisable('the integer is out of range.');
        }

        return (string) $value;
    }

    private static function serializeDecimal(float $value): string
    {
        $rounded = round($value, 3, PHP_ROUND_HALF_EVEN);

        if (! is_finite($rounded) || abs($rounded) >= 1_000_000_000_000) {
            throw InvalidStructuredFieldException::unserialisable('the decimal is out of range.');
        }

        $serialized = rtrim(rtrim(number_format($rounded, 3, '.', ''), '0'), '.');

        return str_contains($serialized, '.') ? $serialized : $serialized.'.0';
    }

    private static function serializeString(string $value): string
    {
        if (preg_match('/^[\x20-\x7e]*$/', $value) !== 1) {
            throw InvalidStructuredFieldException::unserialisable('strings hold printable ASCII only.');
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }

    private static function serializeToken(Token $token): string
    {
        if (preg_match('/^[A-Za-z*][!#$%&\'*+\-.^_`|~0-9A-Za-z:\/]*$/', $token->value) !== 1) {
            throw InvalidStructuredFieldException::unserialisable(sprintf('[%s] is not a valid token.', $token->value));
        }

        return $token->value;
    }

    /**
     * After a list or dictionary member: true when another member follows
     * a comma, false at the end of the input.
     */
    private function afterMember(): bool
    {
        $this->skipOptionalWhitespace();

        if ($this->atEnd()) {
            return false;
        }

        if ($this->peek() !== ',') {
            throw $this->error('expected a comma between members');
        }

        $this->position++;
        $this->skipOptionalWhitespace();

        if ($this->atEnd()) {
            throw $this->error('trailing comma');
        }

        return true;
    }

    private function parseItemOrInnerList(): Item|InnerList
    {
        return $this->peek() === '(' ? $this->parseInnerList() : $this->parseSingleItem();
    }

    private function parseInnerList(): InnerList
    {
        $this->position++;
        $items = [];

        while (! $this->atEnd()) {
            $this->skipSpaces();

            if ($this->peek() === ')') {
                $this->position++;

                return new InnerList($items, $this->parseParameters());
            }

            $items[] = $this->parseSingleItem();

            if (! in_array($this->peek(), [' ', ')'], true)) {
                throw $this->error('expected a space or ) in an inner list');
            }
        }

        throw $this->error('unterminated inner list');
    }

    private function parseSingleItem(): Item
    {
        $value = $this->parseBareItem();

        return new Item($value, $this->parseParameters());
    }

    /**
     * @return array<string, int|float|string|bool|Token|ByteSequence>
     */
    private function parseParameters(): array
    {
        $parameters = [];

        while ($this->peek() === ';') {
            $this->position++;
            $this->skipSpaces();
            $key = $this->parseKey();
            $value = true;

            if ($this->peek() === '=') {
                $this->position++;
                $value = $this->parseBareItem();
            }

            $parameters[$key] = $value;
        }

        return $parameters;
    }

    private function parseKey(): string
    {
        if (preg_match('/\G[a-z*][a-z0-9_\-.*]*/', $this->input, $match, 0, $this->position) !== 1) {
            throw $this->error('expected a key');
        }

        $this->position += strlen($match[0]);

        return $match[0];
    }

    private function parseBareItem(): int|float|string|bool|Token|ByteSequence
    {
        $char = $this->peek();

        return match (true) {
            $char === '-' || ($char !== null && ctype_digit($char)) => $this->parseNumber(),
            $char === '"' => $this->parseString(),
            $char === '*' || ($char !== null && ctype_alpha($char)) => $this->parseToken(),
            $char === ':' => $this->parseByteSequence(),
            $char === '?' => $this->parseBoolean(),
            default => throw $this->error('expected a bare item'),
        };
    }

    private function parseNumber(): int|float
    {
        if (preg_match('/\G(-?)(\d+)(?:\.(\d*))?/', $this->input, $match, 0, $this->position) !== 1) {
            throw $this->error('expected a digit');
        }

        $integer = $match[2];
        $isDecimal = isset($match[3]);

        if (! $isDecimal) {
            if (strlen($integer) > 15) {
                throw $this->error('integer has more than 15 digits');
            }

            $this->position += strlen($match[0]);

            return (int) ($match[1].$integer);
        }

        $fraction = $match[3];

        if (strlen($integer) > 12 || $fraction === '' || strlen($fraction) > 3) {
            throw $this->error('decimal is out of range');
        }

        $this->position += strlen($match[0]);

        return (float) ($match[1].$integer.'.'.$fraction);
    }

    private function parseString(): string
    {
        $this->position++;
        $value = '';

        while (! $this->atEnd()) {
            $char = $this->input[$this->position++];

            if ($char === '\\') {
                $next = $this->peek();

                if ($next !== '"' && $next !== '\\') {
                    throw $this->error('invalid escape in a string');
                }

                $value .= $next;
                $this->position++;

                continue;
            }

            if ($char === '"') {
                return $value;
            }

            $code = ord($char);

            if ($code < 0x20 || $code > 0x7E) {
                throw $this->error('strings hold printable ASCII only');
            }

            $value .= $char;
        }

        throw $this->error('unterminated string');
    }

    private function parseToken(): Token
    {
        if (preg_match('/\G[A-Za-z*][!#$%&\'*+\-.^_`|~0-9A-Za-z:\/]*/', $this->input, $match, 0, $this->position) !== 1) {
            throw $this->error('expected a token');
        }

        $this->position += strlen($match[0]);

        return new Token($match[0]);
    }

    private function parseByteSequence(): ByteSequence
    {
        if (preg_match('/\G:([A-Za-z0-9+\/=]*):/', $this->input, $match, 0, $this->position) !== 1) {
            throw $this->error('invalid byte sequence');
        }

        $bytes = base64_decode($match[1], true);

        if ($bytes === false) {
            throw $this->error('invalid base64 in a byte sequence');
        }

        $this->position += strlen($match[0]);

        return new ByteSequence($bytes);
    }

    private function parseBoolean(): bool
    {
        $value = substr($this->input, $this->position + 1, 1);

        if ($value !== '0' && $value !== '1') {
            throw $this->error('invalid boolean');
        }

        $this->position += 2;

        return $value === '1';
    }

    private function peek(): ?string
    {
        return $this->position < strlen($this->input) ? $this->input[$this->position] : null;
    }

    private function atEnd(): bool
    {
        return $this->position >= strlen($this->input);
    }

    private function skipSpaces(): void
    {
        while ($this->peek() === ' ') {
            $this->position++;
        }
    }

    private function skipOptionalWhitespace(): void
    {
        while ($this->peek() === ' ' || $this->peek() === "\t") {
            $this->position++;
        }
    }

    private function assertEnd(): void
    {
        $this->skipSpaces();

        if (! $this->atEnd()) {
            throw $this->error('unexpected trailing characters');
        }
    }

    private function error(string $reason): InvalidStructuredFieldException
    {
        return InvalidStructuredFieldException::at($this->position, $reason);
    }
}
