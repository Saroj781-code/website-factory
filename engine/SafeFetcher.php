<?php
declare(strict_types=1);

namespace Engine;

use RuntimeException;

/**
 * Fetches a remote image without SSRF risk:
 *  - http/https only, default ports only
 *  - the host must resolve only to public IPs (no localhost, private, link-local,
 *    reserved ranges); the connection is pinned to the checked IP (no DNS rebinding)
 *  - redirects are followed manually (max 3) and every hop is checked again
 *  - Content-Type must be image/*, body ≤ 2 MB, whole fetch ≤ 5 seconds
 */
final class SafeFetcher
{
    public const MAX_BYTES = 2 * 1024 * 1024;
    public const TIMEOUT = 5;
    private const MAX_REDIRECTS = 3;

    /** @return array{body:string, type:string} */
    public static function image(string $url): array
    {
        $deadline = microtime(true) + self::TIMEOUT;
        for ($hop = 0; $hop <= self::MAX_REDIRECTS; $hop++) {
            [$host, $port, $ip] = self::check($url);
            $remaining = $deadline - microtime(true);
            if ($remaining <= 0) {
                throw new RuntimeException('Timed out.');
            }

            $body = '';
            $tooBig = false;
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RESOLVE          => ["{$host}:{$port}:{$ip}"], // connect only to the IP we checked
                CURLOPT_FOLLOWLOCATION   => false,
                CURLOPT_PROTOCOLS        => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_TIMEOUT_MS       => (int) ($remaining * 1000),
                CURLOPT_CONNECTTIMEOUT   => min(3, self::TIMEOUT),
                CURLOPT_USERAGENT        => 'WebsiteFactory/1.0 (logo colours)',
                CURLOPT_HTTPHEADER       => ['Accept: image/*'],
                CURLOPT_HEADER           => false,
                CURLOPT_WRITEFUNCTION    => function ($ch, string $chunk) use (&$body, &$tooBig): int {
                    if (strlen($body) + strlen($chunk) > self::MAX_BYTES) {
                        $tooBig = true;
                        return 0; // abort transfer
                    }
                    $body .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            $type = strtolower((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
            $location = (string) curl_getinfo($ch, CURLINFO_REDIRECT_URL);
            $error = curl_error($ch);
            curl_close($ch);

            if ($tooBig) {
                throw new RuntimeException('Image is larger than 2 MB.');
            }
            if ($ok === false) {
                throw new RuntimeException('Could not fetch the image: ' . $error);
            }
            if ($status >= 300 && $status < 400 && $location !== '') {
                $url = $location; // checked again at the top of the loop
                continue;
            }
            if ($status !== 200) {
                throw new RuntimeException("The server answered HTTP {$status}.");
            }
            if (!str_starts_with($type, 'image/')) {
                throw new RuntimeException('That URL is not an image (Content-Type: ' . ($type ?: 'unknown') . ').');
            }
            return ['body' => $body, 'type' => $type];
        }
        throw new RuntimeException('Too many redirects.');
    }

    /** @return array{0:string,1:int,2:string} host, port, public IP to connect to */
    private static function check(string $url): array
    {
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Only http:// and https:// URLs are allowed.');
        }
        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if (!in_array($port, [80, 443], true)) {
            throw new RuntimeException('Only the standard ports 80 and 443 are allowed.');
        }

        $host = trim($host, '[]');
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            $ips = [$host];
        } else {
            if ($host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local') || !str_contains($host, '.')) {
                throw new RuntimeException('Local addresses are not allowed.');
            }
            $ips = gethostbynamel($host) ?: [];
            foreach (@dns_get_record($host, DNS_AAAA) ?: [] as $rec) {
                if (!empty($rec['ipv6'])) {
                    $ips[] = $rec['ipv6'];
                }
            }
        }
        if (!$ips) {
            throw new RuntimeException('Could not resolve the host name.');
        }
        foreach ($ips as $ip) {
            if (!self::isPublic($ip)) {
                throw new RuntimeException('Private, local and reserved addresses are not allowed.');
            }
        }
        // Prefer IPv4 for the pinned connection.
        usort($ips, fn ($a, $b) => str_contains($a, ':') <=> str_contains($b, ':'));
        return [$host, $port, str_contains($ips[0], ':') ? '[' . $ips[0] . ']' : $ips[0]];
    }

    public static function isPublic(string $ip): bool
    {
        if (!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) {
            return false;
        }
        // Ranges PHP's flags don't cover: CGNAT, benchmarking, multicast, IPv6 unique-local/link-local, IPv4-mapped.
        $blocked = ['100.64.0.0/10', '198.18.0.0/15', '224.0.0.0/4', '0.0.0.0/8'];
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $long = ip2long($ip);
            foreach ($blocked as $cidr) {
                [$net, $bits] = explode('/', $cidr);
                $mask = -1 << (32 - (int) $bits);
                if (($long & $mask) === (ip2long($net) & $mask)) {
                    return false;
                }
            }
            return true;
        }
        $lower = strtolower($ip);
        return !preg_match('/^(fc|fd|fe8|fe9|fea|feb|ff|::ffff:|::1$|::$|64:ff9b:)/', $lower);
    }
}
