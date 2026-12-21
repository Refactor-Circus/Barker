<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Domains\Signing\Console;

use Illuminate\Console\Command;
use RefactorCircus\Barker\Domains\Signing\Contracts\KeyStore;
use RefactorCircus\Barker\Exceptions\InvalidSigningKeyException;

/**
 * Fails (exit 1) with a warning when the active key is older than
 * `barker.signing.rotation_days`, so a scheduler or CI check can nag
 * about rotation. Anything else exits 0.
 */
final class CheckKeysCommand extends Command
{
    protected $signature = 'barker:keys:check';

    protected $description = 'Warn when the active Barker signing key is due for rotation';

    public function handle(KeyStore $keys): int
    {
        try {
            $active = $keys->active();
        } catch (InvalidSigningKeyException $exception) {
            $this->components->error(__('barker::signing.check.invalid', ['reason' => $exception->getMessage()]));

            return self::FAILURE;
        }

        if ($active === null) {
            $this->components->info(__('barker::signing.check.none'));

            return self::SUCCESS;
        }

        if ($active->createdAt === null) {
            $this->components->info(__('barker::signing.check.unknown_age', ['kid' => $active->kid]));

            return self::SUCCESS;
        }

        $limit = (int) config('barker.signing.rotation_days', 90);
        $days = (int) floor($active->createdAt->diffInDays(now(), true));
        $replace = ['kid' => $active->kid, 'days' => (string) $days, 'limit' => (string) $limit];

        if ($active->createdAt->lessThan(now()->subDays($limit))) {
            $this->components->warn(__('barker::signing.check.due', $replace));

            return self::FAILURE;
        }

        $this->components->info(__('barker::signing.check.ok', $replace));

        return self::SUCCESS;
    }
}
