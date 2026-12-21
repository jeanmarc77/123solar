<?php
// (co)authored by ai
// solarman-lib.php - read items of a ha-solarman inverter definition via Solarman V5
// solarman_read($host, $serial, $inverter, $names) => [name => value]
// needs php-yaml
require_once __DIR__ . '/solarman-v5.php';

const SOLARMAN_MAX_GAP = 16;    // merge register reads across gaps up to this size

function solarman_definition(string $inverter): array
{
    static $cache = [];
    if (!preg_match('/^[A-Za-z0-9_.-]+$/', $inverter)) throw new InvalidArgumentException("bad inverter name: $inverter");
    if (!isset($cache[$inverter])) {
        $file = __DIR__ . "/inverter_definitions/$inverter.yaml";
        $def = is_file($file) ? yaml_parse_file($file) : false;
        if (!is_array($def)) throw new RuntimeException("cannot load $file");
        $cache[$inverter] = $def;
    }
    return $cache[$inverter];
}

// all registers an item needs
function solarman_regs(array $it): array
{
    $r = $it['registers'] ?? [];
    foreach ($it['sensors'] ?? [] as $s) {
        $r = array_merge($r, $s['registers'] ?? [], $s['multiply']['registers'] ?? []);
    }
    return $r;
}

// items using per-variant lists (nested registers, scale lists, ...) are not supported
function solarman_supported(array $it): bool
{
    if (array_filter(solarman_regs($it), fn($r) => !is_int($r))) return false;
    $parts = [$it];
    foreach ($it['sensors'] ?? [] as $s) {
        $parts[] = $s;
        if (isset($s['multiply'])) $parts[] = $s['multiply'];
    }
    foreach ($parts as $p) {
        foreach (['scale', 'offset', 'divide', 'mask', 'bit'] as $k) {
            if (isset($p[$k]) && !is_int($p[$k]) && !is_float($p[$k])) return false;
        }
    }
    return true;
}

// modbus function code of an item: item code, request range code, default, 3
function solarman_fc(array $it, array $def): int
{
    $c = $it['code'] ?? null;
    if (is_array($c)) $c = $c['read'] ?? null;
    if ($c !== null) return (int)$c;
    $r0 = min(solarman_regs($it));
    foreach ($def['requests'] ?? [] as $rq) {
        $c = $rq['code'] ?? $rq['mb_functioncode'] ?? null;
        if ($c !== null && $r0 >= $rq['start'] && $r0 <= $rq['end']) return (int)$c;
    }
    return (int)($def['default']['code'] ?? 3);
}

// numeric value of $it['registers'] (first register = low word), ha-solarman semantics
function solarman_value(array $it, array $data): int|float|null
{
    $v = 0;
    $bits = 0;
    foreach ($it['registers'] as $r) {
        if (!isset($data[$r])) return null;
        $v |= ($data[$r] & 0xFFFF) << $bits;
        $bits += 16;
    }
    $signed = in_array($it['rule'] ?? 1, [2, 4], true) || array_key_exists('signed', $it);
    if ($signed) {
        if ($bits < 64 && $v >= (1 << ($bits - 1))) $v -= 1 << $bits;
    } else {
        if (isset($it['mask'])) $v &= $it['mask'];
        if (isset($it['bit'])) $v = ($v >> $it['bit']) & 1;
    }
    $v = ($v - ($it['offset'] ?? 0)) * ($it['scale'] ?? 1);
    if (!empty($it['divide'])) $v = intdiv((int)$v, $it['divide']);
    return $v;
}

function solarman_decode(array $it, array $data): int|float|null
{
    if (!isset($it['sensors'])) {
        $v = solarman_value($it, $data);
    } else {
        // composite: sub-sensors inherit the parent's scale etc. (inferred, not
        // verified against ha-solarman; gives V*I = W for deye_micro)
        $inherit = array_intersect_key($it, array_flip(['rule', 'scale', 'offset', 'signed', 'divide']));
        $v = 0;
        foreach ($it['sensors'] as $s) {
            if (empty($s['registers'])) continue;
            $n = solarman_value($s + $inherit, $data);
            if (isset($s['multiply'])) {
                $m = solarman_value($s['multiply'] + $inherit, $data);
                $n = ($n === null || $m === null) ? null : $n * $m;
            }
            if ($n === null) return null;
            switch ($s['operator'] ?? 'add') {
                case 'subtract': $v -= $n; break;
                case 'multiply': $v *= $n; break;
                case 'divide': if ($n != 0) $v /= $n; break;
                default: $v += $n;
            }
        }
    }
    if ($v !== null && $v < 0 && array_key_exists('uint', $it)) $v = 0;
    return $v;
}

// read registers [fc => [reg => true]] in spans; returns [fc => [reg => word]]
// a failed span is retried register by register; no connection aborts
function solarman_read_registers(SolarmanV5 $client, array $want, int $maxspan): array
{
    $data = [];
    foreach ($want as $fc => $set) {
        $regs = array_keys($set);
        sort($regs);
        $spans = [];
        foreach ($regs as $r) {
            $last = array_key_last($spans);
            if ($last !== null && $r - $spans[$last][1] <= SOLARMAN_MAX_GAP && $r - $spans[$last][0] < $maxspan) {
                $spans[$last][1] = $r;
            } else {
                $spans[] = [$r, $r];
            }
        }
        foreach ($spans as [$a, $b]) {
            try {
                foreach ($client->readRegisters($a, $b - $a + 1, $fc) as $k => $w) $data[$fc][$a + $k] = $w;
            } catch (Throwable $e) {
                foreach ($regs as $r) {
                    if ($r < $a || $r > $b) continue;
                    try {
                        $data[$fc][$r] = $client->readRegisters($r, 1, $fc)[0];
                    } catch (Throwable $e) {
                        if (str_contains($e->getMessage(), 'Connection failed')) throw $e;
                    }
                }
            }
        }
    }
    return $data;
}

// read the named items (any group); items with mppt > "Device MPPTs" are left out
// returns [name => value] for names found in the definition;
// value null if its registers could not be read; throws on connection failure
function solarman_read(string $host, int $serial, string $inverter, array $names): array
{
    $def = solarman_definition($inverter);

    $items = [];        // [item, fc]
    $mppt = null;       // "Device MPPTs" item
    $want = [];         // fc => reg => true
    foreach ($def['parameters'] ?? [] as $g) {
        foreach ($g['items'] ?? [] as $it) {
            $show = in_array($it['name'] ?? '', $names, true);
            $isMppt = ($it['name'] ?? '') === 'Device MPPTs';
            if (!($show || $isMppt)) continue;
            $regs = solarman_regs($it);
            if (!$regs || !solarman_supported($it)) continue;
            $fc = solarman_fc($it, $def);
            foreach ($regs as $r) $want[$fc][$r] = true;
            if ($isMppt) $mppt = [$it, $fc];
            if ($show) $items[] = [$it, $fc];
        }
    }

    $client = new SolarmanV5(['host' => $host, 'serial' => $serial]);
    try {
        $client->connect();
        $data = solarman_read_registers($client, $want, (int)($def['default']['max_size'] ?? 100));
    } finally {
        $client->close();
    }

    $mppts = $mppt ? solarman_decode($mppt[0], $data[$mppt[1]] ?? []) : null;
    $out = [];
    foreach ($items as [$it, $fc]) {
        if ($mppts && ($it['mppt'] ?? 0) > $mppts) continue;
        $v = solarman_decode($it, $data[$fc] ?? []);
        if (is_float($v)) $v = round($v, (int)($it['digits'] ?? $def['default']['digits'] ?? 6));
        $out[$it['name'] ?? ''] = $v;
    }
    return $out;
}
