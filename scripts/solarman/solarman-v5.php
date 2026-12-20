<?php
/**
 * (co)authored by ai
 * solarman-v5.php - Solarman V5 TCP client (Modbus read via data logger)
 *
 * $c = new SolarmanV5(['host' => .., 'serial' => .., 'port' => 8899, 'slave' => 1, 'timeout' => 10, 'retries' => 2]);
 * $words = $c->readRegisters($address, $quantity, $function);   // function 3 or 4
 */

class SolarmanV5
{
    private const START = "\xA5";
    private const END = "\x15";

    private string $host;
    private int $port;
    private int $serial;
    private int $slave;
    private float $timeout;
    private int $retries;
    private int $sequence;
    /** @var resource|null */
    private $socket = null;

    public function __construct(array $o)
    {
        foreach (['host', 'serial'] as $k) {
            if (!isset($o[$k])) throw new InvalidArgumentException("Missing option: $k");
        }
        $this->host = (string)$o['host'];
        $this->serial = (int)$o['serial'];
        $this->port = (int)($o['port'] ?? 8899);
        $this->slave = (int)($o['slave'] ?? 1);
        $this->timeout = (float)($o['timeout'] ?? 10);
        $this->retries = (int)($o['retries'] ?? 2);

        if ($this->serial < 0 || $this->serial > 0xFFFFFFFF) throw new InvalidArgumentException('Invalid logger serial');
        if ($this->port < 1 || $this->port > 65535) throw new InvalidArgumentException('Invalid port');
        if ($this->slave < 1 || $this->slave > 247) throw new InvalidArgumentException('Invalid slave ID');
        if ($this->timeout <= 0 || $this->timeout > 120) throw new InvalidArgumentException('Invalid timeout');
        if ($this->retries < 1 || $this->retries > 5) throw new InvalidArgumentException('Invalid retries');

        $this->sequence = random_int(1, 254);
    }

    public function __destruct()
    {
        $this->close();
    }

    public function connect(): void
    {
        $this->close();
        $socket = @fsockopen($this->host, $this->port, $errno, $errstr, $this->timeout);
        if (!$socket) throw new RuntimeException("Connection failed: $errstr ($errno)");
        $sec = (int)$this->timeout;
        stream_set_timeout($socket, $sec, (int)(($this->timeout - $sec) * 1e6));
        $this->socket = $socket;
    }

    public function close(): void
    {
        if (is_resource($this->socket)) fclose($this->socket);
        $this->socket = null;
    }

    /** read $quantity registers, retrying (with reconnect) up to 'retries' times */
    public function readRegisters(int $address, int $quantity, int $function = 4): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                if (!is_resource($this->socket)) $this->connect();
                return $this->execute($function, $address, $quantity);
            } catch (Throwable $e) {
                $this->close();
                if ($attempt >= $this->retries) {
                    throw new RuntimeException('Solarman read failed: ' . $e->getMessage(), 0, $e);
                }
                usleep(200000);
            }
        }
    }

    public function readInputRegisters(int $address, int $quantity): array
    {
        return $this->readRegisters($address, $quantity, 4);
    }

    public function readHoldingRegisters(int $address, int $quantity): array
    {
        return $this->readRegisters($address, $quantity, 3);
    }

    // ------------------------------------------------------------ transport

    private function write(string $data): void
    {
        if (!is_resource($this->socket)) throw new RuntimeException('Connection is closed');
        while ($data !== '') {
            $n = @fwrite($this->socket, $data);
            if (!$n) throw new RuntimeException('TCP write failed');
            $data = substr($data, $n);
        }
    }

    private function read(int $length): string
    {
        $data = '';
        while (strlen($data) < $length) {
            $chunk = @fread($this->socket, $length - strlen($data));
            if ($chunk === false || $chunk === '') {
                if (!empty(stream_get_meta_data($this->socket)['timed_out'])) throw new RuntimeException('TCP timeout');
                if (feof($this->socket)) throw new RuntimeException('Logger closed connection');
                throw new RuntimeException('Empty TCP response');
            }
            $data .= $chunk;
        }
        return $data;
    }

    // ------------------------------------------------------------ checksums

    private static function crc(string $data): string
    {
        $crc = 0xFFFF;
        for ($i = 0, $n = strlen($data); $i < $n; $i++) {
            $crc ^= ord($data[$i]);
            for ($j = 0; $j < 8; $j++) $crc = ($crc & 1) ? ($crc >> 1) ^ 0xA001 : $crc >> 1;
        }
        return pack('v', $crc);
    }

    private static function crcOk(string $data): bool
    {
        return strlen($data) >= 4 && hash_equals(self::crc(substr($data, 0, -2)), substr($data, -2));
    }

    private static function checksum(string $data): int
    {
        return array_sum(unpack('C*', $data)) & 0xFF;
    }

    // ------------------------------------------------------------ frames

    private function request(int $function, int $address, int $quantity): string
    {
        if (!in_array($function, [3, 4], true)) throw new InvalidArgumentException('Unsupported function');
        if ($address < 0 || $address > 65535) throw new InvalidArgumentException('Invalid address');
        if ($quantity < 1 || $quantity > 125 || $address + $quantity > 65536) throw new InvalidArgumentException('Invalid quantity');

        $rtu = pack('CCnn', $this->slave, $function, $address, $quantity);
        $rtu .= self::crc($rtu);

        $this->sequence = ($this->sequence + 1) & 0xFF;
        $frame = self::START
            . pack('vCCvV', 15 + strlen($rtu), 0x10, 0x45, $this->sequence, $this->serial)
            . "\x02" . str_repeat("\x00", 14)       // frame type, sensor type, times
            . $rtu;
        return $frame . chr(self::checksum(substr($frame, 1))) . self::END;
    }

    private function receiveFrame(): string
    {
        while ($this->read(1) !== self::START);
        $len = $this->read(2);
        $length = unpack('v', $len)[1];
        if ($length < 10 || $length > 4096) throw new RuntimeException("Invalid V5 length: $length");
        return self::START . $len . $this->read($length + 10);
    }

    /** wait for the V5 response matching our sequence; returns the Modbus RTU part */
    private function receiveRtu(): string
    {
        $deadline = microtime(true) + $this->timeout;
        while (microtime(true) < $deadline) {
            $f = $this->receiveFrame();
            $size = strlen($f);
            if ($size < 27 || $f[$size - 1] !== self::END
                || $size !== 13 + unpack('v', substr($f, 1, 2))[1]
                || $f[3] !== "\x10" || $f[4] !== "\x15"
                || ord($f[5]) !== $this->sequence) {
                continue;                                   // not our response
            }
            if (substr($f, 7, 4) !== pack('V', $this->serial)) throw new RuntimeException('Logger serial mismatch');
            if (ord($f[$size - 2]) !== self::checksum(substr($f, 1, -2))) throw new RuntimeException('Invalid V5 checksum');
            $rtu = substr($f, 25, -2);
            if ($rtu !== "\x05\x00") return $rtu;           // "\x05\x00": logger keep-alive
        }
        throw new RuntimeException('Timeout waiting for matching Modbus response');
    }

    private function execute(int $function, int $address, int $quantity): array
    {
        $this->write($this->request($function, $address, $quantity));
        $rtu = $this->receiveRtu();
        if (strlen($rtu) < 5) throw new RuntimeException('Modbus response too short');

        // some loggers append a second CRC (00 00); check that first: CRC over
        // message + valid CRC is 0, so the appended form passes crcOk() as well
        if (strlen($rtu) >= 7 && substr($rtu, -2) === "\x00\x00" && self::crcOk(substr($rtu, 0, -2))) {
            $rtu = substr($rtu, 0, -2);
        } elseif (!self::crcOk($rtu)) {
            throw new RuntimeException('Invalid Modbus CRC');
        }

        if (ord($rtu[0]) !== $this->slave) throw new RuntimeException('Modbus slave mismatch');
        $fc = ord($rtu[1]);
        if ($fc === ($function | 0x80)) throw new RuntimeException('Modbus exception code: ' . ord($rtu[2]));
        if ($fc !== $function) throw new RuntimeException('Unexpected Modbus function');
        $bytes = ord($rtu[2]);
        if ($bytes !== $quantity * 2) throw new RuntimeException('Modbus byte count mismatch');
        if (strlen($rtu) !== 5 + $bytes) throw new RuntimeException('Modbus response length mismatch');

        return array_values(unpack('n*', substr($rtu, 3, $bytes)));
    }
}
