<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Support;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use RefactorCircus\Barker\Domains\Signing\Contracts\KeyStore;
use RefactorCircus\Barker\Domains\Signing\Data\SigningKey;
use RefactorCircus\Barker\Domains\Signing\Enums\KeyStatus;
use RefactorCircus\Barker\Exceptions\InvalidSigningKeyException;
use Throwable;

/**
 * The keys in `barker.signing.keys`: entries of
 * `{pem?|path?, status: active|retiring, created_at?}`, `pem` winning over
 * `path`.
 *
 * An entry that cannot be used (unreadable, an unsupported type, Ed25519
 * without sodium, a bad status or date) is skipped with one warning naming
 * its index, never its material. The keys are loaded once per distinct
 * config value, so a long-running worker does not re-read them per
 * request; a key file changed in place needs a restart.
 */
final class ConfigKeyStore implements KeyStore
{
    public const string CONFIG_KEY = 'barker.signing.keys';

    /**
     * @var list<SigningKey>
     */
    private array $keys = [];

    private ?string $fingerprint = null;

    public function published(): array
    {
        $entries = config(self::CONFIG_KEY, []);
        $entries = is_array($entries) ? $entries : [];
        $fingerprint = hash('sha256', (string) json_encode($entries));

        if ($fingerprint !== $this->fingerprint) {
            $this->keys = $this->load($entries);
            $this->fingerprint = $fingerprint;
        }

        return $this->keys;
    }

    public function active(): ?SigningKey
    {
        $first = $this->published()[0] ?? null;

        return $first?->isActive() === true ? $first : null;
    }

    /**
     * @param  array<array-key, mixed>  $entries
     * @return list<SigningKey>
     *
     * @throws InvalidSigningKeyException when more than one key is active
     */
    private function load(array $entries): array
    {
        $active = [];
        $retiring = [];

        foreach ($entries as $index => $entry) {
            try {
                $key = $this->keyFrom($entry);
            } catch (InvalidSigningKeyException $exception) {
                Log::warning(sprintf('Barker skipped signing key %s (%s.%s): %s', $index, self::CONFIG_KEY, $index, $exception->getMessage()), ['index' => $index]);

                continue;
            }

            if (isset($active[$key->kid]) || isset($retiring[$key->kid])) {
                continue;
            }

            if ($key->isActive()) {
                $active[$key->kid] = $key;
            } else {
                $retiring[$key->kid] = $key;
            }
        }

        if (count($active) > 1) {
            throw new InvalidSigningKeyException(sprintf('Invalid Barker configuration [%s]: at most one signing key may be active; mark the others retiring.', self::CONFIG_KEY));
        }

        return [...array_values($active), ...array_values($retiring)];
    }

    /**
     * @throws InvalidSigningKeyException
     */
    private function keyFrom(mixed $entry): SigningKey
    {
        if (! is_array($entry)) {
            throw new InvalidSigningKeyException('the entry is not an array.');
        }

        $status = KeyStatus::tryFrom(is_string($entry['status'] ?? null) ? $entry['status'] : '')
            ?? throw new InvalidSigningKeyException('status must be active or retiring.');

        return SigningKey::fromPem($this->pemOf($entry), $status, $this->createdAt($entry['created_at'] ?? null));
    }

    /**
     * @param  array<array-key, mixed>  $entry
     *
     * @throws InvalidSigningKeyException
     */
    private function pemOf(array $entry): string
    {
        if (is_string($entry['pem'] ?? null) && trim($entry['pem']) !== '') {
            return $entry['pem'];
        }

        $path = $entry['path'] ?? null;

        if (! is_string($path) || $path === '') {
            throw new InvalidSigningKeyException('the entry has neither pem nor path.');
        }

        $pem = is_file($path) && is_readable($path) ? file_get_contents($path) : false;

        return $pem === false ? throw new InvalidSigningKeyException('the key file cannot be read.') : $pem;
    }

    /**
     * @throws InvalidSigningKeyException
     */
    private function createdAt(mixed $value): ?CarbonImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (! is_string($value) && ! is_int($value)) {
            throw new InvalidSigningKeyException('created_at is not a date.');
        }

        try {
            return is_int($value) ? CarbonImmutable::createFromTimestamp($value) : CarbonImmutable::parse($value);
        } catch (Throwable) {
            throw new InvalidSigningKeyException('created_at is not a date.');
        }
    }
}
