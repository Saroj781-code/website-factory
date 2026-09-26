<?php
declare(strict_types=1);

/**
 * Builds assets/vendor/bootstrap-icons/icons.json — every Bootstrap Icon as an SVG path —
 * from the vendored icon font (WOFF, TrueType outlines) and its CSS (icon name → code point).
 * Rendered sites then inline only the icons they use as <svg>, instead of loading the
 * 130 KB icon font. Bootstrap Icons are MIT licensed (see assets/vendor/bootstrap-icons/LICENSE).
 *
 *   php tools/build-icons.php
 */

if (PHP_SAPI !== 'cli') {
    exit('CLI only.');
}

$dir = dirname(__DIR__) . '/assets/vendor/bootstrap-icons';
$woff = (string) file_get_contents("{$dir}/font/fonts/bootstrap-icons.woff");
$css = (string) file_get_contents("{$dir}/font/bootstrap-icons.min.css");

// --- WOFF 1.0 → tables -------------------------------------------------
$head = unpack('Nsig/Nflavor/Nlength/nnumTables', $woff);
if ($head['sig'] !== 0x774F4646) {
    exit("Not a WOFF file.\n");
}
$tables = [];
for ($i = 0; $i < $head['numTables']; $i++) {
    $t = unpack('a4tag/Noffset/NcompLength/NorigLength', substr($woff, 44 + $i * 20, 16));
    $data = substr($woff, $t['offset'], $t['compLength']);
    $tables[$t['tag']] = $t['compLength'] < $t['origLength'] ? gzuncompress($data) : $data;
}

$u16 = fn (string $s, int $o): int => unpack('n', $s, $o)[1];
$i16 = fn (string $s, int $o): int => ($v = unpack('n', $s, $o)[1]) >= 0x8000 ? $v - 0x10000 : $v;
$u32 = fn (string $s, int $o): int => unpack('N', $s, $o)[1];

$unitsPerEm = $u16($tables['head'], 18);
$longLoca = $i16($tables['head'], 50) === 1;
$ascent = $i16($tables['hhea'], 4);
$descent = $i16($tables['hhea'], 6);
$numGlyphs = $u16($tables['maxp'], 4);

// loca: glyph id → offset in glyf
$loca = [];
for ($g = 0; $g <= $numGlyphs; $g++) {
    $loca[$g] = $longLoca ? $u32($tables['loca'], $g * 4) : $u16($tables['loca'], $g * 2) * 2;
}

// cmap: code point → glyph id (formats 4 and 12)
$cmap = $tables['cmap'];
$map = [];
for ($i = 0, $n = $u16($cmap, 2); $i < $n; $i++) {
    $off = $u32($cmap, 4 + $i * 8 + 4);
    $format = $u16($cmap, $off);
    if ($format === 4) {
        $segX2 = $u16($cmap, $off + 6);
        $ends = $off + 14;
        $starts = $ends + $segX2 + 2;
        $deltas = $starts + $segX2;
        $ranges = $deltas + $segX2;
        for ($s = 0; $s < $segX2 / 2; $s++) {
            $end = $u16($cmap, $ends + $s * 2);
            $start = $u16($cmap, $starts + $s * 2);
            $delta = $i16($cmap, $deltas + $s * 2);
            $rangeOff = $u16($cmap, $ranges + $s * 2);
            for ($c = $start; $c <= $end && $c !== 0xFFFF; $c++) {
                $g = $rangeOff === 0 ? ($c + $delta) & 0xFFFF
                    : (($gi = $u16($cmap, $ranges + $s * 2 + $rangeOff + ($c - $start) * 2)) ? ($gi + $delta) & 0xFFFF : 0);
                $map[$c] = $g;
            }
        }
    } elseif ($format === 12) {
        for ($k = 0, $groups = $u32($cmap, $off + 12); $k < $groups; $k++) {
            [$start, $end, $g] = array_values(unpack('N3', $cmap, $off + 16 + $k * 12));
            for ($c = $start; $c <= $end; $c++) {
                $map[$c] = $g + $c - $start;
            }
        }
    }
}

// glyf: simple glyph → SVG path (quadratic curves; y flipped so the viewBox is top-down)
$glyf = $tables['glyf'];
$path = function (int $g) use ($glyf, $loca, $u16, $i16): ?string {
    $o = $loca[$g];
    if ($loca[$g + 1] === $o) {
        return '';
    }
    $contours = $i16($glyf, $o);
    if ($contours < 0) {
        return null; // composite glyph (not used by Bootstrap Icons)
    }
    $p = $o + 10;
    $ends = [];
    for ($c = 0; $c < $contours; $c++, $p += 2) {
        $ends[] = $u16($glyf, $p);
    }
    $count = $ends ? end($ends) + 1 : 0;
    $p += 2 + $u16($glyf, $p); // skip instructions
    $flags = [];
    while (count($flags) < $count) {
        $f = ord($glyf[$p++]);
        $flags[] = $f;
        if ($f & 8) {
            for ($r = ord($glyf[$p++]); $r > 0; $r--) {
                $flags[] = $f;
            }
        }
    }
    $read = function (int $short, int $same) use (&$p, $glyf, $flags, $count, $i16): array {
        $out = [];
        $v = 0;
        for ($k = 0; $k < $count; $k++) {
            $f = $flags[$k];
            if ($f & $short) {
                $d = ord($glyf[$p++]);
                $v += ($f & $same) ? $d : -$d;
            } elseif (!($f & $same)) {
                $v += $i16($glyf, $p);
                $p += 2;
            }
            $out[] = $v;
        }
        return $out;
    };
    $xs = $read(2, 16);
    $ys = $read(4, 32);

    $d = '';
    $fmt = fn (float $x, float $y): string => round($x) . ' ' . round(-$y); // 300 units per 16px icon: whole units are exact enough
    $start = 0;
    foreach ($ends as $end) {
        $pts = [];
        for ($k = $start; $k <= $end; $k++) {
            $pts[] = [$xs[$k], $ys[$k], (bool) ($flags[$k] & 1)];
        }
        $start = $end + 1;
        $n = count($pts);
        if ($n === 0) {
            continue;
        }
        // Start on an on-curve point (or the midpoint of two off-curve ones).
        $first = 0;
        while ($first < $n && !$pts[$first][2]) {
            $first++;
        }
        if ($first === $n) {
            $origin = [($pts[0][0] + $pts[$n - 1][0]) / 2, ($pts[0][1] + $pts[$n - 1][1]) / 2];
            $first = 0;
        } else {
            $origin = [$pts[$first][0], $pts[$first][1]];
            $first++;
        }
        $d .= 'M' . $fmt($origin[0], $origin[1]);
        $ctrl = null;
        for ($k = 0; $k < $n; $k++) {
            [$x, $y, $on] = $pts[($first + $k) % $n];
            if ($on) {
                $d .= $ctrl ? 'Q' . $fmt($ctrl[0], $ctrl[1]) . ' ' . $fmt($x, $y) : 'L' . $fmt($x, $y);
                $ctrl = null;
            } else {
                if ($ctrl) {
                    $mid = [($ctrl[0] + $x) / 2, ($ctrl[1] + $y) / 2];
                    $d .= 'Q' . $fmt($ctrl[0], $ctrl[1]) . ' ' . $fmt($mid[0], $mid[1]);
                }
                $ctrl = [$x, $y];
            }
        }
        $d .= $ctrl ? 'Q' . $fmt($ctrl[0], $ctrl[1]) . ' ' . $fmt($origin[0], $origin[1]) . 'Z' : 'Z';
    }
    return $d;
};

preg_match_all('/\.bi-([a-z0-9-]+)::before\{content:"\\\\([0-9a-f]+)"\}/', $css, $m, PREG_SET_ORDER);
$icons = [];
$missing = 0;
foreach ($m as [, $name, $hex]) {
    $g = $map[hexdec($hex)] ?? null;
    $d = $g !== null ? $path($g) : null;
    if ($d === null) {
        $missing++;
        continue;
    }
    $icons[$name] = $d;
}
ksort($icons);

$out = ['viewBox' => '0 ' . (-$ascent) . ' ' . $unitsPerEm . ' ' . ($ascent - $descent), 'icons' => $icons];
file_put_contents("{$dir}/icons.json", json_encode($out, JSON_UNESCAPED_SLASHES));
printf("%d icons written (%d skipped), viewBox %s, %s bytes\n", count($icons), $missing, $out['viewBox'], number_format(filesize("{$dir}/icons.json")));
