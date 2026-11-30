<?php

/*
| Keys of the confidential data (docs/security/security-policy.md, mục 4). Not APP_KEY, and not in the repository:
| each is the base64 of 32 random bytes, e.g. php -r "echo base64_encode(random_bytes(32));". A version is added
| (DATA_KEY_V2, ...) and made current when a key is replaced; the old versions stay until nothing they wrote is left.
| The blind index has keys of its own, so that one leaked key does not give the other.
*/
$versions = static function (string $prefix): array {
    $keys = [];
    foreach (range(1, 9) as $version) {
        $value = env($prefix.$version);
        if (is_string($value) && $value !== '') {
            $keys[$version] = $value;
        }
    }

    return $keys;
};

return [

    'encryption' => [
        'current' => (int) env('DATA_KEY_CURRENT', 0),
        'versions' => $versions('DATA_KEY_V'),
    ],

    'blind_index' => [
        'current' => (int) env('BLIND_INDEX_KEY_CURRENT', 0),
        'versions' => $versions('BLIND_INDEX_KEY_V'),
    ],

];
