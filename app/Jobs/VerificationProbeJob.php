<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Phase 10 verification probe: appends a marker line to a file when processed. */
final class VerificationProbeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public function __construct(public string $marker, public string $outputFile) {}

    public function handle(): void
    {
        file_put_contents($this->outputFile, $this->marker."\n", FILE_APPEND);
    }
}
