<?php
declare(strict_types=1);

/**
 * Does a prospect's own website open, and does it have https? (Phase 6A-5)
 *
 * The address comes from outside, so every request is guarded against being pointed at this
 * computer or the local network:
 *   - only http / https, only ports 80 / 443, no user:password part
 *   - the host is resolved first; every address it has must be a public IPv4 address
 *   - the request is pinned to that checked address (no second DNS lookup in between)
 *   - redirects are not followed by curl: each hop (at most 3) goes through the same checks
 *   - 5 seconds per request, the body is thrown away after 16 KB
 *
 * Result: ok (opens over https) | no_https (opens, but only over http) | broken
 */
final class WebsiteCheck
{
    public const STATUSES = ['ok' => 'Opens (https)', 'no_https' => 'Opens, no https', 'broken' => 'Does not open'];
    public const MAX_REDIRECTS = 3;
    public const TIMEOUT = 5;
    /** Never a target: this computer, private networks, link-local, carrier NAT (also Tailscale), test and multicast ranges. */
    private const BLOCKED = ['0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12', '192.0.0.0/24', '192.0.2.0/24',
        '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15', '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4'];

    /** @var ?callable(string): string[] host → IPv4 addresses (replaced in tests) */
    public static $resolver = null;
    /** @var ?callable(string, string): array{status: int, location: string} url, pinned ip → answer (replaced in tests) */
    public static $fetcher = null;

    /**
     * @return array{status: string, detail: string}
     */
    public static function check(string $website): array
    {
        $website = trim($website);
        $rest = (string) preg_replace('#^https?://#i', '', $website);
        if ($rest === '') {
            return ['status' => 'broken', 'detail' => 'no address'];
        }
        $https = self::open('https://' . $rest);
        if ($https['ok']) {
            return ['status' => 'ok', 'detail' => 'opens over https'];
        }
        if ($https['refused']) { // not allowed to be looked at: do not try it another way
            return ['status' => 'broken', 'detail' => $https['detail']];
        }
        $http = self::open('http://' . $rest);
        if ($http['ok']) {
            return str_starts_with($http['final'], 'https://')
                ? ['status' => 'ok', 'detail' => 'opens over https (after a redirect)']
                : ['status' => 'no_https', 'detail' => 'opens over http only (https: ' . $https['detail'] . ')'];
        }
        return ['status' => 'broken', 'detail' => $https['detail']];
    }

    /**
     * Open one address, following at most 3 redirects, each of them checked.
     * @return array{ok: bool, refused: bool, final: string, detail: string}
     */
    public static function open(string $url): array
    {
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            $target = self::target($url);
            if ($target['ip'] === '') {
                return ['ok' => false, 'refused' => $target['refused'], 'final' => $url, 'detail' => $target['why']];
            }
            $res = self::fetch($url, $target['ip']);
            if ($res['status'] === 0) {
                return ['ok' => false, 'refused' => false, 'final' => $url, 'detail' => 'no answer within ' . self::TIMEOUT . ' s'];
            }
            if ($res['status'] >= 300 && $res['status'] < 400 && $res['location'] !== '') {
                $url = self::absolute($url, $res['location']);
                continue;
            }
            // Alive: a normal page, or a server that answers but wants a login / blocks robots.
            $alive = ($res['status'] >= 200 && $res['status'] < 300) || in_array($res['status'], [401, 403, 405, 429], true);
            return ['ok' => $alive, 'refused' => false, 'final' => $url, 'detail' => 'HTTP ' . $res['status']];
        }
        return ['ok' => false, 'refused' => false, 'final' => $url, 'detail' => 'more than ' . self::MAX_REDIRECTS . ' redirects'];
    }

    /**
     * The checks before any request: may this address be opened, and at which IP?
     * @return array{ip: string, why: string, refused: bool} ip '' = not opened; refused = because of the rules (not a dead site)
     */
    public static function target(string $url): array
    {
        $no = fn (string $why, bool $refused = true) => ['ip' => '', 'why' => $why, 'refused' => $refused];
        if (strlen($url) > 2000 || preg_match('/[\x00-\x20<>"\\\\]/', $url)) {
            return $no('not a web address');
        }
        $u = parse_url($url);
        if (!is_array($u) || !isset($u['host'], $u['scheme'])) {
            return $no('not a web address');
        }
        $scheme = strtolower($u['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            return $no('only http and https are opened');
        }
        if (isset($u['user']) || isset($u['pass'])) {
            return $no('an address with a user name is not opened');
        }
        if (isset($u['port']) && (int) $u['port'] !== ($scheme === 'https' ? 443 : 80)) {
            return $no('only ports 80 and 443 are opened');
        }
        $host = strtolower(rtrim($u['host'], '.'));
        if ($host === '' || str_contains($host, ':') || str_starts_with($host, '[')) {
            return $no('IPv6 addresses are not opened');
        }
        if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || str_ends_with($host, '.internal') || !str_contains($host, '.')) {
            return $no('a local name is not opened');
        }
        $ips = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? [$host] : (self::$resolver ? (self::$resolver)($host) : (gethostbynamel($host) ?: []));
        if (!$ips) {
            return $no('the name does not exist', false);
        }
        foreach ($ips as $ip) { // every address the name has: one private one is enough to refuse
            if (!self::publicIp((string) $ip)) {
                return $no('the name points to a private or local address');
            }
        }
        return ['ip' => (string) $ips[0], 'why' => '', 'refused' => false];
    }

    public static function publicIp(string $ip): bool
    {
        $long = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) ? ip2long($ip) : false;
        if ($long === false) {
            return false;
        }
        foreach (self::BLOCKED as $cidr) {
            [$net, $bits] = explode('/', $cidr);
            $mask = -1 << (32 - (int) $bits);
            if (($long & $mask) === (ip2long($net) & $mask)) {
                return false;
            }
        }
        return true;
    }

    /** A Location header against the address it came from. */
    public static function absolute(string $base, string $location): string
    {
        $location = trim($location);
        if (preg_match('#^[a-z][a-z0-9+.\-]*:#i', $location)) {
            return $location;
        }
        $b = parse_url($base);
        $root = ($b['scheme'] ?? 'http') . '://' . ($b['host'] ?? '') . (isset($b['port']) ? ':' . $b['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($b['scheme'] ?? 'http') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $root . $location;
        }
        return $root . rtrim((string) preg_replace('#/[^/]*$#', '', $b['path'] ?? '/'), '/') . '/' . $location;
    }

    /** HEAD first; a server that does not like HEAD gets a small GET. @return array{status: int, location: string} */
    private static function fetch(string $url, string $ip): array
    {
        if (self::$fetcher) {
            return (self::$fetcher)($url, $ip);
        }
        $res = self::curl($url, $ip, true);
        return $res['status'] === 0 || $res['status'] >= 400 ? self::curl($url, $ip, false) : $res;
    }

    private static function curl(string $url, string $ip, bool $head): array
    {
        $u = parse_url($url);
        $port = strtolower((string) $u['scheme']) === 'https' ? 443 : 80;
        $location = '';
        $got = 0;
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_NOBODY => $head, CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
            CURLOPT_RESOLVE => [strtolower((string) $u['host']) . ':' . $port . ':' . $ip], // the checked address, nothing else
            CURLOPT_TIMEOUT => self::TIMEOUT, CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; WebsiteCheck/1.0)',
            CURLOPT_HTTPHEADER => ['Accept: text/html,*/*;q=0.5'],
            CURLOPT_HEADERFUNCTION => function ($ch, string $line) use (&$location): int {
                if (stripos($line, 'location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => function ($ch, string $data) use (&$got): int {
                $got += strlen($data);
                return $got > 16384 ? 0 : strlen($data); // enough to know it answers
            },
        ]);
        curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'location' => $location];
    }
}
