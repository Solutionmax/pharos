<?php

namespace App\Services;

use GdImage;

/**
 * Draws an uploaded picture again with GD and returns the new file, for the
 * uploads every visitor of a status page downloads (the logos and the favicon).
 * Only the pixels are written: EXIF with the camera and GPS, XMP, text chunks,
 * colour profiles and anything appended after the picture stay behind.
 *
 * The format stays what it was, so the stored name and its extension still
 * match. A PNG keeps its alpha channel or its transparent colour and its
 * palette, a WebP its alpha, and a lossless WebP stays lossless. ICO has no GD
 * codec and carries no EXIF: it is returned as sent. The size limits of the
 * form apply before this runs, so GD never opens a picture larger than the
 * form allows.
 */
class ImageCleaner
{
    /**
     * JPEG and lossy WebP: the first quality whose file stays within the limit
     * the form names. A logo is written at 90; only a noisy photo that would
     * grow past the limit steps down.
     */
    public const LOSSY_QUALITIES = [90, 80, 70, 60];

    /** Lossless; only the time to compress changes. */
    public const PNG_COMPRESSION = 9;

    /** Per type from getimagesize(): the name in a message, GD's reader and writer. */
    protected const FORMATS = [
        IMAGETYPE_PNG => ['PNG', 'imagecreatefrompng', 'imagepng'],
        IMAGETYPE_JPEG => ['JPEG', 'imagecreatefromjpeg', 'imagejpeg'],
        IMAGETYPE_WEBP => ['WebP', 'imagecreatefromwebp', 'imagewebp'],
    ];

    /**
     * The picture as it will be stored.
     *
     * @throws ImageNotCleaned with a message for the person who uploaded it
     */
    public function clean(string $bytes, int $maxBytes = PHP_INT_MAX): string
    {
        $size = @getimagesizefromstring($bytes);
        $type = $size === false ? null : $size[2];
        if ($type === IMAGETYPE_ICO) {
            return $bytes;
        }

        [$name, $reader, $writer] = self::FORMATS[$type] ?? throw ImageNotCleaned::unreadable();
        if (! $this->canDraw($reader, $writer)) {
            throw new ImageNotCleaned(__('This server cannot clean :format pictures: its PHP needs the GD extension with :format support. Upload another format, or ask whoever runs the server to add it.', ['format' => $name]));
        }

        // GD warns about a broken file as well as returning false; the false is what counts.
        $image = @imagecreatefromstring($bytes);
        if ($image === false) {
            throw ImageNotCleaned::unreadable();
        }

        return $this->encode($image, $type, $bytes, $maxBytes) ?? throw ImageNotCleaned::unreadable();
    }

    /** Whether this PHP's GD reads and writes the format; not every build has JPEG and WebP. */
    protected function canDraw(string $reader, string $writer): bool
    {
        return function_exists('imagecreatefromstring') && function_exists($reader) && function_exists($writer);
    }

    private function encode(GdImage $image, int $type, string $original, int $maxBytes): ?string
    {
        if ($type === IMAGETYPE_PNG) {
            // Colour types 4 and 6 carry an alpha channel (byte 25 is the colour
            // type in IHDR). Only those are written with one: saving alpha on any
            // other picture would grow it, and would drop the transparent colour
            // (tRNS) GD keeps for an RGB or palette PNG.
            imagesavealpha($image, (ord($original[25] ?? "\0") & 4) === 4);

            return $this->write(fn ($stream) => imagepng($image, $stream, self::PNG_COMPRESSION));
        }

        if ($type === IMAGETYPE_WEBP && defined('IMG_WEBP_LOSSLESS') && $this->isLosslessWebp($original)) {
            return $this->write(fn ($stream) => imagewebp($image, $stream, IMG_WEBP_LOSSLESS));
        }

        $bytes = null;
        foreach (self::LOSSY_QUALITIES as $quality) {
            $bytes = $this->write(fn ($stream) => $type === IMAGETYPE_JPEG
                ? imagejpeg($image, $stream, $quality)
                : imagewebp($image, $stream, $quality));
            if ($bytes === null || strlen($bytes) <= $maxBytes) {
                return $bytes;
            }
        }

        return $bytes;
    }

    /** @param callable(resource): bool $draw GD's writer, aimed at the stream it is given */
    private function write(callable $draw): ?string
    {
        $stream = fopen('php://memory', 'w+b');
        if ($stream === false) {
            return null;
        }

        try {
            $written = $draw($stream);
            rewind($stream);
            $bytes = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        return $written && is_string($bytes) && $bytes !== '' ? $bytes : null;
    }

    /** True when the picture data is a VP8L chunk (lossless) rather than VP8 (lossy). */
    private function isLosslessWebp(string $bytes): bool
    {
        $at = 12;
        while ($at + 8 <= strlen($bytes)) {
            $chunk = substr($bytes, $at, 4);
            if ($chunk === 'VP8L' || $chunk === 'VP8 ') {
                return $chunk === 'VP8L';
            }
            $length = unpack('V', substr($bytes, $at + 4, 4));
            if ($length === false) {
                return false;
            }
            // Chunks are padded to an even length.
            $at += 8 + $length[1] + ($length[1] % 2);
        }

        return false;
    }
}
