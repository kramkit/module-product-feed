<?php

declare(strict_types=1);

namespace KramKit\ProductFeed\Model\Remote;

use CurlHandle;
use KramKit\ProductFeed\Model\Channel\Presets;

class Ftps
{
    private const MAX_BYTES = 512 * 1024 * 1024;
    private const SETTINGS = [
        'enabled', 'automatic', 'profile_id', 'type', 'host', 'port', 'path', 'username', 'password_env',
    ];

    public static function destination(array $settings): array
    {
        $host = $settings['host'] ?? null;
        $port = array_key_exists('port', $settings) ? $settings['port'] : 21;
        $path = $settings['path'] ?? null;
        $username = $settings['username'] ?? null;
        $passwordEnv = $settings['password_env'] ?? null;
        if (array_diff(array_keys($settings), self::SETTINGS)
            || !is_string($host) || strlen($host) > 253
            || (!filter_var($host, FILTER_VALIDATE_IP)
                && !filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME))
            || (!is_int($port) && !is_string($port)) || !preg_match('/\A[1-9][0-9]{0,4}\z/', (string)$port)
            || (int)$port > 65535
            || !is_string($path) || strlen($path) > 900
            || !preg_match('#\A/(?:[A-Za-z0-9_.-]+/)*[A-Za-z0-9_.{}-]+\z#', $path)
            || preg_match('#/(?:\.{1,2})(?:/|\z)#', $path)
            || strlen(basename($path)) > 220
            || substr_count($path, '{run}') !== 1
            || strpbrk(strtr($path, ['{run}' => '', '{ext}' => '']), '{}') !== false
            || !is_string($username) || !preg_match('/\A[A-Za-z0-9_.@-]{1,128}\z/', $username)
            || !is_string($passwordEnv) || !preg_match('/\A[A-Z_][A-Z0-9_]{0,79}\z/', $passwordEnv)) {
            throw new Failure('invalid_ftps_destination', false, true);
        }
        $ip = filter_var($host, FILTER_VALIDATE_IP);
        $host = $ip !== false ? inet_ntop(inet_pton($ip)) : strtolower(rtrim($host, '.'));

        return ['host' => $host, 'port' => (int)$port, 'path' => $path];
    }

    /** The caller supplies the verified publication as a seekable stream positioned at its start. */
    public function send(array $settings, $stream, int $runId, string $format): void
    {
        unset($settings['name'], $settings['fingerprint'], $settings['_profile_locked']);
        $destination = self::destination($settings);
        if ($runId < 1 || !isset(Presets::formats()[$format])) {
            throw new Failure('invalid_ftps_publication', false, true);
        }
        $stat = is_resource($stream) && get_resource_type($stream) === 'stream'
            && stream_get_meta_data($stream)['seekable'] && ftell($stream) === 0 ? fstat($stream) : false;
        if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || $stat['size'] < 0 || $stat['size'] > self::MAX_BYTES) {
            throw new Failure('invalid_ftps_file', false, true);
        }
        $password = Connection::secret($settings, 'password_env');
        $version = function_exists('curl_version') ? curl_version() : [];
        if (!$version || !($version['features'] & CURL_VERSION_SSL) || !in_array('ftp', $version['protocols'], true)) {
            throw new Failure('ftps_library_unavailable', false, true);
        }
        $curl = curl_init();
        if ($curl === false) {
            throw new Failure('ftps_library_unavailable', false, true);
        }

        $host = $destination['host'];
        $authority = (str_contains($host, ':') ? '[' . $host . ']' : $host) . ':' . $destination['port'];
        // libcurl uses an ftp scheme for explicit TLS. CURLUSESSL_ALL requires TLS on both channels.
        $server = 'ftp://' . $authority;
        $target = strtr($destination['path'], ['{run}' => (string)$runId, '{ext}' => $format]);
        $directory = rtrim(dirname($target), '/');
        $temporary = $directory . '/.feed-' . bin2hex(random_bytes(12)) . '.part';
        $options = $this->options($settings['username'], $password);
        $command = [CURLOPT_URL => $server . '/', CURLOPT_NOBODY => true] + $options;
        $uploaded = false;
        try {
            // The leading extra slash addresses the absolute path inside the server's FTP root.
            $fileUrl = $server . '/' . $temporary;
            $this->transfer($curl, [
                CURLOPT_URL => $fileUrl,
                CURLOPT_UPLOAD => true,
                CURLOPT_INFILE => $stream,
                CURLOPT_INFILESIZE => $stat['size'],
                CURLOPT_TIMEOUT => 60,
                CURLOPT_LOW_SPEED_LIMIT => 512,
                CURLOPT_LOW_SPEED_TIME => 15,
            ] + $options);
            $uploaded = true;
            $remoteSize = $this->transfer($curl, [
                CURLOPT_URL => $fileUrl,
                CURLOPT_NOBODY => true,
            ] + $options);
            if ($remoteSize !== $stat['size']) {
                throw new Failure('ftps_size_mismatch', true, true);
            }
            $this->transfer($curl, [CURLOPT_QUOTE => ['RNFR ' . $temporary, 'RNTO ' . $target]] + $command);
        } catch (Failure $failure) {
            if (in_array($failure->reason, ['ftps_authentication_failed', 'ftps_library_unavailable'], true)
                && !$uploaded) {
                throw $failure;
            }
            try {
                $this->transfer($curl, [CURLOPT_QUOTE => ['DELE ' . $temporary]] + $command);
            } catch (Failure) {
                if ($uploaded) {
                    throw new Failure('ftps_cleanup_unconfirmed', false, true);
                }
            }
            throw $failure;
        }
    }

    private function options(string $username, string $password): array
    {
        // Keep FTP proxy settings, protocol redirects and the server's PASV address out of data connections.
        $protocols = defined('CURLOPT_PROTOCOLS_STR')
            ? [CURLOPT_PROTOCOLS_STR => 'ftp', CURLOPT_REDIR_PROTOCOLS_STR => 'ftp']
            : [CURLOPT_PROTOCOLS => CURLPROTO_FTP, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_FTP];
        $caFile = ini_get('curl.cainfo');
        $trust = is_string($caFile) && $caFile !== '' ? [CURLOPT_CAINFO => $caFile] : [];
        return $trust + $protocols + [
            CURLOPT_USERNAME => $username,
            CURLOPT_PASSWORD => $password,
            CURLOPT_USE_SSL => CURLUSESSL_ALL,
            CURLOPT_FTPSSLAUTH => CURLFTPAUTH_TLS,
            CURLOPT_SSLVERSION => CURL_SSLVERSION_TLSv1_2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FTP_SSL_CCC => CURLFTPSSL_CCC_NONE,
            CURLOPT_TRANSFERTEXT => false,
            CURLOPT_FTP_FILEMETHOD => CURLFTPMETHOD_NOCWD,
            CURLOPT_FTP_USE_EPSV => true,
            CURLOPT_FTP_SKIP_PASV_IP => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROXY => '',
            CURLOPT_CONNECTTIMEOUT => 8,
            CURLOPT_TIMEOUT => 15,
            CURLOPT_FTP_RESPONSE_TIMEOUT => 10,
            CURLOPT_RETURNTRANSFER => true,
        ];
    }

    /**
     * @return int Remote file size for a probe, or -1 when there is no advertised size.
     * @throws Failure
     */
    protected function transfer(CurlHandle $curl, array $options): int
    {
        curl_reset($curl);
        if (!curl_setopt_array($curl, $options)) {
            throw new Failure('ftps_library_unavailable', false, true);
        }
        if (curl_exec($curl) === false) {
            $errno = curl_errno($curl);
            $response = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            throw match (true) {
                $response === 530 => new Failure('ftps_authentication_failed', false, true),
                in_array($errno, [
                    CURLE_SSL_CONNECT_ERROR, CURLE_SSL_CACERT, CURLE_FTP_SSL_FAILED, CURLE_SSL_CACERT_BADFILE,
                    CURLE_SSL_CERTPROBLEM, CURLE_SSL_CIPHER,
                ], true)
                    => new Failure('ftps_tls_failed', false, true),
                $response >= 500 => new Failure('ftps_command_rejected', false, true),
                default => new Failure('ftps_transfer_failed', true, true),
            };
        }
        return (int)curl_getinfo($curl, CURLINFO_CONTENT_LENGTH_DOWNLOAD_T);
    }
}
