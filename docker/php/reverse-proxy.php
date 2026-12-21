<?php

declare(strict_types=1);

/**
 * Make Baïkal generate public URLs when it sits behind a reverse proxy.
 *
 * Baïkal builds absolute links (including the HTML <base href>) from
 * $_SERVER['HTTP_HOST'] and the request protocol. A proxy that forwards to
 * the container as http://baikal:80 therefore makes the UI emit internal
 * addresses the browser cannot load.
 *
 * This file is loaded through auto_prepend_file, so Baïkal itself stays
 * unmodified. It rewrites the request variables Baïkal already reads:
 *   - BAIKAL_PUBLIC_URL, when set, always wins
 *   - otherwise, when BAIKAL_TRUST_PROXY is enabled (the image default),
 *     X-Forwarded-Host / X-Forwarded-Proto / X-Forwarded-Port and RFC 7239
 *     Forwarded are applied
 *
 * Direct requests without those headers are left unchanged.
 */

if (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg') {
    return;
}

baikal_ext_apply_public_url();

function baikal_ext_apply_public_url(): void
{
    $publicUrl = baikal_ext_env('BAIKAL_PUBLIC_URL');
    if ($publicUrl !== '') {
        $parsed = baikal_ext_parse_public_url($publicUrl);
        if ($parsed !== null) {
            baikal_ext_set_request_origin($parsed['scheme'], $parsed['host'], $parsed['port']);
        }

        return;
    }

    if (!baikal_ext_trust_proxy()) {
        return;
    }

    $forwarded = baikal_ext_parse_forwarded_header(baikal_ext_server('HTTP_FORWARDED'));

    $scheme = baikal_ext_first_token(baikal_ext_server('HTTP_X_FORWARDED_PROTO'));
    if ($scheme === '') {
        $scheme = $forwarded['proto'];
    }
    if ($scheme === '' && baikal_ext_forwarded_ssl()) {
        $scheme = 'https';
    }
    $scheme = strtolower($scheme);
    if ($scheme !== 'http' && $scheme !== 'https') {
        $scheme = '';
    }

    $host = baikal_ext_first_token(baikal_ext_server('HTTP_X_FORWARDED_HOST'));
    if ($host === '') {
        $host = $forwarded['host'];
    }

    $port = baikal_ext_first_token(baikal_ext_server('HTTP_X_FORWARDED_PORT'));
    if ($port === '' && $forwarded['port'] !== '') {
        $port = $forwarded['port'];
    }

    if ($host === '' && $scheme === '') {
        return;
    }

    if ($host === '') {
        $host = baikal_ext_server('HTTP_HOST');
    }

    [$hostName, $hostPort] = baikal_ext_split_host_port($host);
    if ($hostName === '') {
        return;
    }

    if ($hostPort === '' && $port !== '' && ctype_digit($port)) {
        $hostPort = $port;
    }

    if ($scheme === '') {
        $scheme = baikal_ext_current_scheme();
    }

    baikal_ext_set_request_origin($scheme, $hostName, $hostPort);
}

function baikal_ext_set_request_origin(string $scheme, string $host, string $port): void
{
    $defaultPort = $scheme === 'https' ? '443' : '80';
    $displayHost = baikal_ext_host_needs_brackets($host) ? '[' . $host . ']' : $host;
    $httpHost = $displayHost;
    if ($port !== '' && $port !== $defaultPort) {
        $httpHost = $displayHost . ':' . $port;
    }

    $_SERVER['HTTP_HOST'] = $httpHost;
    $_SERVER['SERVER_NAME'] = $host;
    $_SERVER['REQUEST_SCHEME'] = $scheme;
    $_SERVER['HTTP_X_FORWARDED_PROTO'] = $scheme;

    if ($scheme === 'https') {
        $_SERVER['HTTPS'] = 'on';
        $_SERVER['SERVER_PORT'] = $port !== '' ? $port : '443';
    } else {
        $_SERVER['HTTPS'] = 'off';
        $_SERVER['SERVER_PORT'] = $port !== '' ? $port : '80';
    }
}

/**
 * @return array{scheme: string, host: string, port: string}|null
 */
function baikal_ext_parse_public_url(string $url): ?array
{
    $parts = parse_url($url);
    if (!is_array($parts) || empty($parts['host'])) {
        return null;
    }

    $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
    if ($scheme !== 'http' && $scheme !== 'https') {
        return null;
    }

    $host = (string) $parts['host'];
    $port = isset($parts['port']) ? (string) $parts['port'] : '';

    return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
}

/**
 * @return array{proto: string, host: string, port: string}
 */
function baikal_ext_parse_forwarded_header(string $header): array
{
    $result = ['proto' => '', 'host' => '', 'port' => ''];
    if ($header === '') {
        return $result;
    }

    $first = baikal_ext_first_token($header);
    foreach (explode(';', $first) as $pair) {
        $pair = trim($pair);
        if ($pair === '' || !str_contains($pair, '=')) {
            continue;
        }
        [$key, $value] = explode('=', $pair, 2);
        $key = strtolower(trim($key));
        $value = trim($value, " \t\"'");
        if ($key === 'proto' && $result['proto'] === '') {
            $result['proto'] = $value;
        } elseif ($key === 'host' && $result['host'] === '') {
            $result['host'] = $value;
        }
    }

    return $result;
}

/**
 * @return array{0: string, 1: string}
 */
function baikal_ext_split_host_port(string $host): array
{
    $host = trim($host);
    if ($host === '') {
        return ['', ''];
    }

    if (str_starts_with($host, '[')) {
        if (preg_match('/^\[([^]]+)\](?::(\d+))?$/', $host, $matches) === 1) {
            return [$matches[1], $matches[2] ?? ''];
        }

        return ['', ''];
    }

    if (substr_count($host, ':') === 1) {
        [$name, $port] = explode(':', $host, 2);
        if ($name !== '' && ctype_digit($port)) {
            return [$name, $port];
        }
    }

    return [$host, ''];
}

function baikal_ext_host_needs_brackets(string $host): bool
{
    return str_contains($host, ':') && !str_starts_with($host, '[');
}

function baikal_ext_trust_proxy(): bool
{
    if (!baikal_ext_env_bool('BAIKAL_TRUST_PROXY', true)) {
        return false;
    }

    $trusted = baikal_ext_env('BAIKAL_TRUSTED_PROXIES');
    if ($trusted === '') {
        return true;
    }

    $remote = baikal_ext_server('REMOTE_ADDR');
    if ($remote === '') {
        return false;
    }

    foreach (preg_split('/\s*,\s*/', $trusted) ?: [] as $candidate) {
        if ($candidate !== '' && baikal_ext_ip_matches($remote, $candidate)) {
            return true;
        }
    }

    return false;
}

function baikal_ext_ip_matches(string $ip, string $candidate): bool
{
    if ($ip === $candidate) {
        return true;
    }

    if (!str_contains($candidate, '/')) {
        return false;
    }

    [$subnet, $bits] = explode('/', $candidate, 2);
    if (!ctype_digit($bits)) {
        return false;
    }

    $ipBin = @inet_pton($ip);
    $subnetBin = @inet_pton($subnet);
    if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) {
        return false;
    }

    $bits = (int) $bits;
    $maxBits = strlen($ipBin) * 8;
    if ($bits < 0 || $bits > $maxBits) {
        return false;
    }

    $fullBytes = intdiv($bits, 8);
    $remain = $bits % 8;
    if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
        return false;
    }
    if ($remain === 0) {
        return true;
    }

    $mask = (0xFF << (8 - $remain)) & 0xFF;

    return (ord($ipBin[$fullBytes]) & $mask) === (ord($subnetBin[$fullBytes]) & $mask);
}

function baikal_ext_forwarded_ssl(): bool
{
    $ssl = strtolower(baikal_ext_server('HTTP_X_FORWARDED_SSL'));
    if (in_array($ssl, ['on', '1', 'https'], true)) {
        return true;
    }

    $https = strtolower(baikal_ext_server('HTTP_X_FORWARDED_HTTPS'));

    return in_array($https, ['on', '1', 'https'], true);
}

function baikal_ext_current_scheme(): string
{
    $forwarded = strtolower(baikal_ext_first_token(baikal_ext_server('HTTP_X_FORWARDED_PROTO')));
    if ($forwarded === 'http' || $forwarded === 'https') {
        return $forwarded;
    }

    $https = strtolower(baikal_ext_server('HTTPS'));
    if ($https !== '' && $https !== 'off') {
        return 'https';
    }

    return ((int) baikal_ext_server('SERVER_PORT') === 443) ? 'https' : 'http';
}

function baikal_ext_first_token(string $value): string
{
    if ($value === '') {
        return '';
    }

    $parts = explode(',', $value);

    return trim($parts[0]);
}

function baikal_ext_server(string $key): string
{
    $value = $_SERVER[$key] ?? '';

    return is_string($value) ? $value : '';
}

function baikal_ext_env(string $name): string
{
    $value = getenv($name);

    return ($value === false) ? '' : trim($value);
}

function baikal_ext_env_bool(string $name, bool $default): bool
{
    $value = strtolower(baikal_ext_env($name));
    if ($value === '') {
        return $default;
    }

    return in_array($value, ['1', 'true', 'yes', 'on'], true);
}
