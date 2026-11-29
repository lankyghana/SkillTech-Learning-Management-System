<?php

/*
 * An IP address, or a range no wider than /8 (IPv4) or /16 (IPv6). Everything else is dropped:
 * "*", "REMOTE_ADDR", "0.0.0.0/0" and the like would let any caller state its own address.
 */
$isProxy = static function (string $entry): bool {
    [$address, $length] = explode('/', $entry, 2) + [1 => null];

    $family = match (true) {
        filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false => ['narrowest' => 32, 'widest' => 8],
        filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false => ['narrowest' => 128, 'widest' => 16],
        default => null,
    };

    return $family !== null && ($length === null
        || (ctype_digit($length) && $length >= $family['widest'] && $length <= $family['narrowest']));
};

return [

    /*
    |--------------------------------------------------------------------------
    | Trusted reverse proxies
    |--------------------------------------------------------------------------
    |
    | The addresses or CIDR ranges of the proxies in front of this application.
    | Only they may state the visitor's address and the original scheme. Rate
    | limits and the security audit log depend on that address.
    |
    | Empty means no proxy is trusted: forwarding headers are ignored and the
    | connecting address is used. Keep this value an array. When it is missing,
    | the framework trusts every caller on some host names, and the caller
    | chooses the host name.
    |
    | TRUSTED_PROXIES is a comma-separated list. Set it only to infrastructure
    | that has been confirmed on the actual server.
    |
    */

    'proxies' => array_values(array_filter(
        array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))),
        $isProxy,
    )),

];
