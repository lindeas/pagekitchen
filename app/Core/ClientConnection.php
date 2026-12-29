<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Core;

/**
 * Client-facing edge resolution for requests behind reverse proxies.
 *
 * Everything here starts from one rule: client-supplied headers are worthless
 * unless the direct peer is trusted to speak for the real client. Throttling
 * keyed on REMOTE_ADDR breaks completely behind a reverse proxy — every
 * visitor shares the proxy's address, so one bot exhausts the budget of all
 * legitimate users at once. Honoring X-Forwarded-* blindly is worse: an
 * attacker rotates the header freely and the throttle never fires, or claims
 * HTTPS on a plain-HTTP deploy and receives Secure cookies the browser then
 * refuses to send back. The only safe rule, ported from proven production
 * implementations: trust forwarded headers when the direct peer is a
 * configured trusted proxy, walk the address chain right-to-left to the
 * first non-trusted hop, and ignore the headers entirely otherwise.
 */

final class ClientConnection
{
    /**
     * Resolve the real client address for throttling, audit, and access lists.
     * Returns the direct peer when no trusted proxy sits in front, the first
     * non-trusted hop of the forwarded chain otherwise, and 'unknown' when the
     * request carries no address at all.
     *
     * @param array $server         The request's server parameters.
     * @param array $trustedProxies Exact IPs or CIDR ranges of trusted proxies.
     */
    public static function ip(array $server, array $trustedProxies): string
    {
        $ip = trim((string)($server['REMOTE_ADDR'] ?? ''));
        if ($ip === '') {
            return 'unknown';
        }
        $forwarded = trim((string)($server['HTTP_X_FORWARDED_FOR'] ?? ''));
        if ($forwarded === '' || !self::ipInList($ip, $trustedProxies)) {
            return $ip;
        }

        $hops = array_map('trim', explode(',', $forwarded));
        for ($i = count($hops) - 1; $i >= 0; $i--) {
            if (!filter_var($hops[$i], FILTER_VALIDATE_IP)) {
                // A malformed entry ends the chain walk; the direct peer is
                // the only thing left that can be trusted.
                return $ip;
            }
            if (!self::ipInList($hops[$i], $trustedProxies)) {
                return $hops[$i];
            }
        }
        return $ip;
    }

    /**
     * Whether the client's connection is secure, for Secure-cookie decisions.
     * The canonical HTTPS base URL is authoritative — reverse proxies often
     * terminate TLS without setting HTTPS for PHP. Direct HTTPS and port 443
     * count next. X-Forwarded-Proto counts only when the direct peer is a
     * trusted proxy, because the header is client-supplied and a spoofed claim
     * would produce Secure cookies the browser never sends back.
     */
    public static function isSecure(array $server, array $trustedProxies, string $canonicalBaseUrl = ''): bool
    {
        if (str_starts_with(strtolower($canonicalBaseUrl), 'https://')) {
            return true;
        }
        $https = strtolower((string)($server['HTTPS'] ?? ''));
        if (in_array($https, ['on', '1', 'true'], true) || (int)($server['SERVER_PORT'] ?? 0) === 443) {
            return true;
        }
        $peer = trim((string)($server['REMOTE_ADDR'] ?? ''));
        return strtolower(trim((string)($server['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https'
            && $peer !== ''
            && self::ipInList($peer, $trustedProxies);
    }

    /**
     * Whether an IP matches a list of exact IPs or CIDR ranges (v4 and v6).
     * Malformed entries are skipped — a typo must fail closed, never widen.
     * Public because feature access lists (login allow/deny, admin sources)
     * share exactly this matching rule with the proxy trust decision.
     */
    public static function ipInList(string $ip, array $cidrs): bool
    {
        $ipPacked = @inet_pton($ip);
        if ($ipPacked === false) {
            return false;
        }

        foreach ($cidrs as $cidr) {
            $cidr = trim((string)$cidr);
            if (!str_contains($cidr, '/')) {
                // Exact entries compare packed bytes, not strings: the same
                // IPv6 address in another case or compression form is still
                // the same address, and a textual mismatch must not quietly
                // strip a proxy of its trust.
                $exactPacked = @inet_pton($cidr);
                if ($exactPacked !== false && $exactPacked === $ipPacked) {
                    return true;
                }
                continue;
            }
            [$net, $bits] = explode('/', $cidr, 2);
            if (!preg_match('/^\d{1,3}$/', $bits)) {
                continue;
            }
            $bits = (int)$bits;
            $netPacked = @inet_pton($net);
            if ($netPacked === false || strlen($netPacked) !== strlen($ipPacked)) {
                continue;
            }
            $maxBits = strlen($ipPacked) * 8;
            if ($bits > $maxBits) {
                continue;
            }
            $fullBytes = intdiv($bits, 8);
            $remBits = $bits % 8;
            if ($fullBytes > 0 && substr($ipPacked, 0, $fullBytes) !== substr($netPacked, 0, $fullBytes)) {
                continue;
            }
            if ($remBits > 0) {
                $mask = (0xFF << (8 - $remBits)) & 0xFF;
                if ((ord($ipPacked[$fullBytes]) & $mask) !== (ord($netPacked[$fullBytes]) & $mask)) {
                    continue;
                }
            }
            return true;
        }

        return false;
    }
}
