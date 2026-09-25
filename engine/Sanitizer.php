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
