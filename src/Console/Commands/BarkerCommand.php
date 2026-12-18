<?php

declare(strict_types=1);

namespace RefactorCircus\Barker\Console\Commands;

use Illuminate\Console\Command;

class BarkerCommand extends Command
{
    /**
     * The command signature.
     */
    protected $signature = 'barker:placeholder';

    /**
     * The command description.
     */
    protected $description = 'Placeholder Artisan command shipped by the package barker.';

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        $this->line('Barker placeholder command executed.');

        return self::SUCCESS;
    }
}
