<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Storefront;

use RuntimeException;

final class PublicFetch
{
    public const HTML_LIMIT = 2 * 1024 * 1024;
    public const IMAGE_LIMIT = 8 * 1024 * 1024;

    public function get(string $url, array $bases, int $limit): array
    {
        $host = self::host($url);
        if ($host === null || !in_array($host, array_map(self::host(...), $bases), true)) {
            throw new RuntimeException('URL must use HTTPS on a configured store or media host.');
        }

        $answers = @dns_get_record($host . '.', DNS_A | DNS_AAAA);
        $addresses = [];
        foreach ($answers ?: [] as $answer) {
            $address = $answer['ip'] ?? $answer['ipv6'] ?? null;
            if ($address !== null) {
                if (!self::isPublicAddress($address)) {
                    throw new RuntimeException('The configured host resolves to a non-public address.');
                }
                $addresses[] = $address;
            }
        }
        if ($addresses === []) {
            throw new RuntimeException('The configured host has no public DNS address.');
        }
        $address = $addresses[0];
        $pin = str_contains($address, ':') ? '[' . $address . ']' : $address;
        $curl = curl_init(explode('#', $url, 2)[0]);
        $body = '';
        $bytes = 0;
        $headers = [];
        $tooLarge = false;
        $protocols = defined('CURLOPT_PROTOCOLS_STR')
            ? [constant('CURLOPT_PROTOCOLS_STR') => 'https']
            : [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
        if (!curl_setopt_array($curl, $protocols + [
            CURLOPT_RESOLVE => [$host . ':443:' . $pin],
            CURLOPT_PROXY => '',
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_FRESH_CONNECT => true,
            CURLOPT_CONNECTTIMEOUT_MS => 2500,
            CURLOPT_TIMEOUT_MS => 6000,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_HTTPAUTH => CURLAUTH_NONE,
            CURLOPT_NETRC => CURL_NETRC_IGNORED,
            CURLOPT_USERAGENT => 'KramKit-ProductFeed-Inspector/2',
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$headers, &$bytes, &$tooLarge): int {
                $bytes += strlen($line);
                if ($bytes > 65536) {
                    $tooLarge = true;
                    return 0;
                }
                if (str_starts_with($line, 'HTTP/')) {
                    $headers = [];
                } elseif (stripos($line, 'X-Robots-Tag:') === 0) {
                    $headers[] = trim(substr($line, strlen('X-Robots-Tag:')));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $data) use (&$body, &$tooLarge, $limit): int {
                if (strlen($body) + strlen($data) > $limit) {
                    $tooLarge = true;
                    return 0;
                }
                $body .= $data;
                return strlen($data);
            },
        ])) {
            throw new RuntimeException('Could not configure the public HTTPS request.');
        }
        $result = curl_exec($curl);
        $info = curl_getinfo($curl);
        $failure = curl_errno($curl);
        if ($result === false) {
            throw new RuntimeException($tooLarge ? 'The response exceeded the byte limit.' : 'HTTPS request failed (cURL ' . $failure . ').');
        }
        if (@inet_pton($info['primary_ip']) !== inet_pton($address)) {
            throw new RuntimeException('The HTTPS connection did not use the validated DNS address.');
        }
        return ['status' => $info['http_code'], 'type' => $info['content_type'], 'robots' => $headers, 'body' => $body];
    }

    public static function host(string $url): ?string
    {
        if (strlen($url) > 4096 || preg_match('/[\x00-\x20\x7F\\\\]/', $url)
            || !preg_match('~\Ahttps://([a-z0-9.-]+)(?::443)?(?:[/?#]|\z)~i', $url, $authority)) {
            return null;
        }
        $host = strtolower($authority[1]);
        if (!preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?\z/D', $host)
            || strlen($host) > 253 || preg_match('/\.(?:local|localhost|internal|test|invalid|onion|example)\z/D', $host)) {
            return null;
        }
        return $host;
    }

    public static function isPublicAddress(string $address): bool
    {
        if (!filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)) {
            return false;
        }
        $packed = inet_pton($address);
        if (strlen($packed) === 4) {
            $first = ord($packed[0]);
            return $first >= 1 && $first <= 223
                && $address !== '168.63.129.16' && !str_starts_with($address, '161.26.');
        }
        return (ord($packed[0]) & 0xe0) === 0x20
            && !str_starts_with($packed, hex2bin('2002'))
            && !(str_starts_with($packed, hex2bin('2001')) && ord($packed[2]) <= 1)
            && !str_starts_with($packed, hex2bin('20010db8'))
            && !str_starts_with($packed, hex2bin('3fff'));
    }
}
