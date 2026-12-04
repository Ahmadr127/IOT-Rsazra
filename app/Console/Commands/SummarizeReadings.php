<?php

namespace App\Console\Commands;

use App\Services\ReadingSummaries;
use Illuminate\Console\Command;

// mqtt:listen already does this every 10 minutes; run by hand to catch up.
class SummarizeReadings extends Command
{
    protected $signature = 'readings:summarize';

    protected $description = 'Build hourly min/avg/max summaries and remove expired readings';

    public function handle(ReadingSummaries $summaries): int
    {
        $this->info($summaries->run().' hourly rows written.');

        return self::SUCCESS;
    }
}
