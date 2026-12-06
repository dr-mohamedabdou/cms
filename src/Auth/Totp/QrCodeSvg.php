<?php

declare(strict_types=1);

namespace Cms\Auth\Totp;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/**
 * Renders a QR code as a small SVG data URI (ADR-024), built from the
 * encoder's module matrix so no image extension (GD, Imagick, XMLWriter) is
 * needed. The page shows it in an <img>, which the CSP allows (img-src data:).
 */
final class QrCodeSvg
{
    private const int QUIET_ZONE = 4;

    private function __construct() {}

    public static function dataUri(string $text): string
    {
        $matrix = Encoder::encode($text, ErrorCorrectionLevel::M(), Encoder::DEFAULT_BYTE_MODE_ENCODING)->getMatrix();
        $size = $matrix->getWidth() + 2 * self::QUIET_ZONE;
        $path = '';
        for ($y = 0; $y < $matrix->getHeight(); ++$y) {
            for ($x = 0; $x < $matrix->getWidth(); ++$x) {
                if ($matrix->get($x, $y) === 1) {
                    $path .= 'M' . ($x + self::QUIET_ZONE) . ' ' . ($y + self::QUIET_ZONE) . 'h1v1h-1z';
                }
            }
        }
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $size . ' ' . $size . '" shape-rendering="crispEdges">'
            . '<rect width="100%" height="100%" fill="#fff"/><path fill="#000" d="' . $path . '"/></svg>';

        return 'data:image/svg+xml;base64,' . base64_encode($svg);
    }
}
