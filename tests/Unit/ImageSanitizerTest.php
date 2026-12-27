<?php

namespace Tests\Unit;

use App\Support\ImageSanitizer;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Tests\TestCase;

class ImageSanitizerTest extends TestCase
{
    public function test_rejects_non_image_bytes(): void
    {
        $file = UploadedFile::fake()->createWithContent('document.jpg', 'not an image');

        $this->expectException(InvalidArgumentException::class);
        app(ImageSanitizer::class)->sanitize($file);
    }

    public function test_strips_exif_segment_from_jpeg(): void
    {
        $jpeg = "\xFF\xD8"
            ."\xFF\xE1\x00\x1AExif\x00\x00".str_repeat("\x01", 20)
            ."\xFF\xDA\x00\x08"
            .str_repeat("\x00", 32);
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, $jpeg);

        $file = new UploadedFile($path, 'photo.jpg', 'image/jpeg', null, true);
        $sanitized = app(ImageSanitizer::class)->sanitize($file);

        $this->assertStringNotContainsString('Exif', $sanitized['bytes']);
        $this->assertSame('image/jpeg', $sanitized['mime']);
    }
}
