<?php

/** Parse JSON as typed values, retaining every integer digit and distinguishing strings from numbers. */
function canitoTypedJson(string $json): array
{
    json_decode($json, false, 64, JSON_THROW_ON_ERROR);
    preg_match_all('/"(?:[^"\\\\]|\\\\.)*"|-?(?:0|[1-9]\d*)(?:\.\d+)?(?:[eE][+-]?\d+)?|true|false|null|[{}\[\]:,]/us', $json, $matches);
    $tokens = $matches[0];
    $index = 0;
    $parse = function () use (&$parse, &$index, $tokens): array {
        $token = $tokens[$index++];
        if ($token === '{') {
            $properties = [];
            while ($tokens[$index] !== '}') {
                $key = json_decode($tokens[$index++], true, 2, JSON_THROW_ON_ERROR);
                if (array_key_exists($key, $properties)) {
                    throw new RuntimeException('Propiedad JSON duplicada.');
                }
                $index++;
                $properties[$key] = $parse();
                if ($tokens[$index] === ',') {
                    $index++;
                }
            }
            $index++;
            ksort($properties, SORT_STRING);

            return ['object' => $properties];
        }
        if ($token === '[') {
            $items = [];
            while ($tokens[$index] !== ']') {
                $items[] = $parse();
                if ($tokens[$index] === ',') {
                    $index++;
                }
            }
            $index++;

            return ['array' => $items];
        }
        if ($token[0] === '"') {
            return ['string' => json_decode($token, true, 2, JSON_THROW_ON_ERROR)];
        }
        if (in_array($token, ['true', 'false', 'null'], true)) {
            return ['literal' => $token];
        }

        return ['number' => $token];
    };

    return $parse();
}

/** @return array<string, array> */
function canitoDecodeAccounts(string $json): array
{
    $rows = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
    if (! is_array($rows)) {
        throw new RuntimeException('Metadatos de cuentas inválidos.');
    }
    $result = [];
    foreach ($rows as $row) {
        if (! is_object($row) || ! is_string($row->Host ?? null) || ! is_string($row->User ?? null)
            || ! is_string($row->PrivHex ?? null) || strlen($row->PrivHex) % 2 !== 0 || ! ctype_xdigit($row->PrivHex)) {
            throw new RuntimeException('Identidad o propiedades de cuenta inválidas.');
        }
        $key = $row->Host."\0".$row->User;
        if (isset($result[$key])) {
            throw new RuntimeException('Cuenta duplicada.');
        }
        $result[$key] = canitoTypedJson(hex2bin($row->PrivHex));
        if (! isset($result[$key]['object'])) {
            throw new RuntimeException('Las propiedades deben ser un objeto JSON.');
        }
    }
    ksort($result, SORT_STRING);

    return $result;
}

/** @return array{accounts: int, target_count: int} */
function canitoValidateVersionIdBefore(string $before): array
{
    $accounts = canitoDecodeAccounts($before);
    $root = '127.0.0.1'."\0".'root';
    $properties = $accounts[$root]['object'] ?? [];
    if (($properties['version_id'] ?? ['number' => '0']) !== ['number' => '0']
        || ($properties['access'] ?? null) !== ['number' => '549755813887']
        || ($properties['plugin'] ?? null) !== ['string' => 'mysql_native_password']) {
        throw new RuntimeException('La cuenta inicial difiere de la auditada.');
    }

    return ['accounts' => count($accounts), 'target_count' => 1];
}

/** @return array{accounts: int, only_root_version_id_changed: true, version_id: int} */
function canitoCompareVersionId(string $before, string $after): array
{
    canitoValidateVersionIdBefore($before);
    $original = canitoDecodeAccounts($before);
    $changed = canitoDecodeAccounts($after);
    $root = '127.0.0.1'."\0".'root';
    if (array_keys($original) !== array_keys($changed)
        || ($changed[$root]['object']['version_id'] ?? null) !== ['number' => '101116']) {
        throw new RuntimeException('Cambió el conjunto de cuentas o version_id.');
    }
    unset($original[$root]['object']['version_id'], $changed[$root]['object']['version_id']);
    if ($original !== $changed) {
        throw new RuntimeException('Cambió otra cuenta o propiedad; detener sin reparación automática.');
    }

    return ['accounts' => count($original), 'only_root_version_id_changed' => true, 'version_id' => 101116];
}

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    try {
        $input = json_decode(stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
        $result = isset($input['after'])
            ? canitoCompareVersionId($input['before'], $input['after'])
            : canitoValidateVersionIdBefore($input['before']);
        echo json_encode($result, JSON_THROW_ON_ERROR);
    } catch (Throwable) {
        fwrite(STDERR, 'METADATA_COMPARISON_FAILED');
        exit(1);
    }
}
