<?php
declare(strict_types=1);

/**
 * Downloads the self-hosted fonts from Fontsource (jsDelivr) into assets/fonts/
 * and writes assets/fonts/fonts.json, the manifest Engine\FontLibrary reads.
 *
 *   php tools/fetch-fonts.php
 *
 * Latin families get the latin + latin-ext subsets only; script fonts get their own
 * subset (+ latin). Each family folder also gets the font's LICENSE (SIL OFL).
 * Weights a family doesn't ship are skipped. Safe to re-run: existing files are kept.
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}

const CDN = 'https://cdn.jsdelivr.net/npm/@fontsource/%s@5/';
const WEIGHTS = [400, 600, 700];

// id => [display name, category, subsets, fallback stack]
$families = [
    'poppins'              => ['Poppins', 'sans', ['latin', 'latin-ext']],
    'inter'                => ['Inter', 'sans', ['latin', 'latin-ext']],
    'montserrat'           => ['Montserrat', 'sans', ['latin', 'latin-ext']],
    'open-sans'            => ['Open Sans', 'sans', ['latin', 'latin-ext']],
    'playfair-display'     => ['Playfair Display', 'serif', ['latin', 'latin-ext']],
    'lato'                 => ['Lato', 'sans', ['latin', 'latin-ext']],
    'dm-serif-display'     => ['DM Serif Display', 'serif', ['latin', 'latin-ext']],
    'dm-sans'              => ['DM Sans', 'sans', ['latin', 'latin-ext']],
    'outfit'               => ['Outfit', 'sans', ['latin', 'latin-ext']],
    'nunito'               => ['Nunito', 'sans', ['latin', 'latin-ext']],
    'oswald'               => ['Oswald', 'sans', ['latin', 'latin-ext']],
    'roboto'               => ['Roboto', 'sans', ['latin', 'latin-ext']],
    'roboto-slab'          => ['Roboto Slab', 'serif', ['latin', 'latin-ext']],
    'raleway'              => ['Raleway', 'sans', ['latin', 'latin-ext']],
    'source-sans-3'        => ['Source Sans 3', 'sans', ['latin', 'latin-ext']],
    'merriweather'         => ['Merriweather', 'serif', ['latin', 'latin-ext']],
    'mukta'                => ['Mukta', 'sans', ['devanagari']],
    'noto-sans-devanagari' => ['Noto Sans Devanagari', 'sans', ['devanagari']],
    'noto-sans-oriya'      => ['Noto Sans Oriya', 'sans', ['oriya']],
    'tajawal'              => ['Tajawal', 'sans', ['arabic']],
];

// Curated heading + body pairs shown in the Design tab.
$pairs = [
    'poppins-inter'          => ['Poppins + Inter', 'poppins', 'inter'],
    'montserrat-open-sans'   => ['Montserrat + Open Sans', 'montserrat', 'open-sans'],
    'playfair-lato'          => ['Playfair Display + Lato', 'playfair-display', 'lato'],
    'dm-serif-dm-sans'       => ['DM Serif Display + DM Sans', 'dm-serif-display', 'dm-sans'],
    'outfit-inter'           => ['Outfit + Inter', 'outfit', 'inter'],
    'outfit-dm-sans'         => ['Outfit + DM Sans', 'outfit', 'dm-sans'],
    'poppins-lato'           => ['Poppins + Lato', 'poppins', 'lato'],
    'oswald-lato'            => ['Oswald + Lato', 'oswald', 'lato'],
    'montserrat-lato'        => ['Montserrat + Lato', 'montserrat', 'lato'],
    'dm-sans-dm-sans'        => ['DM Sans + DM Sans', 'dm-sans', 'dm-sans'],
    'nunito-nunito'          => ['Nunito + Nunito', 'nunito', 'nunito'],
    'oswald-roboto'          => ['Oswald + Roboto', 'oswald', 'roboto'],
    'roboto-slab-roboto'     => ['Roboto Slab + Roboto', 'roboto-slab', 'roboto'],
    'raleway-source-sans'    => ['Raleway + Source Sans 3', 'raleway', 'source-sans-3'],
    'merriweather-lato'      => ['Merriweather + Lato', 'merriweather', 'lato'],
];

// Unicode ranges as published with each Fontsource subset.
$ranges = [
    'latin'      => 'U+0000-00FF, U+0131, U+0152-0153, U+02BB-02BC, U+02C6, U+02DA, U+02DC, U+0304, U+0308, U+0329, U+2000-206F, U+20AC, U+2122, U+2191, U+2193, U+2212, U+2215, U+FEFF, U+FFFD',
    'latin-ext'  => 'U+0100-02BA, U+02BD-02C5, U+02C7-02CC, U+02CE-02D7, U+02DD-02FF, U+0304, U+0308, U+0329, U+1D00-1DBF, U+1E00-1E9F, U+1EF2-1EFF, U+2020, U+20A0-20AB, U+20AD-20C0, U+2113, U+2C60-2C7F, U+A720-A7FF',
    'devanagari' => 'U+0900-097F, U+1CD0-1CF9, U+200C-200D, U+20A8, U+20B9, U+20F0, U+25CC, U+A830-A839, U+A8E0-A8FF, U+11B00-11B09',
    'oriya'      => 'U+0951-0952, U+0964-0965, U+0B01-0B77, U+200C-200D, U+20B9, U+25CC',
    'arabic'     => 'U+0600-06FF, U+0750-077F, U+0870-088E, U+0890-0891, U+0897-08E1, U+08E3-08FF, U+200C-200E, U+2010-2011, U+204F, U+2E41, U+FB50-FDFF, U+FE70-FE74, U+FE76-FEFC',
];

$root = dirname(__DIR__) . '/assets/fonts';
$manifest = ['generated' => date('c'), 'source' => 'Fontsource via jsDelivr (SIL Open Font License)', 'families' => [], 'pairs' => [], 'ranges' => $ranges];
$totalBytes = 0;

function fetch(string $url): ?string
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_TIMEOUT => 30, CURLOPT_FAILONERROR => true]);
    $body = curl_exec($ch);
    $ok = $body !== false && curl_getinfo($ch, CURLINFO_RESPONSE_CODE) === 200;
    curl_close($ch);
    return $ok ? $body : null;
}

foreach ($families as $id => [$name, $category, $subsets]) {
    $dir = "{$root}/{$id}";
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    $base = sprintf(CDN, $id);
    $files = [];
    foreach (WEIGHTS as $weight) {
        foreach ($subsets as $subset) {
            $file = "{$id}-{$subset}-{$weight}-normal.woff2";
            $path = "{$dir}/{$file}";
            if (!is_file($path)) {
                $data = fetch($base . 'files/' . $file);
                if ($data === null || substr($data, 0, 4) !== 'wOF2') {
                    continue; // weight not available for this family
                }
                file_put_contents($path, $data);
            }
            $files[$weight][$subset] = "{$id}/{$file}";
            $totalBytes += filesize($path);
        }
    }
    if (!is_file("{$dir}/LICENSE") && ($license = fetch($base . 'LICENSE')) !== null) {
        file_put_contents("{$dir}/LICENSE", $license);
    }
    $manifest['families'][$id] = [
        'name'     => $name,
        'category' => $category,
        'subsets'  => $subsets,
        'weights'  => array_keys($files),
        'files'    => $files,
        'license'  => is_file("{$dir}/LICENSE") ? "{$id}/LICENSE" : null,
    ];
    printf("%-22s weights %-12s %s\n", $id, implode(',', array_keys($files)), is_file("{$dir}/LICENSE") ? 'LICENSE ok' : 'NO LICENSE');
}

foreach ($pairs as $id => [$label, $heading, $body]) {
    $manifest['pairs'][$id] = ['label' => $label, 'heading' => $heading, 'body' => $body];
}

file_put_contents("{$root}/fonts.json", json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
printf("\nTotal: %.2f MB in %s\n", $totalBytes / 1048576, $root);
