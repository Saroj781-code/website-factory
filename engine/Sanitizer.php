<?php
declare(strict_types=1);

namespace Engine;

use HTMLPurifier;
use HTMLPurifier_Config;

/**
 * Cleans richtext HTML with HTMLPurifier.
 * Allowed: p, br, strong, em, u, a[href|target], ul, ol, li, h3, h4, span.
 * Every link gets rel="noopener".
 */
final class Sanitizer
{
    private const ALLOWED = 'p,br,strong,em,u,a[href|target],ul,ol,li,h3,h4,span';

    private static ?HTMLPurifier $purifier = null;

    public static function richtext(string $html): string
    {
        // Browser editors emit <b>/<i>/<div>; keep them as the allowed <strong>/<em>/<p>.
        $html = preg_replace(
            ['#<(/?)b(\s[^>]*)?>#i', '#<(/?)i(\s[^>]*)?>#i', '#<(/?)div(\s[^>]*)?>#i'],
            ['<$1strong>', '<$1em>', '<$1p>'],
            $html
        ) ?? $html;
        return trim(self::purifier()->purify($html));
    }

    /** Tags for the Custom HTML section: layout, text, images, tables, and iframes (checked below). */
    private const CUSTOM_ALLOWED = 'div,section,p,br,span,strong,em,u,b,i,small,sub,sup,hr,blockquote,'
        . 'a[href|target|title],img[src|alt|width|height|loading],h2,h3,h4,h5,ul,ol,li,dl,dt,dd,'
        . 'table,thead,tbody,tr,th[colspan|rowspan],td[colspan|rowspan],figure,figcaption,'
        . 'iframe[src|width|height|title|allowfullscreen|loading],*[class],*[style]';

    /** Only these iframes survive: YouTube (incl. no-cookie) and Google Maps embeds. */
    public const IFRAME_PATTERN = '%^https://(www\.youtube(-nocookie)?\.com/embed/|www\.google\.com/maps/embed\?|maps\.google\.com/maps\?)%';

    private static ?HTMLPurifier $custom = null;

    /**
     * Custom HTML section: no scripts, no event handlers, no forms; inline styles limited to
     * a few layout properties; iframes only from YouTube and Google Maps.
     */
    public static function customHtml(string $html): string
    {
        if (self::$custom === null) {
            $cacheDir = APP_ROOT . '/cache/htmlpurifier';
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0775, true);
            }
            $config = HTMLPurifier_Config::createDefault();
            $config->set('Cache.SerializerPath', $cacheDir);
            $config->set('HTML.Doctype', 'HTML 4.01 Transitional');
            $config->set('HTML.Allowed', self::CUSTOM_ALLOWED);
            $config->set('HTML.SafeIframe', true);
            $config->set('URI.SafeIframeRegexp', self::IFRAME_PATTERN);
            $config->set('Attr.AllowedFrameTargets', ['_blank']);
            $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
            $config->set('CSS.AllowedProperties', ['color', 'background-color', 'text-align', 'margin', 'margin-top', 'margin-bottom',
                'padding', 'font-weight', 'font-size', 'font-style', 'width', 'max-width', 'height']);
            $config->set('HTML.DefinitionID', 'wf-customhtml');
            $config->set('HTML.DefinitionRev', 1);
            if ($def = $config->maybeGetRawHTMLDefinition()) {
                $def->addElement('section', 'Block', 'Flow', 'Common');
                $def->addElement('figure', 'Block', 'Optional: (figcaption, Flow) | (Flow, figcaption) | Flow', 'Common');
                $def->addElement('figcaption', 'Inline', 'Flow', 'Common');
                $def->addAttribute('iframe', 'allowfullscreen', 'Bool');
                $def->addAttribute('iframe', 'loading', 'Enum#lazy,eager');
                $def->addAttribute('img', 'loading', 'Enum#lazy,eager');
                $def->info_attr_transform_post['wf-noopener'] = new NoopenerTransform();
            }
            self::$custom = new HTMLPurifier($config);
        }
        // A rejected iframe loses its src but keeps an empty tag: drop those.
        return trim((string) preg_replace('#<iframe(?![^>]*\ssrc=)[^>]*></iframe>#i', '', self::$custom->purify($html)));
    }

    private static function purifier(): HTMLPurifier
    {
        if (self::$purifier === null) {
            $cacheDir = APP_ROOT . '/cache/htmlpurifier';
            if (!is_dir($cacheDir)) {
                @mkdir($cacheDir, 0775, true);
            }

            $config = HTMLPurifier_Config::createDefault();
            $config->set('Cache.SerializerPath', $cacheDir);
            $config->set('HTML.Doctype', 'HTML 4.01 Transitional'); // <br>, not <br />
            $config->set('HTML.Allowed', self::ALLOWED);
            $config->set('Attr.AllowedFrameTargets', ['_blank']);
            $config->set('URI.AllowedSchemes', ['http' => true, 'https' => true, 'mailto' => true, 'tel' => true]);
            $config->set('AutoFormat.RemoveEmpty', true);
            // Bump the revision whenever the definition below changes (it is cached).
            $config->set('HTML.DefinitionID', 'wf-richtext');
            $config->set('HTML.DefinitionRev', 1);

            if ($def = $config->maybeGetRawHTMLDefinition()) {
                $def->info_attr_transform_post['wf-noopener'] = new NoopenerTransform();
            }
            self::$purifier = new HTMLPurifier($config);
        }
        return self::$purifier;
    }
}
