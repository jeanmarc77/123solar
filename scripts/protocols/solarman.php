<?php
// (co)authored by ai
// 123solar protocol: inverter with Solarman V5 data logger (e.g. Deye microinverter)
// Register map: ha-solarman inverter definitions in misc/solarman/inverter_definitions/
// Library and definitions: misc/solarman/ (see misc/solarman/README.md)
//
// Admin -> Inverter(s) configuration:
//   'RS485 | IP adress':      <host or IP of the logger>, e.g. 192.168.1.50
//   'Communication options':  <logger serial> [<inverter definition, default deye_micro>]
//                             e.g. 1234567890 deye_micro
// The address field is enabled by 'solarman' in $adresslist in admin/admin_invt.php.
//
// needs php-yaml

if (!defined('checkaccess')) {die('Direct access not permitted');}
require_once __DIR__ . '/../../misc/solarman/solarman-lib.php';

$CMD_RETURN = ''; // always initialize
$HOST = trim((string)${'ADR'.$invt_num});
list ($SN, $INVERTER) = array_pad(preg_split('/\s+/', trim(${'COMOPTION'.$invt_num})), 2, 'deye_micro');

$I1V = $I1A = $I1P = $I2V = $I2A = $I2P = null;
$I3V = $I3A = $I3P = $I4V = $I4A = $I4P = null;
$G1V = $G1A = $G1P = $G2V = $G2A = $G2P = $G3V = $G3A = $G3P = null;
$FRQ = $EFF = $INVT = $KWHT = null;
$BOOT = 0;
$RET = 'NOK';

// 123solar variable => item names in the definition, first one found is used
$SOLARMAN_MAP = [
    'I1V' => ['PV1 Voltage'], 'I1A' => ['PV1 Current'], 'I1P' => ['PV1 Power'],
    'I2V' => ['PV2 Voltage'], 'I2A' => ['PV2 Current'], 'I2P' => ['PV2 Power'],
    'I3V' => ['PV3 Voltage'], 'I3A' => ['PV3 Current'], 'I3P' => ['PV3 Power'],
    'I4V' => ['PV4 Voltage'], 'I4A' => ['PV4 Current'], 'I4P' => ['PV4 Power'],
    'G1V' => ['Grid Voltage'],
    'G1A' => ['Grid Current'],
    'G1P' => ['Power'],
    'FRQ' => ['Grid Frequency'],
    'INVT' => ['Temperature', 'Inverter Temperature'],
    'KWHT' => ['Total Production'],     // kWh
    'SOLARMAN_PV' => ['PV Power'],      // for EFF
];

try {
    $SOLARMAN = solarman_read($HOST, (int)$SN, trim($INVERTER), array_merge(...array_values($SOLARMAN_MAP)));
    $CMD_RETURN = 'OK';
    foreach ($SOLARMAN_MAP as $SOLARMAN_VAR => $SOLARMAN_NAMES) {
        $$SOLARMAN_VAR = null;
        foreach ($SOLARMAN_NAMES as $SOLARMAN_NAME) {
            if (array_key_exists($SOLARMAN_NAME, $SOLARMAN)) {
                $$SOLARMAN_VAR = $SOLARMAN[$SOLARMAN_NAME];
                break;
            }
        }
    }
    if ($SOLARMAN_PV > 0 && $G1P !== null) $EFF = round($G1P / $SOLARMAN_PV * 100, 1);

    // after power-up the inverter reports zeros for a few samples: not a valid dataset
    if (!($KWHT > 0)) $KWHT = null;

    // KWHT: the register has 0.1 kWh resolution; between its steps add the
    // integrated grid power (max 0.099 kWh), resync when the register steps
    if ($KWHT !== null && $G1P !== null) {
        $SOLARMAN_FILE = "$INVTDIR/errors/solarman_kwht.json";
        $SOLARMAN_NOW = time();
        $SOLARMAN_ST = json_decode((string)@file_get_contents($SOLARMAN_FILE), true);
        if (!is_array($SOLARMAN_ST) || $KWHT > $SOLARMAN_ST['base'] || $KWHT < $SOLARMAN_ST['base'] - 1) {
            $SOLARMAN_ST = ['base' => $KWHT, 'extra' => 0.0, 'ts' => $SOLARMAN_NOW];
        } else {
            $SOLARMAN_DT = $SOLARMAN_NOW - $SOLARMAN_ST['ts'];
            if ($SOLARMAN_DT > 0 && $SOLARMAN_DT <= 600) {      // no integration over gaps
                $SOLARMAN_ST['extra'] = min(0.099, $SOLARMAN_ST['extra'] + $G1P * $SOLARMAN_DT / 3600000);
            }
            $SOLARMAN_ST['ts'] = $SOLARMAN_NOW;
        }
        file_put_contents($SOLARMAN_FILE, json_encode($SOLARMAN_ST));
        $KWHT = round($SOLARMAN_ST['base'] + $SOLARMAN_ST['extra'], 6);
    }

    if ($G1V > 0 && $G1P !== null && $KWHT !== null) $RET = 'OK';
} catch (Throwable $SOLARMAN_E) {
    if ($DEBUG) {
        file_put_contents("$INVTDIR/errors/solarman.log",
            date('Ymd H:i:s') . ': ' . $SOLARMAN_E->getMessage() . "\n", FILE_APPEND);
    }
}
?>
