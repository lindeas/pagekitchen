<?php
// SPDX-License-Identifier: GPL-2.0-or-later

namespace PageKitchen\Plugins\Antispam\Services;

/**
 * Client IP resolution behind reverse proxies.
 *
 * Throttling keyed on REMOTE_ADDR breaks completely behind a reverse proxy:
 * every visitor shares the proxy's address, so one bot exhausts the budget
 * of all legitimate users at once. Honoring X-Forwarded-For blindly is worse
 * — it is client-supplied, so an attacker rotates it freely and the throttle
 * never fires at all. The only safe rule: trust the header when the direct
 * peer is a configured trusted proxy, and then walk the chain right-to-left
 * to the first non-trusted address. The leftmost entry is spoofable because
 * a client can prepend fake entries that the proxy appends its real peer to.
 */

final class ClientIp
{
    /**
     * Resolve the client address for throttling and audit logging.
     *
     * @param array $server The request's server parameters.
     * @param array $trustedProxies Exact IPs or CIDR ranges of trusted proxies.
     */
    public static function resolve(array $server, array $trustedProxies): string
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
     * Whether an IP matches a list of exact IPs or CIDR ranges (v4 and v6).
     * Malformed entries are skipped — a typo must fail closed, never widen.
     */
    public static function ipInList(string $ip, array $cidrs): bool
    {
        $ipPacked = @inet_pton($ip);
        if ($ipPacked === false) {
            return false;
        }

        foreach ($cidrs as $cidr) {
            $cidr = trim((string)$cidr);
            if ($cidr === $ip) {
                return true;
            }
            if (!str_contains($cidr, '/')) {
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
