<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Console;

use Illuminate\Console\Command;
use RefactorCircus\Barker\Domains\Signing\Data\SigningKey;
use RefactorCircus\Barker\Domains\Signing\Enums\KeyType;

/**
 * Prints a new private signing key, its `kid` and a config entry for it.
 * It writes nothing: the operator stores the PEM as a secret.
 */
final class GenerateKeyCommand extends Command
{
    protected $signature = 'barker:keys:generate {--type=ec : The key type, ec (ES256) or ed25519 (EdDSA, needs ext-sodium)}';

    protected $description = 'Generate a Barker signing key and print it, writing nothing';

    public function handle(): int
    {
        $option = $this->option('type');
        $type = KeyType::tryFrom(is_string($option) ? strtolower($option) : '');

        if ($type === null) {
            $this->components->error(__('barker::signing.generate.invalid_type', ['type' => is_string($option) ? $option : '']));

            return self::INVALID;
        }

        if (! $type->isAvailable()) {
            $this->components->error(__('barker::signing.generate.unavailable'));

            return self::FAILURE;
        }

        $pem = SigningKey::generatePem($type);
        $key = SigningKey::fromPem($pem);

        $this->line(__('barker::signing.generate.private_key'));
        $this->newLine();
        $this->line(rtrim($pem));
        $this->newLine();
        $this->line(__('barker::signing.generate.kid', ['kid' => $key->kid]));
        $this->newLine();
        $this->line(__('barker::signing.generate.config'));
        $this->newLine();
        $this->line(sprintf(
            "'keys' => [\n    ['pem' => env('BARKER_SIGNING_KEY'), 'status' => 'active', 'created_at' => '%s'], // %s\n],",
            now()->toDateString(),
            $key->kid,
        ));

        return self::SUCCESS;
    }
}
