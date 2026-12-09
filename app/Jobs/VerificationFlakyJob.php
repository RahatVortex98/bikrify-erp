<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use RuntimeException;

/** Phase 10 verification probe: fails until the configured attempt count, then succeeds. */
final class VerificationFlakyJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public string $marker, public string $outputFile, public int $failTimes = 2) {}

    public function handle(): void
    {
        if ($this->attempts() <= $this->failTimes) {
            throw new RuntimeException('Flaky probe failure on attempt '.$this->attempts());
        }
        file_put_contents($this->outputFile, $this->marker."\n", FILE_APPEND);
    }
}
