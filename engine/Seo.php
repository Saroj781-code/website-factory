<?php
declare(strict_types=1);

namespace Engine;

/**
 * Site SEO settings (sites.settings_json → seo): title patterns, default description, share
 * image, tracking IDs, verification tokens and custom code. Pure helpers — no database.
 *
 * Titles use a whitelist of placeholders ({page} {site} {city} {tagline}), filled with
 * str_replace: user text is never a template.
 */
final class Seo
{
    public const TITLE_MAX = 60;
    public const DESC_MAX = 160;
    public const PLACEHOLDERS = ['{page}', '{site}', '{city}', '{tagline}'];
    public const CODE_MAX = 20000;

    private const DEFAULTS = [
        'title_pattern' => '{page} | {site}',
        'home_title'    => '{site} — {tagline}',
        'description'   => '',
        'og_image'      => '',   // media:ID — own share image instead of the automatic one
        'og_text'       => true, // automatic share image: business name on the photo
        'delay_tracking' => true, // load GA / GTM / Pixel after the first interaction or 3 s idle
        'price_range'   => '',   // "₹₹" or "₹200–₹800" (Google business listing)
        'cuisine'       => '',   // restaurants: "North Indian, Chinese"
        'ga4'           => '',
        'gtm'           => '',
        'pixel'         => '',
        'google_verify' => '',
        'bing_verify'   => '',
        'head_code'     => '',
        'body_code'     => '',
    ];

    /** Stored settings merged over the defaults. */
    public static function settings(array $siteSettings): array
    {
        $stored = is_array($siteSettings['seo'] ?? null) ? $siteSettings['seo'] : [];
        $out = self::DEFAULTS;
        foreach ($out as $key => $default) {
            if (array_key_exists($key, $stored)) {
                $out[$key] = is_bool($default) ? !empty($stored[$key]) : trim((string) $stored[$key]);
            }
        }
        return $out;
    }

    /**
     * Public address of the site root: domain + base path ("https://x.com/" or
     * "https://x.com/spice-garden/"), '' when no domain is set.
     */
    public static function siteUrl(array $site): string
    {
        $domain = rtrim(trim((string) ($site['domain'] ?? '')), '/');
        if ($domain === '' || !UrlRules::isHttpUrl($domain)) {
            return '';
        }
        $settings = json_decode((string) ($site['settings_json'] ?? ''), true);
        $base = trim((string) ($settings['publish']['base_path'] ?? '/'), '/');
        return $domain . '/' . ($base !== '' ? $base . '/' : '');
    }

    /** Fill a title pattern; separators left dangling by empty values are removed. */
    public static function title(string $pattern, array $vars): string
    {
        $title = str_replace(
            self::PLACEHOLDERS,
            [(string) ($vars['page'] ?? ''), (string) ($vars['site'] ?? ''), (string) ($vars['city'] ?? ''), (string) ($vars['tagline'] ?? '')],
            $pattern
        );
        $sep = '[|—–·:,\-]';
        $title = (string) preg_replace("/\\s*{$sep}(\\s*{$sep})+\\s*/u", ' | ', $title); // "A |  | B" → "A | B"
        $title = (string) preg_replace("/^[\\s|—–·:,\\-]+|[\\s|—–·:,\\-]+$/u", '', $title);
        return (string) preg_replace('/\s{2,}/u', ' ', $title);
    }

    /** Plain-text description of at most $max characters, cut at a word. */
    public static function excerpt(string $text, int $max = self::DESC_MAX): string
    {
        $text = trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');
        return rtrim($space > $max * .6 ? mb_substr($cut, 0, $space) : $cut, " ,.;:-") . '…';
    }

    /**
     * Tracking code for the exported site (never the admin preview).
     * @return array{head: string, body: string, body_end: string} body: right after <body>, body_end: before </body>
     */
    public static function tracking(array $seo): array
    {
        $js = [];
        $body = '';
        if ($seo['gtm'] !== '') {
            $id = $seo['gtm'];
            $js[] = "(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src='https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);})(window,document,'script','dataLayer','{$id}');";
            $body .= "<noscript><iframe src=\"https://www.googletagmanager.com/ns.html?id={$id}\" height=\"0\" width=\"0\" style=\"display:none;visibility:hidden\" title=\"Google Tag Manager\"></iframe></noscript>\n";
        }
        if ($seo['ga4'] !== '') {
            $id = $seo['ga4'];
            $js[] = "window.dataLayer=window.dataLayer||[];window.gtag=window.gtag||function(){dataLayer.push(arguments)};gtag('js',new Date());gtag('config','{$id}');"
                . "(function(d){var j=d.createElement('script');j.async=true;j.src='https://www.googletagmanager.com/gtag/js?id={$id}';d.head.appendChild(j)})(document);";
        }
        if ($seo['pixel'] !== '') {
            $id = $seo['pixel'];
            $js[] = "!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');fbq('init','{$id}');fbq('track','PageView');";
        }
        $head = '';
        if ($js && $seo['delay_tracking']) {
            // Loaded on the visitor's first interaction, or 3 s after the page has loaded — keeps
            // analytics off the first paint (page speed) while still counting every visit.
            $head = "<script>(function(){var done=0,o={passive:true},ev=['pointerdown','keydown','touchstart','scroll','mousemove'];"
                . "function go(){if(done)return;done=1;ev.forEach(function(e){removeEventListener(e,go,o)});" . implode('', $js) . "}"
                . "ev.forEach(function(e){addEventListener(e,go,o)});addEventListener('load',function(){setTimeout(go,3000)})})();</script>\n";
        } elseif ($js) {
            $head = '<script>' . implode("</script>\n<script>", $js) . "</script>\n";
        }
        return ['head' => $head . $seo['head_code'], 'body' => $body, 'body_end' => $seo['body_code']];
    }

    /** @return array<int, array{name: string, content: string}> */
    public static function verification(array $seo): array
    {
        $out = [];
        if ($seo['google_verify'] !== '') {
            $out[] = ['name' => 'google-site-verification', 'content' => $seo['google_verify']];
        }
        if ($seo['bing_verify'] !== '') {
            $out[] = ['name' => 'msvalidate.01', 'content' => $seo['bing_verify']];
        }
        return $out;
    }

    /**
     * Clean the SEO tab's site form. IDs may be pasted as whole snippets / meta tags — the ID
     * is taken out of them.
     * @return array{0: array, 1: array<string, string>} [settings, errors by field]
     */
    public static function clean(array $in): array
    {
        $v = fn (string $k) => trim((string) ($in[$k] ?? ''));
        $errors = [];
        $out = self::DEFAULTS;

        foreach (['title_pattern' => 'Title pattern', 'home_title' => 'Home page title'] as $key => $label) {
            $out[$key] = mb_substr($v($key), 0, 120);
            if ($out[$key] === '') {
                $out[$key] = self::DEFAULTS[$key];
            }
            preg_match_all('/\{[^}]*\}/', $out[$key], $m);
            if ($bad = array_diff($m[0], self::PLACEHOLDERS)) {
                $errors[$key] = "{$label}: unknown placeholder " . implode(', ', $bad) . '. Use ' . implode(' ', self::PLACEHOLDERS) . '.';
            }
        }
        $out['description'] = mb_substr((string) preg_replace('/\s+/u', ' ', $v('description')), 0, 300);
        $out['og_image'] = $v('og_image');
        if ($out['og_image'] !== '' && !UrlRules::mediaId($out['og_image'])) {
            $errors['og_image'] = 'Pick the share image from the Media library.';
        }
        $out['og_text'] = ($in['og_text'] ?? '') === '1';
        $out['delay_tracking'] = ($in['delay_tracking'] ?? '') === '1';
        $out['price_range'] = mb_substr($v('price_range'), 0, 40);
        $out['cuisine'] = mb_substr($v('cuisine'), 0, 120);

        $ids = [
            'ga4'           => ['/\bG-[A-Z0-9]{4,12}\b/', 'Google Analytics: an ID like G-AB12CD34EF.'],
            'gtm'           => ['/\bGTM-[A-Z0-9]{4,10}\b/', 'Tag Manager: an ID like GTM-AB12CD.'],
            'pixel'         => ['/^\d{10,20}$/', 'Meta Pixel: the number only (10–20 digits).'],
            'google_verify' => ['/^[A-Za-z0-9_\-]{10,120}$/', 'Google verification: the content="…" value of the meta tag.'],
            'bing_verify'   => ['/^[A-Fa-f0-9]{32}$/', 'Bing verification: the 32-character content="…" value.'],
        ];
        foreach ($ids as $key => [$pattern, $message]) {
            $raw = $v($key);
            if (in_array($key, ['google_verify', 'bing_verify'], true) && preg_match('/content\s*=\s*["\']([^"\']+)/i', $raw, $m)) {
                $raw = trim($m[1]); // a whole <meta …> tag was pasted
            }
            if ($key === 'pixel' && preg_match('/fbq\(\s*["\']init["\']\s*,\s*["\'](\d{10,20})/', $raw, $m)) {
                $raw = $m[1]; // the whole Pixel snippet was pasted
            }
            if ($raw === '') {
                continue;
            }
            if (in_array($key, ['ga4', 'gtm'], true)) {
                $raw = strtoupper($raw);
            }
            if (preg_match($pattern, $raw, $m)) {
                $out[$key] = $m[0];
            } else {
                $errors[$key] = $message;
            }
        }

        foreach (['head_code', 'body_code'] as $key) {
            $code = str_replace("\r\n", "\n", trim((string) ($in[$key] ?? '')));
            if (mb_strlen($code) > self::CODE_MAX) {
                $errors[$key] = 'Custom code is limited to ' . number_format(self::CODE_MAX) . ' characters.';
            } elseif (preg_match('/<\?|<\/?(html|head|body)\b/i', $code)) {
                $errors[$key] = 'Custom code may not contain PHP or <html>/<head>/<body> tags — paste only the snippet.';
            }
            $out[$key] = $code;
        }
        return [$out, $errors];
    }

    /**
     * Page / item SEO (pages.seo_json, items.seo_json): title, description, share image, noindex.
     * @return array{title: string, description: string, og_image: string, noindex: bool}
     */
    public static function entry(mixed $json): array
    {
        $d = is_array($json) ? $json : (json_decode((string) $json, true) ?: []);
        return [
            'title'       => trim((string) ($d['title'] ?? '')),
            'description' => trim((string) ($d['description'] ?? '')),
            'og_image'    => UrlRules::mediaId((string) ($d['og_image'] ?? '')) ? (string) $d['og_image'] : '',
            'noindex'     => !empty($d['noindex']),
        ];
    }

    /** Clean a posted page/item SEO block. */
    public static function cleanEntry(array $in): array
    {
        return self::entry([
            'title'       => mb_substr(trim((string) ($in['title'] ?? '')), 0, 120),
            'description' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($in['description'] ?? ''))), 0, 300),
            'og_image'    => trim((string) ($in['og_image'] ?? '')),
            'noindex'     => ($in['noindex'] ?? '') === '1',
        ]);
    }
}
