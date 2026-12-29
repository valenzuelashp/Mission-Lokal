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

    public function test_strips_xmp_chunks_from_webp_and_updates_riff_size(): void
    {
        $image = base64_decode('UklGRiIAAABXRUJQVlA4IBYAAAAwAQCdASoBAAEAAUAmJaQAA3AA/v89WAAAAA==');
        $imageChunks = substr($image, 12);
        $xmp = '<x:xmpmeta>private location</x:xmpmeta>';
        $exif = 'sensitive exif';
        $xmpChunk = 'XMP '.pack('V', strlen($xmp)).$xmp.(strlen($xmp) % 2 ? "\0" : '');
        $exifChunk = 'EXIF'.pack('V', strlen($exif)).$exif.(strlen($exif) % 2 ? "\0" : '');
        $webp = 'RIFF'.pack('V', strlen($imageChunks) + strlen($xmpChunk) + strlen($exifChunk)).'WEBP'.$xmpChunk.$exifChunk.$imageChunks;
        $path = tempnam(sys_get_temp_dir(), 'img');
        file_put_contents($path, $webp);

        $file = new UploadedFile($path, 'photo.webp', 'image/webp', null, true);
        $sanitized = app(ImageSanitizer::class)->sanitize($file);

        $this->assertStringNotContainsString($xmp, $sanitized['bytes']);
        $this->assertStringNotContainsString('XMP ', $sanitized['bytes']);
        $this->assertStringNotContainsString($exif, $sanitized['bytes']);
        $this->assertStringNotContainsString('EXIF', $sanitized['bytes']);
        $this->assertSame(strlen($sanitized['bytes']) - 8, unpack('V', substr($sanitized['bytes'], 4, 4))[1]);
        $this->assertSame('image/webp', $sanitized['mime']);
    }
}
