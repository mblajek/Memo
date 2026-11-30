<?php

namespace App\Services\Database\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/**
 * A command run by the worker of DatabaseQueue, like the nightly dump, so that it waits for the dumps and restores
 * queued before it, rather than running into them. The worker holds the lock of the operations, which the command
 * then takes again at once.
 */
final readonly class DatabaseCommandJob implements ShouldQueue
{
    /** @param array<string, mixed> $parameters */
    public function __construct(
        public string $command,
        public array $parameters = [],
    ) {
    }

    public function handle(): void
    {
        $code = Artisan::call($this->command, $this->parameters);
        if ($code !== 0) {
            // A failed job, with what the command said, as nobody reads the output of the worker.
            throw new RuntimeException("Command {$this->command} ended with code $code: " . trim(Artisan::output()));
        }
    }
}
