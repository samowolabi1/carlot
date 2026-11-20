<?php

namespace App\Domain\Support;

/**
 * The CarYard logo files (public/brand, from the brand kit) for places that can't draw the Vue `Logo` component:
 * emails (a PNG at a full URL: many mail apps block SVG), PDFs (dompdf reads an embedded data URI) and share images.
 */
final class Brand
{
    /** @var array<string, string> */
    private static array $dataUris = [];

    /** Horizontal logo PNG (516 × 128): `default` on light, `reverse` on dark, `mono` one colour. */
    public static function logoPath(string $variant = 'default'): string
    {
        $suffix = in_array($variant, ['reverse', 'mono'], true) ? "-{$variant}" : '';

        return public_path("brand/png/caryard-logo-horizontal{$suffix}.png");
    }

    public static function logoUrl(string $variant = 'default'): string
    {
        return asset('brand/png/'.basename(self::logoPath($variant)));
    }

    /** The logo as a data URI for dompdf (no file access or network needed while rendering). */
    public static function logoDataUri(string $variant = 'default'): string
    {
        return self::$dataUris[$variant] ??= 'data:image/png;base64,'.base64_encode((string) @file_get_contents(self::logoPath($variant)));
    }
}
