<?php

namespace App\Modules\Catalog\Support;

use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/**
 * Product descriptions are HTML from B2B (or an admin override) rendered as-is
 * on the storefront. Keep formatting, drop scripts, styles, handlers and every
 * attribute except https/http link and https image targets.
 */
final class ProductDescription
{
    private const ELEMENTS = [
        'p', 'br', 'hr', 'div', 'span', 'blockquote',
        'h2', 'h3', 'h4', 'h5', 'h6',
        'strong', 'b', 'em', 'i', 'u', 's', 'small', 'sub', 'sup',
        'ul', 'ol', 'li',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'caption',
    ];

    /** Unwrapped (children kept), not dropped. h1 would compete with the page title. */
    private const UNWRAP = ['h1', 'font', 'center', 'section', 'article', 'header', 'footer', 'main', 'label', 'mark', 'code', 'pre'];

    private static ?HtmlSanitizer $sanitizer = null;

    public static function clean(?string $html): ?string
    {
        if ($html === null) {
            return null;
        }

        $clean = trim(self::sanitizer()->sanitize($html));

        return $clean === '' ? null : $clean;
    }

    private static function sanitizer(): HtmlSanitizer
    {
        if (self::$sanitizer !== null) {
            return self::$sanitizer;
        }

        $config = (new HtmlSanitizerConfig)
            ->allowLinkSchemes(['https', 'http'])
            ->allowMediaSchemes(['https'])
            ->allowRelativeLinks(false)
            ->allowRelativeMedias(false)
            ->allowElement('a', ['href'])
            ->forceAttribute('a', 'rel', 'nofollow noopener noreferrer')
            ->allowElement('img', ['src', 'alt'])
            ->withMaxInputLength(200_000);

        foreach (self::ELEMENTS as $element) {
            $config = $config->allowElement($element);
        }
        foreach (self::UNWRAP as $element) {
            $config = $config->blockElement($element);
        }

        return self::$sanitizer = new HtmlSanitizer($config);
    }
}
