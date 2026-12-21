(co)authored by ai

# solarman protocol

Reads inverters through a Solarman V5 data logger (Wi-Fi stick, TCP port 8899),
e.g. Deye microinverters (also sold as Bosswerk MI600 and others).
The register maps are the inverter definitions of
[ha-solarman](https://github.com/davidrapan/ha-solarman) (MIT, see `inverter_definitions/LICENSE`).

## Requirements

- php yaml extension (Debian: `apt install php-yaml`)
- the logger must be reachable on TCP port 8899

## Configuration

Admin -> Inverter(s) configuration, protocol `solarman`:

| Field                 | Value                                                    |
|-----------------------|----------------------------------------------------------|
| RS485 \| IP adress    | host name or IP of the logger, e.g. `192.168.1.50`       |
| Communication options | `<logger serial> [<definition>]`, e.g. `1234567890`      |

`<definition>` is a file name from `inverter_definitions/` without `.yaml`;
default `deye_micro`. The logger serial is printed on the stick and shown in
its web interface.

## Values

| 123Solar     | item in the definition                          |
|--------------|-------------------------------------------------|
| I1..I4 V/A/P | PV1..PV4 Voltage / Current / Power              |
| G1V G1A G1P  | Grid Voltage, Grid Current, Power               |
| FRQ          | Grid Frequency                                  |
| INVT         | Temperature or Inverter Temperature             |
| KWHT         | Total Production                                |
| EFF          | Power / PV Power                                |

PV inputs above "Device MPPTs" of the inverter are left out.

KWHT: the register has 0.1 kWh resolution. Between its steps the grid power is
integrated (at most +0.099 kWh), so KWHT has Wh resolution and resyncs when the
register steps. The state is kept in `data/invtN/errors/solarman_kwht.json`.

## Limits

- EFF can exceed 100 % at low power: PV power is computed from voltage and
  current with 0.1 V / 0.1 A resolution.
- Items whose registers or scale depend on the inverter variant (lists in the
  definition, e.g. in deye_hybrid / deye_p3) are skipped.
- `solarman_checks.php` and `solarman_startup.php` are stubs: no state,
  alarms, info file or time sync.
- The library is loaded once by the 123Solar daemon: restart it after
  changing `solarman-lib.php` or `solarman-v5.php`.

## Files

- `scripts/protocols/solarman.php`: the protocol (maps the items to 123Solar)
- `solarman-lib.php`: reads items of a definition (`solarman_read()`)
- `solarman-v5.php`: Solarman V5 TCP client (Modbus function 3/4)
- `inverter_definitions/`: register maps from ha-solarman
- `admin/admin_invt.php` (`$adresslist`) and `admin/whitelistprotocols.php`
  list `solarman`, so the address field is enabled and the protocol can be saved
