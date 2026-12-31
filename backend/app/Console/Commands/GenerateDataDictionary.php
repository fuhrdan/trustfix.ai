<?php

namespace App\Console\Commands;

use App\Services\TrustFixSchemaSnapshot;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

final class GenerateDataDictionary extends Command
{
    protected $signature = 'trustfix:data-dictionary {--expect-database= : Exact intended database name (required)}';
    protected $description = 'Write a metadata-only MySQL/MariaDB schema snapshot to stdout';

    public function handle(TrustFixSchemaSnapshot $collector): int
    {
        $expected = (string) $this->option('expect-database');
        if ($expected === '') {
            fwrite(STDERR, "STOP: --expect-database is required.\n");
            return self::FAILURE;
        }
        try {
            $snapshot = $collector->capture(DB::connection(), $expected);
            fwrite(STDOUT, json_encode($snapshot, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
            return self::SUCCESS;
        } catch (Throwable $e) {
            fwrite(STDERR, "STOP: Metadata capture failed (".get_class($e)."). Verify database, permissions and driver privately.\n");
            return self::FAILURE;
        }
    }
}
