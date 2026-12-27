<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class OperationsStatus extends Command
{
    protected $signature = 'app:operations-status';

    protected $description = 'Report queue, failed-job, SMS, storage, and database health.';

    public function handle(): int
    {
        $database = true;
        try {
            DB::select('select 1');
        } catch (\Throwable $exception) {
            $database = false;
        }

        $queuedJobs = Schema::hasTable('jobs') ? DB::table('jobs')->count() : null;
        $failedJobs = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : null;
        $smsSent = Schema::hasTable('mission_personnel')
            ? DB::table('mission_personnel')->whereNotNull('sms_sent_at')->count()
            : null;
        $privateStorageReadable = Storage::disk('local')->exists('.gitkeep') || is_dir(storage_path('app/private'));

        $status = [
            'database' => $database ? 'healthy' : 'failed',
            'queued_jobs' => $queuedJobs,
            'failed_jobs' => $failedJobs,
            'sms_sent_assignments' => $smsSent,
            'private_storage_available' => $privateStorageReadable,
            'sms_driver' => config('services.sms.driver'),
        ];

        $this->table(array_keys($status), [array_values($status)]);

        return $database && ($failedJobs ?? 0) === 0 ? self::SUCCESS : self::FAILURE;
    }
}
