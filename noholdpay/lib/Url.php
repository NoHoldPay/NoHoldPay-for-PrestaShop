<?php
/**
 * URL and buyer-IP policy for the NoHoldPay PrestaShop module.
 *
 * Two of the create-payment fields are rejected by the platform when they are
 * malformed or point somewhere unroutable, and that rejection fails the WHOLE
 * create call rather than dropping the offending field - so a dev store on
 * http://shop.local would not fail to return the buyer to the store, it would
 * fail to sell anything at all. Both fields are optional, so the module decides
 * here whether it can send them, and omits them when it cannot.
 *
 * The public-host test is a BEST EFFORT MIRROR of the backend's own policy and
 * the backend stays authoritative: it also resolves DNS, which cannot be done
 * cheaply or safely from a checkout request. This is a subset filter whose only
 * job is to avoid a confusing total failure on a store that is not reachable
 * from the internet. It is not a security boundary, and nothing downstream may
 * treat a true from here as proof that a host is safe to talk to.
 *
 * filter_var's FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE is applied
 * because the spec calls for it, but it is not sufficient on its own and is not
 * trusted as the only gate: it passes 100.64.0.0/10 carrier NAT, it passes IPv4
 * multicast, and it passes IPv6 multicast. Every range this module cares about
 * is therefore also checked explicitly, byte by byte.
 *
 * The second reason not to delegate is that the flag pair does not answer the
 * same way on the PHP versions this one artifact has to serve. Measured on
 * 7.2.34, 8.1.34 and 8.5.8: 2001:db8::/32 is allowed on 7.2 and 8.5 and refused
 * on 8.1, and 7.2 additionally disagrees with ITSELF between two spellings of
 * that same prefix; 5f00::/16 is refused on 7.2 and allowed from 8.1. Every
 * IPv4 range is stable across all three, because the IPv4 path already decides
 * before the flags are consulted. So a range whose answer has a consequence
 * goes in the explicit list; the flags only backstop what is left.
 *
 * @author    NoHoldPay
 * @copyright NoHoldPay
 * @license   https://opensource.org/licenses/AFL-3.0 Academic Free License 3.0
 */

if (!defined('_PS_VERSION_')) {
    exit;
}

class NoHoldPayUrl
{
    /** Longest URL considered at all. Well past any real store URL. */
    const MAX_URL_BYTES = 2048;

    /** Longest textual IP considered, allowing for brackets and a port. */
    const MAX_IP_BYTES = 64;

    /**
     * How many X-Forwarded-For hops are examined, counted from the RIGHT.
     * The header is attacker-supplied and unbounded in length, so the walk is
     * bounded rather than trusting the sender to be reasonable.
     */
    const MAX_FORWARDED_HOPS = 32;

    /**
     * Host suffixes that are never publicly routable.
     *
     * .local and .internal are resolver-local, .localhost .test .invalid and
     * .example are reserved by RFC 2606 / RFC 6761 and can never be delegated.
     */
    const NON_PUBLIC_SUFFIXES = ['.local', '.localhost', '.test', '.invalid', '.example', '.internal'];

    /**
     * Is this an http(s) URL that parses and names a host?
     *
     * Says nothing about whether the host is reachable from the internet. A
     * localhost URL is a perfectly good http URL and returns true here.
     *
     * @param mixed $url
     *
     * @return bool
     */
    public static function isHttpUrl($url)
    {
        return self::parseHttp($url) !== null;
    }

    /**
     * Would the platform accept this as a success_url or cancel_url?
     *
     * A false means OMIT the field, never "send it anyway and hope" - the
     * whole point is that a rejection costs the merchant the entire sale.
     *
     * @param mixed $url
     *
     * @return bool
     */
    public static function isPublicUrl($url)
    {
        $parts = self::parseHttp($url);
        if ($parts === null) {
            return false;
        }

        return self::isPublicHost($parts['host']);
    }

    /**
     * Is this merchant-supplied API base safe to send a live key to?
     *
     * https is always acceptable. Plain http is acceptable only to a host that
     * is not publicly routable, which keeps a local mock possible without ever
     * putting a live key on the wire in clear text.
     *
     * Userinfo is refused outright. "https://api.noholdpay.com@evil.example/"
     * reads as the real endpoint to a merchant skim-reading the setting, and
     * every byte of it goes to evil.example. A query string or a fragment is
     * refused for the same class of reason: this value is concatenated with a
     * path to build a request, and neither can survive that concatenation with
     * its meaning intact.
     *
     * @param mixed $url
     *
     * @return bool
     */
    public static function isSafeApiBase($url)
    {
        $parts = self::parseHttp($url);
        if ($parts === null) {
            return false;
        }
        if (isset($parts['query']) || isset($parts['fragment'])) {
            return false;
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        if ($parts['scheme'] === 'https') {
            return true;
        }

        return !self::isPublicHost($parts['host']);
    }

    /**
     * The buyer's public IP for the create-payment customer_ip field, or null.
     *
     * Takes the server array rather than reading $_SERVER so the decision is
     * testable without a request.
     *
     * The module mints the payment from the STORE's server, so on a proxied
     * store REMOTE_ADDR is the proxy and the buyer's address only exists in a
     * forwarded header. Those headers are CALLER-CONTROLLED. Anyone can send
     * X-Forwarded-For, so the value produced here is advisory attribution data
     * and must never be treated as an authenticated fact, nor used to gate
     * anything.
     *
     * Order matters and is the opposite of the obvious one. REMOTE_ADDR is
     * consulted FIRST and, when it is already public, wins outright: on a
     * directly served store REMOTE_ADDR is the real peer, and preferring a
     * header over it would hand every buyer complete control of the field.
     * Only when REMOTE_ADDR is private is a forwarded header consulted, and
     * X-Forwarded-For is then walked RIGHT TO LEFT, because the rightmost
     * entries are the ones appended by infrastructure nearest to us while the
     * leftmost is whatever the client claimed.
     *
     * Never returns a private or reserved address: the platform rejects an
     * unparseable customer_ip with a 422 and that fails the entire create
     * call, and a private address carries no attribution value anyway.
     *
     * @param array $server typically $_SERVER
     *
     * @return string|null
     */
    public static function buyerIp(array $server)
    {
        $remote = self::normaliseIp(isset($server['REMOTE_ADDR']) ? $server['REMOTE_ADDR'] : null);
        if ($remote !== null && self::isPublicIp($remote)) {
            return $remote;
        }

        $forwarded = isset($server['HTTP_X_FORWARDED_FOR']) ? $server['HTTP_X_FORWARDED_FOR'] : null;
        if (is_string($forwarded) && $forwarded !== '' && strlen($forwarded) <= self::MAX_URL_BYTES) {
            $hops = explode(',', $forwarded);
            if (count($hops) > self::MAX_FORWARDED_HOPS) {
                $hops = array_slice($hops, -self::MAX_FORWARDED_HOPS);
            }
            for ($i = count($hops) - 1; $i >= 0; --$i) {
                $candidate = self::normaliseIp($hops[$i]);
                if ($candidate !== null && self::isPublicIp($candidate)) {
                    return $candidate;
                }
            }
        }

        $real = self::normaliseIp(isset($server['HTTP_X_REAL_IP']) ? $server['HTTP_X_REAL_IP'] : null);
        if ($real !== null && self::isPublicIp($real)) {
            return $real;
        }

        return null;
    }

    /**
     * Parse an http(s) URL, or null when it is not one.
     *
     * @param mixed $url
     *
     * @return array|null the parse_url() array, scheme lowercased
     */
    private static function parseHttp($url)
    {
        if (!is_string($url) || $url === '' || strlen($url) > self::MAX_URL_BYTES) {
            return null;
        }
        // A URL carrying a control byte or whitespace is refused before parsing
        // rather than trimmed. A trailing newline on a configured value is a
        // header-splitting primitive downstream, and a space inside a host is
        // parsed by parse_url without complaint.
        if (self::hasUnsafeBytes($url)) {
            return null;
        }

        $parts = parse_url($url);
        if (!is_array($parts) || !isset($parts['scheme']) || !isset($parts['host'])) {
            return null;
        }

        $scheme = strtolower($parts['scheme']);
        if ($scheme !== 'http' && $scheme !== 'https') {
            return null;
        }
        if ($parts['host'] === '') {
            return null;
        }
        $parts['scheme'] = $scheme;

        return $parts;
    }

    /**
     * Is this host publicly routable, as far as can be told without DNS?
     *
     * @param string $host as it came out of parse_url(), brackets included
     *
     * @return bool
     */
    private static function isPublicHost($host)
    {
        if (!is_string($host)) {
            return false;
        }
        $host = trim($host);
        if ($host === '' || self::hasUnsafeBytes($host)) {
            return false;
        }

        // parse_url keeps the RFC 3986 brackets on an IPv6 literal.
        $last = strlen($host) - 1;
        if ($host[0] === '[' && $host[$last] === ']') {
            $host = substr($host, 1, $last - 1);
        }

        $host = strtolower($host);
        // The root label is legal and means the same host.
        $host = rtrim($host, '.');
        if ($host === '') {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return self::isPublicIp($host);
        }

        // Numeric-looking but not a valid IP: "010.0.0.1", "2130706433" and
        // "0x7f.1" are all read as 127.0.0.1 by parts of the network stack and
        // as a hostname by others. Refuse rather than pick a side.
        //
        // Anchored \A..\z for the same reason as everywhere else, even though
        // this pattern's polarity means a looser anchor would refuse MORE
        // rather than less. hasUnsafeBytes() above has already rejected every
        // byte at or below 0x20, so a newline never reaches this line either
        // way; matching the house anchor keeps the next reader from copying
        // the one exception into a pattern where the polarity is reversed.
        if (preg_match('/\A[0-9.]+\z/', $host) || preg_match('/\A0[xX]/', $host)) {
            return false;
        }

        if ($host === 'localhost') {
            return false;
        }
        foreach (self::NON_PUBLIC_SUFFIXES as $suffix) {
            if (substr($host, -strlen($suffix)) === $suffix) {
                return false;
            }
        }

        // A name with no dot cannot be a public FQDN; it resolves through the
        // host's own search domains, which are by definition not public.
        if (strpos($host, '.') === false) {
            return false;
        }
        // An empty label ("a..b.com", ".example.com") is malformed. Refusing
        // costs a return URL; accepting sends the platform something it will
        // reject and lose the sale over.
        foreach (explode('.', $host) as $label) {
            if ($label === '' || strlen($label) > 63) {
                return false;
            }
        }

        return true;
    }

    /**
     * Is this textual IP publicly routable?
     *
     * @param string $ip already trimmed
     *
     * @return bool
     */
    private static function isPublicIp($ip)
    {
        if (!is_string($ip) || $ip === '') {
            return false;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return self::isPublicIpv4($ip);
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return self::isPublicIpv6($ip);
        }

        return false;
    }

    /**
     * @param string $ip a string that has already passed FILTER_FLAG_IPV4
     *
     * @return bool
     */
    private static function isPublicIpv4($ip)
    {
        $octets = explode('.', $ip);
        if (count($octets) !== 4) {
            return false;
        }
        $a = (int) $octets[0];
        $b = (int) $octets[1];

        if ($a === 0) {
            return false; // 0.0.0.0/8 this network
        }
        if ($a === 10) {
            return false; // 10.0.0.0/8
        }
        if ($a === 127) {
            return false; // 127.0.0.0/8 loopback
        }
        if ($a === 100 && $b >= 64 && $b <= 127) {
            return false; // 100.64.0.0/10 carrier NAT
        }
        if ($a === 169 && $b === 254) {
            return false; // 169.254.0.0/16 link-local
        }
        if ($a === 172 && $b >= 16 && $b <= 31) {
            return false; // 172.16.0.0/12
        }
        if ($a === 192 && $b === 168) {
            return false; // 192.168.0.0/16
        }
        if ($a >= 224) {
            return false; // 224.0.0.0/4 multicast, 240.0.0.0/4 reserved, broadcast
        }

        // Belt and braces per the spec. Deliberately not the only gate: this
        // flag pair passes 100.64.0.0/10 and passes multicast.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * @param string $ip a string that has already passed FILTER_FLAG_IPV6
     *
     * @return bool
     */
    private static function isPublicIpv6($ip)
    {
        // Without inet_pton the address cannot be examined byte by byte, and a
        // textual comparison on a form that has 296 spellings is not worth
        // getting subtly wrong. Fail closed: the cost is an omitted return URL.
        if (!function_exists('inet_pton')) {
            return false;
        }
        $bytes = inet_pton($ip);
        if (!is_string($bytes) || strlen($bytes) !== 16) {
            return false;
        }

        $first = ord($bytes[0]);

        // ::ffff:0:0/96 IPv4-mapped. Judge the address that is actually being
        // reached, so ::ffff:10.0.0.1 is private and ::ffff:8.8.8.8 is not.
        // This runs BEFORE the flag check below, which rejects the whole /96.
        if (substr($bytes, 0, 10) === str_repeat("\x00", 10)
            && ord($bytes[10]) === 0xFF && ord($bytes[11]) === 0xFF) {
            return self::isPublicIpv4(
                ord($bytes[12]) . '.' . ord($bytes[13]) . '.' . ord($bytes[14]) . '.' . ord($bytes[15])
            );
        }

        if ($bytes === str_repeat("\x00", 16)) {
            return false; // :: unspecified
        }
        if ($bytes === str_repeat("\x00", 15) . "\x01") {
            return false; // ::1 loopback
        }
        if (($first & 0xFE) === 0xFC) {
            return false; // fc00::/7 unique local
        }
        if ($first === 0xFE && (ord($bytes[1]) & 0xC0) === 0x80) {
            return false; // fe80::/10 link-local
        }
        if ($first === 0xFF) {
            return false; // ff00::/8 multicast
        }
        // 2001:db8::/32, the RFC 3849 documentation prefix. Checked here rather
        // than left to the flag pair below, which answers differently on every
        // PHP in this module's supported range: 8.1 refuses it, 8.5 allows it,
        // and 7.2 does BOTH - it allows "2001:db8::1" and refuses the same /32
        // written out as "2001:0db8:85a3::8a2e:370:7334". A merchant's PHP
        // build is not allowed to decide whether a URL is sent.
        if ($first === 0x20 && ord($bytes[1]) === 0x01 && ord($bytes[2]) === 0x0D && ord($bytes[3]) === 0xB8) {
            return false;
        }

        // The flag pair is the backstop for everything not named above, and its
        // reserved table is version-dependent (5f00::/16 is refused on 7.2 and
        // allowed from 8.1). Any range whose answer has a consequence belongs
        // in the explicit list above, not here.
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    /**
     * A single forwarded-header entry or REMOTE_ADDR to a bare textual IP.
     *
     * @param mixed $value
     *
     * @return string|null the address with any brackets and port removed
     */
    private static function normaliseIp($value)
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if ($value === '' || strlen($value) > self::MAX_IP_BYTES || self::hasUnsafeBytes($value)) {
            return null;
        }

        if ($value[0] === '[') {
            $end = strpos($value, ']');
            if ($end === false) {
                return null;
            }
            $value = substr($value, 1, $end - 1);
        } elseif (substr_count($value, ':') === 1) {
            // "1.2.3.4:8080". A bare IPv6 literal always carries at least two
            // colons, so a single one can only be an IPv4 port separator.
            $value = substr($value, 0, strpos($value, ':'));
        }

        if ($value === '' || filter_var($value, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        return $value;
    }

    /**
     * Does this string carry a control byte, a space, or DEL?
     *
     * Bytes above 0x7F are allowed on purpose: a raw UTF-8 hostname is not our
     * business to reject, and the platform is the one that decides about it.
     *
     * @param string $value
     *
     * @return bool
     */
    private static function hasUnsafeBytes($value)
    {
        for ($i = 0, $len = strlen($value); $i < $len; ++$i) {
            $ord = ord($value[$i]);
            if ($ord <= 0x20 || $ord === 0x7F) {
                return true;
            }
        }

        return false;
    }
}
