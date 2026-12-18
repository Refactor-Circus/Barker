<?php

declare(strict_types=1);

use RefactorCircus\Barker\Exceptions\InvalidStructuredFieldException;
use RefactorCircus\Barker\Support\StructuredFields;
use RefactorCircus\Barker\Support\StructuredFields\ByteSequence;
use RefactorCircus\Barker\Support\StructuredFields\InnerList;
use RefactorCircus\Barker\Support\StructuredFields\Item;
use RefactorCircus\Barker\Support\StructuredFields\Token;

describe('RFC 8941 examples', function () {
    it('parses a list of tokens', function () {
        $list = StructuredFields::parseList('sugar, tea, rum');

        expect($list)->toHaveCount(3)
            ->and($list[0])->toEqual(new Item(new Token('sugar')))
            ->and($list[2])->toEqual(new Item(new Token('rum')));
    });

    it('parses a list split across field lines once joined', function () {
        expect(StructuredFields::parseList('sugar, tea'.', '.'rum'))
            ->toEqual(StructuredFields::parseList('sugar, tea, rum'));
    });

    it('parses inner lists of strings, including an empty one', function () {
        $list = StructuredFields::parseList('("foo" "bar"), ("baz"), ("bat" "one"), ()');

        expect($list)->toEqual([
            new InnerList([new Item('foo'), new Item('bar')]),
            new InnerList([new Item('baz')]),
            new InnerList([new Item('bat'), new Item('one')]),
            new InnerList([]),
        ]);
    });

    it('parses parameters at both levels of an inner list', function () {
        expect(StructuredFields::parseList('("foo"; a=1;b=2);lvl=5, ("bar" "baz");lvl=1'))->toEqual([
            new InnerList([new Item('foo', ['a' => 1, 'b' => 2])], ['lvl' => 5]),
            new InnerList([new Item('bar'), new Item('baz')], ['lvl' => 1]),
        ]);
    });

    it('parses parameters on items and inner lists', function () {
        expect(StructuredFields::parseList('abc;a=1;b=2; cde_456, (ghi;jk=4 l);q="9";r=w'))->toEqual([
            new Item(new Token('abc'), ['a' => 1, 'b' => 2, 'cde_456' => true]),
            new InnerList([new Item(new Token('ghi'), ['jk' => 4]), new Item(new Token('l'))], ['q' => '9', 'r' => new Token('w')]),
        ]);
    });

    it('parses boolean parameters', function () {
        expect(StructuredFields::parseItem('1; a; b=?0'))->toEqual(new Item(1, ['a' => true, 'b' => false]));
    });

    it('parses a dictionary with a string and a byte sequence', function () {
        expect(StructuredFields::parseDictionary('en="Applepie", da=:w4ZibGV0w6ZydGU=:'))->toEqual([
            'en' => new Item('Applepie'),
            'da' => new Item(new ByteSequence("\xc3\x86blet\xc3\xa6rte")),
        ]);
    });

    it('parses dictionary members that are boolean true', function () {
        expect(StructuredFields::parseDictionary('a=?0, b, c; foo=bar'))->toEqual([
            'a' => new Item(false),
            'b' => new Item(true),
            'c' => new Item(true, ['foo' => new Token('bar')]),
        ]);
    });

    it('parses a decimal and an inner list of tokens', function () {
        expect(StructuredFields::parseDictionary('rating=1.5, feelings=(joy sadness)'))->toEqual([
            'rating' => new Item(1.5),
            'feelings' => new InnerList([new Item(new Token('joy')), new Item(new Token('sadness'))]),
        ]);
    });

    it('parses a mix of items and inner lists with parameters', function () {
        expect(StructuredFields::parseDictionary('a=(1 2), b=3, c=4;aa=bb, d=(5 6);valid'))->toEqual([
            'a' => new InnerList([new Item(1), new Item(2)]),
            'b' => new Item(3),
            'c' => new Item(4, ['aa' => new Token('bb')]),
            'd' => new InnerList([new Item(5), new Item(6)], ['valid' => true]),
        ]);
    });

    it('parses bare items of every type', function (string $input, mixed $expected) {
        expect(StructuredFields::parseItem($input))->toEqual(new Item($expected));
    })->with([
        'integer' => ['5', 5],
        'negative integer' => ['-42', -42],
        'decimal' => ['4.5', 4.5],
        'string' => ['"hello world"', 'hello world'],
        'escaped string' => ['"say \"hi\" \\\\ bye"', 'say "hi" \\ bye'],
        'token' => ['foo123/456', new Token('foo123/456')],
        'byte sequence' => [':cHJldGVuZCB0aGlzIGlzIGJpbmFyeSBjb250ZW50Lg==:', new ByteSequence('pretend this is binary content.')],
        'true' => ['?1', true],
        'false' => ['?0', false],
    ]);

    it('parses an integer with a parameter', function () {
        expect(StructuredFields::parseItem('5; foo=bar'))->toEqual(new Item(5, ['foo' => new Token('bar')]));
    });
});

describe('UCP fields', function () {
    it('parses the UCP-Agent profile member', function () {
        $agent = StructuredFields::parseDictionary('profile="https://platform.example/.well-known/ucp"');

        expect($agent['profile'])->toEqual(new Item('https://platform.example/.well-known/ucp'));
    });

    it('parses a Signature-Input dictionary', function () {
        $input = StructuredFields::parseDictionary('sig-b24=("@status" "content-type" "content-digest" "content-length");created=1618884473;keyid="test-key-ecc-p256"');

        expect($input['sig-b24'])->toBeInstanceOf(InnerList::class)
            ->and($input['sig-b24']->items)->toHaveCount(4)
            ->and($input['sig-b24']->parameter('created'))->toBe(1618884473)
            ->and($input['sig-b24']->parameter('keyid'))->toBe('test-key-ecc-p256');
    });
});

describe('serialising', function () {
    it('round trips the RFC 8941 dictionaries', function (string $field) {
        expect(StructuredFields::serializeDictionary(StructuredFields::parseDictionary($field)))->toBe($field);
    })->with([
        'en="Applepie", da=:w4ZibGV0w6ZydGU=:',
        'a=?0, b, c;foo=bar',
        'rating=1.5, feelings=(joy sadness)',
        'a=(1 2), b=3, c=4;aa=bb, d=(5 6);valid',
    ]);

    it('round trips the RFC 8941 lists', function (string $field) {
        expect(StructuredFields::serializeList(StructuredFields::parseList($field)))->toBe($field);
    })->with([
        'sugar, tea, rum',
        '("foo" "bar"), ("baz"), ("bat" "one"), ()',
        '("foo";a=1;b=2);lvl=5, ("bar" "baz");lvl=1',
        'abc;a=1;b=2;cde_456, (ghi;jk=4 l);q="9";r=w',
    ]);

    it('serialises plain values as items', function () {
        expect(StructuredFields::serializeDictionary(['profile' => 'https://p.example/x', 'n' => 3, 'ok' => true, 'off' => false]))
            ->toBe('profile="https://p.example/x", n=3, ok, off=?0')
            ->and(StructuredFields::serializeItem(2.0))->toBe('2.0')
            ->and(StructuredFields::serializeItem(1.23456))->toBe('1.235')
            ->and(StructuredFields::serializeItem('a "q" \\'))->toBe('"a \"q\" \\\\"');
    });

    it('refuses values it cannot serialise', function (mixed $value) {
        expect(fn () => StructuredFields::serializeItem($value))->toThrow(InvalidStructuredFieldException::class);
    })->with([
        'non-ascii string' => ['caf'."\xc3\xa9"],
        'huge integer' => [1_000_000_000_000_000],
        'huge decimal' => [1e13],
        'bad token' => [new Token('1abc')],
    ]);

    it('refuses an invalid key', function () {
        expect(fn () => StructuredFields::serializeDictionary(['Upper' => 1]))->toThrow(InvalidStructuredFieldException::class);
    });
});

describe('malformed input', function () {
    it('rejects malformed dictionaries', function (string $input) {
        expect(fn () => StructuredFields::parseDictionary($input))->toThrow(InvalidStructuredFieldException::class);
    })->with([
        'uppercase key' => ['Profile="x"'],
        'trailing comma' => ['a=1,'],
        'missing comma' => ['a=1 b=2'],
        'unterminated string' => ['a="open'],
        'bad escape' => ['a="\\n"'],
        'non-ascii string' => ["a=\"caf\xc3\xa9\""],
        'empty value' => ['a='],
        'unterminated inner list' => ['a=(1 2'],
        'items run together' => ['a=(1"x")'],
        'bad boolean' => ['a=?2'],
        'bad byte sequence' => ['a=:not base64:'],
        'integer too long' => ['a=1234567890123456'],
        'decimal too precise' => ['a=1.2345'],
        'decimal without fraction' => ['a=1.'],
        'lone minus' => ['a=-'],
    ]);

    it('rejects malformed items', function (string $input) {
        expect(fn () => StructuredFields::parseItem($input))->toThrow(InvalidStructuredFieldException::class);
    })->with([
        'trailing garbage' => ['1 2'],
        'empty' => [''],
        'unquoted url' => ['https://x'.' y'],
    ]);

    it('names the offset it stopped at', function () {
        try {
            StructuredFields::parseDictionary('a=1, B=2');
        } catch (InvalidStructuredFieldException $exception) {
            expect($exception->offset)->toBe(5);

            return;
        }

        $this->fail('No exception was thrown.');
    });

    it('treats surrounding spaces as insignificant', function () {
        expect(StructuredFields::parseDictionary('  a=1 ,	b=2  '))->toEqual(['a' => new Item(1), 'b' => new Item(2)])
            ->and(StructuredFields::parseDictionary(''))->toBe([]);
    });
});
