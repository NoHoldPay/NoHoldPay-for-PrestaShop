<?php
return function ($t) {
    // ------------------------------------------------------------------
    // isPublicUrl - hosts the platform would accept
    // ------------------------------------------------------------------
    $t->true('public https host', NoHoldPayUrl::isPublicUrl('https://shop.example.com/return'));
    $t->true('public http host', NoHoldPayUrl::isPublicUrl('http://shop.example.com/return'));
    $t->true('public host with explicit port', NoHoldPayUrl::isPublicUrl('https://shop.example.com:8443/return'));
    $t->true('public host with path and query', NoHoldPayUrl::isPublicUrl('https://shop.example.com/a/b?id=7&x=1'));
    $t->true('punycode host', NoHoldPayUrl::isPublicUrl('https://xn--bcher-kva.de/return'));
    // "bucher.de" with a real UTF-8 u-umlaut, written as bytes to keep the
    // source ASCII. The platform decides about IDN, not this mirror.
    $t->true('raw utf8 host', NoHoldPayUrl::isPublicUrl("https://b\xc3\xbccher.de/return"));
    $t->true('uppercase host', NoHoldPayUrl::isPublicUrl('https://SHOP.EXAMPLE.COM/return'));
    $t->true('public host trailing root dot', NoHoldPayUrl::isPublicUrl('https://shop.example.com./return'));
    $t->true('public ipv4 literal', NoHoldPayUrl::isPublicUrl('https://8.8.8.8/return'));
    $t->true('public ipv6 literal with port', NoHoldPayUrl::isPublicUrl('https://[2606:4700::1111]:8443/return'));

    // ------------------------------------------------------------------
    // isPublicUrl - reserved names
    // ------------------------------------------------------------------
    $t->false('localhost name', NoHoldPayUrl::isPublicUrl('http://localhost/return'));
    $t->false('localhost with port', NoHoldPayUrl::isPublicUrl('http://localhost:8080/return'));
    $t->false('localhost trailing dot', NoHoldPayUrl::isPublicUrl('http://localhost./return'));
    $t->false('dot localhost suffix', NoHoldPayUrl::isPublicUrl('http://shop.localhost/return'));
    $t->false('dot local suffix', NoHoldPayUrl::isPublicUrl('http://shop.local/return'));
    $t->false('dot test suffix', NoHoldPayUrl::isPublicUrl('http://shop.test/return'));
    $t->false('dot invalid suffix', NoHoldPayUrl::isPublicUrl('http://shop.invalid/return'));
    $t->false('dot example suffix', NoHoldPayUrl::isPublicUrl('http://shop.example/return'));
    $t->false('dot internal suffix', NoHoldPayUrl::isPublicUrl('http://shop.internal/return'));
    $t->false('bare hostname no dot', NoHoldPayUrl::isPublicUrl('http://shop/return'));
    $t->false('empty label in host', NoHoldPayUrl::isPublicUrl('https://a..b.com/return'));
    $t->false('leading dot host', NoHoldPayUrl::isPublicUrl('https://.example.com/return'));

    // ------------------------------------------------------------------
    // isPublicUrl - IPv4 ranges, including both sides of each boundary
    // ------------------------------------------------------------------
    $t->false('ipv4 loopback', NoHoldPayUrl::isPublicUrl('http://127.0.0.1:8080/return'));
    $t->false('ipv4 loopback high', NoHoldPayUrl::isPublicUrl('http://127.255.255.254/return'));
    $t->false('ipv4 ten slash eight', NoHoldPayUrl::isPublicUrl('http://10.1.2.3/return'));
    $t->false('ipv4 172.16 low edge', NoHoldPayUrl::isPublicUrl('http://172.16.0.1/return'));
    $t->false('ipv4 172.31 high edge', NoHoldPayUrl::isPublicUrl('http://172.31.255.254/return'));
    $t->true('ipv4 172.15 below range', NoHoldPayUrl::isPublicUrl('http://172.15.255.254/return'));
    $t->true('ipv4 172.32 above range', NoHoldPayUrl::isPublicUrl('http://172.32.0.1/return'));
    $t->false('ipv4 192.168', NoHoldPayUrl::isPublicUrl('http://192.168.1.10/return'));
    $t->true('ipv4 192.167 below range', NoHoldPayUrl::isPublicUrl('http://192.167.1.10/return'));
    $t->false('ipv4 link local', NoHoldPayUrl::isPublicUrl('http://169.254.169.254/return'));
    $t->false('ipv4 carrier nat low edge', NoHoldPayUrl::isPublicUrl('http://100.64.0.1/return'));
    $t->false('ipv4 carrier nat high edge', NoHoldPayUrl::isPublicUrl('http://100.127.255.254/return'));
    $t->true('ipv4 below carrier nat', NoHoldPayUrl::isPublicUrl('http://100.63.255.254/return'));
    $t->true('ipv4 above carrier nat', NoHoldPayUrl::isPublicUrl('http://100.128.0.1/return'));
    $t->false('ipv4 this network zero', NoHoldPayUrl::isPublicUrl('http://0.0.0.0/return'));
    $t->false('ipv4 this network nonzero', NoHoldPayUrl::isPublicUrl('http://0.1.2.3/return'));
    $t->false('ipv4 multicast low edge', NoHoldPayUrl::isPublicUrl('http://224.0.0.1/return'));
    $t->true('ipv4 below multicast', NoHoldPayUrl::isPublicUrl('http://223.255.255.254/return'));
    $t->false('ipv4 reserved 240 range', NoHoldPayUrl::isPublicUrl('http://240.0.0.1/return'));
    $t->false('ipv4 broadcast', NoHoldPayUrl::isPublicUrl('http://255.255.255.255/return'));
    $t->false('ipv4 with octal leading zero', NoHoldPayUrl::isPublicUrl('http://010.0.0.1/return'));
    $t->false('ipv4 as bare integer', NoHoldPayUrl::isPublicUrl('http://2130706433/return'));

    // ------------------------------------------------------------------
    // isPublicUrl - IPv6 ranges
    // ------------------------------------------------------------------
    $t->false('ipv6 loopback', NoHoldPayUrl::isPublicUrl('http://[::1]:8080/return'));
    $t->false('ipv6 unspecified', NoHoldPayUrl::isPublicUrl('http://[::]/return'));
    $t->false('ipv6 link local', NoHoldPayUrl::isPublicUrl('http://[fe80::1]/return'));
    $t->false('ipv6 link local high', NoHoldPayUrl::isPublicUrl('http://[febf::1]/return'));
    $t->false('ipv6 unique local fc00', NoHoldPayUrl::isPublicUrl('http://[fc00::1]/return'));
    $t->false('ipv6 unique local fd00', NoHoldPayUrl::isPublicUrl('http://[fd12:3456::1]/return'));
    $t->false('ipv6 multicast', NoHoldPayUrl::isPublicUrl('http://[ff02::1]/return'));
    // 2001:db8::/32 is the RFC 3849 documentation prefix and is not publicly
    // routable, so the answer is false. It used to assert true, which was
    // whatever the local PHP's filter_var reserved table happened to say: 8.5
    // allows it, 8.1 refuses it, and 7.2 allows the short spelling while
    // refusing the long one. All three spellings below now answer the same way
    // on every supported PHP because the prefix is checked byte by byte.
    $t->false('ipv6 documentation range', NoHoldPayUrl::isPublicUrl('http://[2001:db8::1]/return'));
    $t->false('ipv6 documentation range written in full', NoHoldPayUrl::isPublicUrl('http://[2001:0db8:85a3::8a2e:370:7334]/return'));
    $t->false('ipv6 documentation range upper case', NoHoldPayUrl::isPublicUrl('http://[2001:DB8::1]/return'));
    // The neighbouring /32 is ordinary global unicast, so the refusal above is
    // exactly /32 wide and not a /16 swallowing real addresses.
    $t->true('ipv6 prefix adjacent to the documentation range', NoHoldPayUrl::isPublicUrl('http://[2001:db9::1]/return'));
    $t->true('ipv6 global unicast below the documentation range', NoHoldPayUrl::isPublicUrl('http://[2001:db7::1]/return'));
    $t->false('ipv6 mapped private ipv4', NoHoldPayUrl::isPublicUrl('http://[::ffff:10.0.0.1]/return'));
    $t->true('ipv6 mapped public ipv4', NoHoldPayUrl::isPublicUrl('http://[::ffff:8.8.8.8]/return'));

    // ------------------------------------------------------------------
    // isPublicUrl - malformed and hostile input
    // ------------------------------------------------------------------
    $t->false('empty string url', NoHoldPayUrl::isPublicUrl(''));
    $t->false('null url', NoHoldPayUrl::isPublicUrl(null));
    $t->false('integer url', NoHoldPayUrl::isPublicUrl(1234));
    $t->false('array url', NoHoldPayUrl::isPublicUrl(['https://shop.example.com']));
    $t->false('boolean url', NoHoldPayUrl::isPublicUrl(true));
    $t->false('javascript scheme', NoHoldPayUrl::isPublicUrl('javascript:alert(1)'));
    $t->false('file scheme', NoHoldPayUrl::isPublicUrl('file:///etc/passwd'));
    $t->false('ftp scheme', NoHoldPayUrl::isPublicUrl('ftp://shop.example.com/x'));
    $t->false('scheme relative url', NoHoldPayUrl::isPublicUrl('//shop.example.com/return'));
    $t->false('scheme with no host', NoHoldPayUrl::isPublicUrl('http://'));
    $t->false('space inside host', NoHoldPayUrl::isPublicUrl('http://shop example.com/return'));
    $t->false('trailing newline', NoHoldPayUrl::isPublicUrl("https://shop.example.com/return\n"));
    $t->false('embedded carriage return', NoHoldPayUrl::isPublicUrl("https://shop.example.com/re\rturn"));
    $t->false('embedded null byte', NoHoldPayUrl::isPublicUrl("https://shop.example.com/re\x00turn"));
    $t->false('url beyond length cap', NoHoldPayUrl::isPublicUrl('https://shop.example.com/' . str_repeat('a', 4096)));

    // ------------------------------------------------------------------
    // isHttpUrl - shape only, never reachability
    // ------------------------------------------------------------------
    $t->true('http url https', NoHoldPayUrl::isHttpUrl('https://shop.example.com/x'));
    $t->true('http url plain http', NoHoldPayUrl::isHttpUrl('http://shop.example.com/x'));
    $t->true('http url with path and query', NoHoldPayUrl::isHttpUrl('https://shop.example.com/a?b=c#d'));
    $t->true('http url uppercase scheme', NoHoldPayUrl::isHttpUrl('HTTPS://shop.example.com/x'));
    $t->true('http url localhost still http', NoHoldPayUrl::isHttpUrl('http://localhost:8080/x'));
    $t->true('http url ipv6 literal', NoHoldPayUrl::isHttpUrl('http://[::1]/x'));
    $t->false('http url javascript scheme', NoHoldPayUrl::isHttpUrl('javascript:alert(1)'));
    $t->false('http url file scheme', NoHoldPayUrl::isHttpUrl('file:///etc/passwd'));
    $t->false('http url ftp scheme', NoHoldPayUrl::isHttpUrl('ftp://shop.example.com/x'));
    $t->false('http url no host', NoHoldPayUrl::isHttpUrl('http:///return'));
    $t->false('http url empty string', NoHoldPayUrl::isHttpUrl(''));
    $t->false('http url null', NoHoldPayUrl::isHttpUrl(null));
    $t->false('http url integer', NoHoldPayUrl::isHttpUrl(80));
    $t->false('http url bare path', NoHoldPayUrl::isHttpUrl('/return'));

    // ------------------------------------------------------------------
    // isSafeApiBase
    // ------------------------------------------------------------------
    $t->true('api base https root', NoHoldPayUrl::isSafeApiBase('https://api.noholdpay.com'));
    $t->true('api base https with path', NoHoldPayUrl::isSafeApiBase('https://api.noholdpay.com/api/v1'));
    $t->true('api base https with port', NoHoldPayUrl::isSafeApiBase('https://api.noholdpay.com:8443/api/v1'));
    $t->true('api base http localhost mock', NoHoldPayUrl::isSafeApiBase('http://localhost:8080'));
    $t->true('api base http loopback ip', NoHoldPayUrl::isSafeApiBase('http://127.0.0.1:8080/api/v1'));
    $t->true('api base http private ip', NoHoldPayUrl::isSafeApiBase('http://192.168.1.10/api/v1'));
    $t->true('api base http dot test host', NoHoldPayUrl::isSafeApiBase('http://api.test/api/v1'));
    $t->false('api base plain http public host', NoHoldPayUrl::isSafeApiBase('http://api.noholdpay.com/api/v1'));
    $t->false('api base userinfo user and pass', NoHoldPayUrl::isSafeApiBase('https://user:pass@evil.example.com/'));
    $t->false('api base userinfo user only', NoHoldPayUrl::isSafeApiBase('https://api.noholdpay.com@evil.example.com/'));
    $t->false('api base userinfo on local host', NoHoldPayUrl::isSafeApiBase('http://user:pass@localhost:8080/'));
    $t->false('api base with query string', NoHoldPayUrl::isSafeApiBase('https://api.noholdpay.com/api/v1?key=live'));
    $t->false('api base with fragment', NoHoldPayUrl::isSafeApiBase('https://api.noholdpay.com/api/v1#frag'));
    $t->false('api base with trailing space', NoHoldPayUrl::isSafeApiBase('https://api.noholdpay.com '));
    $t->false('api base with inner space', NoHoldPayUrl::isSafeApiBase('https://api noholdpay.com'));
    $t->false('api base with control byte', NoHoldPayUrl::isSafeApiBase("https://api.noholdpay.com\r\nX: 1"));
    $t->false('api base with tab', NoHoldPayUrl::isSafeApiBase("https://api.noholdpay.com\t/v1"));
    $t->false('api base ftp scheme', NoHoldPayUrl::isSafeApiBase('ftp://api.noholdpay.com'));
    $t->false('api base no scheme', NoHoldPayUrl::isSafeApiBase('api.noholdpay.com'));
    $t->false('api base empty string', NoHoldPayUrl::isSafeApiBase(''));
    $t->false('api base null', NoHoldPayUrl::isSafeApiBase(null));
    $t->false('api base array', NoHoldPayUrl::isSafeApiBase(['https://api.noholdpay.com']));

    // ------------------------------------------------------------------
    // buyerIp
    // ------------------------------------------------------------------
    $t->null('buyer ip empty server array', NoHoldPayUrl::buyerIp([]));
    $t->eq(
        'buyer ip remote addr public only',
        NoHoldPayUrl::buyerIp(['REMOTE_ADDR' => '203.0.113.9']),
        '203.0.113.9'
    );
    $t->null('buyer ip remote addr private only', NoHoldPayUrl::buyerIp(['REMOTE_ADDR' => '10.0.0.7']));
    $t->null('buyer ip remote addr loopback only', NoHoldPayUrl::buyerIp(['REMOTE_ADDR' => '127.0.0.1']));
    $t->null('buyer ip remote addr malformed only', NoHoldPayUrl::buyerIp(['REMOTE_ADDR' => 'not-an-ip']));
    $t->null('buyer ip remote addr non string', NoHoldPayUrl::buyerIp(['REMOTE_ADDR' => ['203.0.113.9']]));

    // A public REMOTE_ADDR is the real peer on a directly served store, so a
    // header must not be able to overwrite it. Delete that branch and this case
    // starts returning the attacker-supplied value.
    $t->eq(
        'buyer ip public remote addr beats forwarded header',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '203.0.113.9',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
        ]),
        '203.0.113.9'
    );

    $t->eq(
        'buyer ip single forwarded entry behind proxy',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.7',
        ]),
        '198.51.100.7'
    );
    $t->eq(
        'buyer ip forwarded chain private then public',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '10.0.0.5, 198.51.100.7',
        ]),
        '198.51.100.7'
    );
    // Right to left: the rightmost entry is the one our own infrastructure
    // appended, the leftmost is whatever the client claimed.
    $t->eq(
        'buyer ip forwarded chain walks right to left',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 198.51.100.7',
        ]),
        '198.51.100.7'
    );
    $t->eq(
        'buyer ip forwarded chain skips trailing private hops',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9, 10.0.0.5, 192.168.1.1',
        ]),
        '203.0.113.9'
    );
    $t->null(
        'buyer ip forwarded chain entirely private',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '10.0.0.5, 192.168.1.1, 172.16.0.9',
        ])
    );
    $t->eq(
        'buyer ip forwarded entries with surrounding spaces',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => "  203.0.113.9  ,   10.0.0.5  ",
        ]),
        '203.0.113.9'
    );
    $t->null(
        'buyer ip forwarded malformed entries',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => 'unknown, <script>, 999.1.1.1',
        ])
    );
    $t->null(
        'buyer ip forwarded only commas',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => ',,,',
        ])
    );
    $t->null(
        'buyer ip forwarded empty string',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '',
        ])
    );
    $t->null(
        'buyer ip forwarded non string',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => ['198.51.100.7'],
        ])
    );
    $t->eq(
        'buyer ip forwarded entry carries a port',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '198.51.100.7:52344',
        ]),
        '198.51.100.7'
    );
    $t->eq(
        'buyer ip forwarded bracketed ipv6 with port',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '[2606:4700::1111]:52344',
        ]),
        '2606:4700::1111'
    );
    $t->eq(
        'buyer ip forwarded bare public ipv6',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => 'fd00::1',
            'HTTP_X_FORWARDED_FOR' => '2606:4700::1111',
        ]),
        '2606:4700::1111'
    );
    $t->null(
        'buyer ip forwarded private ipv6 only',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => 'fd00::1',
            'HTTP_X_FORWARDED_FOR' => 'fe80::1, ::1',
        ])
    );
    $t->eq(
        'buyer ip real ip header when forwarded absent',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_REAL_IP' => '198.51.100.7',
        ]),
        '198.51.100.7'
    );
    $t->eq(
        'buyer ip forwarded wins over real ip header',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9',
            'HTTP_X_REAL_IP' => '198.51.100.7',
        ]),
        '203.0.113.9'
    );
    $t->eq(
        'buyer ip real ip used when forwarded all private',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '10.0.0.5',
            'HTTP_X_REAL_IP' => '198.51.100.7',
        ]),
        '198.51.100.7'
    );
    $t->null(
        'buyer ip real ip private',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_REAL_IP' => '192.168.1.10',
        ])
    );
    $t->null(
        'buyer ip carrier nat never returned',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '100.64.0.1',
            'HTTP_X_FORWARDED_FOR' => '100.127.255.254',
        ])
    );
    $t->null(
        'buyer ip forwarded header beyond hop cap stays private',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.9, ' . implode(', ', array_fill(0, 40, '10.0.0.5')),
        ])
    );
    $t->eq(
        'buyer ip forwarded header with control byte in one entry',
        NoHoldPayUrl::buyerIp([
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => "198.51.100.7, 203.0.113\x00.9",
        ]),
        '198.51.100.7'
    );

    // ------------------------------------------------------------------
    // The numeric-host refusal is anchored \A..\z like every other pattern in
    // the module. That pattern's polarity is inverted - it refuses rather than
    // admits - so the looser anchor was refusing MORE, and tightening it moves
    // in the unsafe direction on its own. What makes it safe is the
    // control-byte check that runs first, so that check is pinned here rather
    // than assumed by whoever reads the anchor next.
    // ------------------------------------------------------------------
    $t->false('url with a trailing newline', NoHoldPayUrl::isPublicUrl("https://shop.example.com/return\n"));
    $t->false('loopback literal with a trailing newline', NoHoldPayUrl::isPublicUrl("http://127.0.0.1\n"));
    $t->false('dotted decimal host with a trailing newline', NoHoldPayUrl::isPublicUrl("http://010.0.0.1\n"));
    $t->false('integer host with a trailing newline', NoHoldPayUrl::isPublicUrl("http://2130706433\n"));
    $t->false('hex host with a trailing newline', NoHoldPayUrl::isPublicUrl("http://0x7f.1\n"));
    $t->false('api base with a trailing newline', NoHoldPayUrl::isSafeApiBase("https://api.example.com\n"));
    $t->false('http url with an embedded newline in the host', NoHoldPayUrl::isHttpUrl("https://shop.example\n.com"));
    $t->false('http url with a trailing carriage return', NoHoldPayUrl::isHttpUrl("https://shop.example.com\r"));
};
