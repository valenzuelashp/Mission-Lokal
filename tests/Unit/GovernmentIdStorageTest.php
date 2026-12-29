<?php

namespace Tests\Unit;

use App\Services\GovernmentIdStorage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Http\UploadedFile;
use RuntimeException;
use Tests\TestCase;

class GovernmentIdStorageTest extends TestCase
{
    public function test_storage_failure_is_reported_instead_of_returning_a_missing_id_path(): void
    {
        $disk = Storage::disk('local');
        $failingDisk = \Mockery::mock($disk)->makePartial();
        $failingDisk->shouldReceive('put')->once()->andReturnFalse();
        Storage::shouldReceive('disk')->with('local')->andReturn($failingDisk);

        $file = UploadedFile::fake()->createWithContent('identity.pdf', "%PDF-1.4\nresident-id");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('The encrypted government ID could not be saved.');

        app(GovernmentIdStorage::class)->storeEncrypted($file);
    }
}
