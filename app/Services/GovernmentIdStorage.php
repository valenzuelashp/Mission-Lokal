<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Support\ImageSanitizer;

class GovernmentIdStorage
{
    public function storeEncrypted(UploadedFile $file): string
    {
        $raw = file_get_contents($file->getRealPath() ?: $file->getPathname());
        if (! is_string($raw)) {
            throw new \RuntimeException('The uploaded government ID could not be read.');
        }

        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($raw);

        if (in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            $sanitized = app(ImageSanitizer::class)->sanitize($file);
            $raw = $sanitized['bytes'];
            $extension = $sanitized['extension'];
        } else {
            $extension = strtolower($file->getClientOriginalExtension() ?: 'bin');
        }
        $cleanName = time() . '_' . Str::random(10) . '.' . $extension . '.enc';
        $path = 'government_ids/' . $cleanName;

        if (! Storage::disk('local')->put($path, Crypt::encrypt($raw))) {
            throw new \RuntimeException('The encrypted government ID could not be saved.');
        }

        return $path;
    }
}
