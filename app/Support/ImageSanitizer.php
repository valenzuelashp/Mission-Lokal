<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use InvalidArgumentException;

class ImageSanitizer
{
    public function sanitize(UploadedFile $file): array
    {
        $bytes = file_get_contents($file->getRealPath() ?: $file->getPathname());
        if (! is_string($bytes) || $bytes === '') {
            throw new InvalidArgumentException('The uploaded image could not be read.');
        }

        $mime = $this->detectMime($bytes);
        if (! in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) {
            throw new InvalidArgumentException('The uploaded file is not a valid JPEG, PNG, or WebP image.');
        }

        return [
            'bytes' => $this->stripMetadata($bytes, $mime),
            'mime' => $mime,
            'extension' => match ($mime) {
                'image/jpeg' => 'jpg',
                'image/png' => 'png',
                'image/webp' => 'webp',
            },
        ];
    }

    private function detectMime(string $bytes): ?string
    {
        $detector = new \finfo(FILEINFO_MIME_TYPE);
        return $detector->buffer(substr($bytes, 0, 256)) ?: null;
    }

    private function stripMetadata(string $bytes, string $mime): string
    {
        if ($mime === 'image/jpeg') {
            return $this->stripJpegMetadata($bytes);
        }
        if ($mime === 'image/png') {
            return $this->stripPngMetadata($bytes);
        }
        if ($mime === 'image/webp') {
            return $this->stripWebpMetadata($bytes);
        }
        return $bytes;
    }

    private function stripJpegMetadata(string $bytes): string
    {
        if (substr($bytes, 0, 2) !== "\xFF\xD8") {
            return $bytes;
        }

        $output = substr($bytes, 0, 2);
        $offset = 2;
        $length = strlen($bytes);

        while ($offset + 4 <= $length) {
            if ($bytes[$offset] !== "\xFF") {
                $output .= substr($bytes, $offset);
                break;
            }

            $marker = ord($bytes[$offset + 1]);
            if ($marker === 0xDA) {
                $output .= substr($bytes, $offset);
                break;
            }

            $segmentLength = unpack('n', substr($bytes, $offset + 2, 2))[1] ?? 0;
            if ($segmentLength < 2 || $offset + 2 + $segmentLength > $length) {
                $output .= substr($bytes, $offset);
                break;
            }

            $remove = in_array($marker, [0xE1, 0xE2, 0xED, 0xEE], true);
            if (! $remove) {
                $output .= substr($bytes, $offset, 2 + $segmentLength);
            }

            $offset += 2 + $segmentLength;
        }

        return $output;
    }

    private function stripPngMetadata(string $bytes): string
    {
        if (substr($bytes, 0, 8) !== "\x89PNG\x0D\x0A\x1A\x0A") {
            return $bytes;
        }

        $output = substr($bytes, 0, 8);
        $offset = 8;
        $length = strlen($bytes);

        while ($offset + 12 <= $length) {
            $chunkLength = unpack('N', substr($bytes, $offset, 4))[1] ?? 0;
            $type = substr($bytes, $offset + 4, 4);
            $total = 12 + $chunkLength;
            if ($offset + $total > $length) {
                $output .= substr($bytes, $offset);
                break;
            }

            if (! in_array($type, ['tEXt', 'zTXt', 'iTXt', 'eXIf', 'tIME'], true)) {
                $output .= substr($bytes, $offset, $total);
            }
            $offset += $total;
        }

        return $output;
    }

    private function stripWebpMetadata(string $bytes): string
    {
        if (substr($bytes, 0, 4) !== 'RIFF' || substr($bytes, 8, 4) !== 'WEBP') {
            return $bytes;
        }

        $output = substr($bytes, 0, 12);
        $offset = 12;
        $length = strlen($bytes);
        while ($offset + 8 <= $length) {
            $type = substr($bytes, $offset, 4);
            $chunkLength = unpack('V', substr($bytes, $offset + 4, 4))[1] ?? 0;
            $paddedLength = $chunkLength + ($chunkLength % 2);
            if ($offset + 8 + $paddedLength > $length) {
                $output .= substr($bytes, $offset);
                break;
            }

            if (! in_array($type, ['EXIF', 'XMP '], true)) {
                $output .= substr($bytes, $offset, 8 + $paddedLength);
            }
            $offset += 8 + $paddedLength;
        }

        $riffSize = strlen($output) - 8;
        $output = substr($output, 0, 4).pack('V', $riffSize).substr($output, 8);
        return $output;
    }
}
