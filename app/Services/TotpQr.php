<?php

namespace App\Services;

use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;

/**
 * The otpauth link as a QR code for an authenticator app. Drawn here as inline SVG:
 * the link holds the secret, so it never goes to a QR service elsewhere.
 */
class TotpQr
{
    public static function svg(string $otpauthUri, int $size = 168): string
    {
        $svg = (new Writer(new ImageRenderer(new RendererStyle($size, 1), new SvgImageBackEnd)))->writeString($otpauthUri);

        return trim((string) preg_replace('/^<\?xml[^>]*\?>/', '', $svg));
    }
}
