<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $disk = Storage::disk('local');

        if (Schema::hasTable('concern_media')) {
            DB::table('concern_media')
                ->where('storage_key', 'like', 'private/concerns/%')
                ->orderBy('id')
                ->chunk(100, function ($rows) use ($disk) {
                    foreach ($rows as $row) {
                        $legacyKey = (string) $row->storage_key;
                        $canonicalKey = substr($legacyKey, strlen('private/'));
                        $this->copyWithoutDeleting($disk, $legacyKey, $canonicalKey);
                        if ($disk->exists($canonicalKey)) {
                            DB::table('concern_media')->where('id', $row->id)->update(['storage_key' => $canonicalKey]);
                        }
                    }
                });
        }

        if (Schema::hasTable('mission_proof_media')) {
            DB::table('mission_proof_media')
                ->where('storage_key', 'like', 'private/proofs/%')
                ->orderBy('id')
                ->chunk(100, function ($rows) use ($disk) {
                    foreach ($rows as $row) {
                        $legacyKey = (string) $row->storage_key;
                        $canonicalKey = substr($legacyKey, strlen('private/'));
                        $this->copyWithoutDeleting($disk, $legacyKey, $canonicalKey);
                        if ($disk->exists($canonicalKey)) {
                            DB::table('mission_proof_media')->where('id', $row->id)->update(['storage_key' => $canonicalKey]);
                        }
                    }
                });
        }

        foreach ($disk->allFiles('private/concerns') as $legacyKey) {
            $canonicalKey = 'concerns/'.substr($legacyKey, strlen('private/concerns/'));
            $this->copyWithoutDeleting($disk, $legacyKey, $canonicalKey);
        }

        foreach ($disk->allFiles('private/proofs') as $legacyKey) {
            $canonicalKey = 'proofs/'.substr($legacyKey, strlen('private/proofs/'));
            $this->copyWithoutDeleting($disk, $legacyKey, $canonicalKey);
        }
    }

    public function down(): void
    {
        // Non-destructive normalization: leave copied files and database keys intact.
    }

    private function copyWithoutDeleting($disk, string $sourceKey, string $targetKey): void
    {
        if ($disk->exists($targetKey) || ! $disk->exists($sourceKey)) {
            return;
        }

        $stream = $disk->readStream($sourceKey);
        if (! is_resource($stream)) {
            return;
        }

        try {
            $disk->writeStream($targetKey, $stream);
        } finally {
            fclose($stream);
        }
    }
};
