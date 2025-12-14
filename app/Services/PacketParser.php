<?php

namespace App\Services;

class PacketParser
{
    private array $buffer = [];
    private const PACKET_SIZE = 36;
    private const START_MARKER = 0x82;
    private const END_MARKER = 0x80;

    public function processData(string $data): array
    {
        $this->buffer = array_merge($this->buffer, array_values(unpack('C*', $data)));
        
        $packets = [];
        
        while (count($this->buffer) >= self::PACKET_SIZE) {
            $packet = $this->extractPacket();
            
            if ($packet !== null) {
                $packets[] = $packet;
            }
        }
        
        return $packets;
    }

    private function extractPacket(): ?array
    {
        $startIndex = $this->findStartMarker();
        
        if ($startIndex === null) {
            $this->buffer = [];
            return null;
        }
        
        if ($startIndex > 0) {
            $this->buffer = array_slice($this->buffer, $startIndex);
        }
        
        if (count($this->buffer) < self::PACKET_SIZE) {
            return null;
        }
        
        $packet = array_slice($this->buffer, 0, self::PACKET_SIZE);
        
        if ($packet[0] === self::START_MARKER && $packet[35] === self::END_MARKER) {
            $this->buffer = array_slice($this->buffer, self::PACKET_SIZE);
            return $packet;
        } else {
            $this->buffer = array_slice($this->buffer, 1);
            return null;
        }
    }

    private function findStartMarker(): ?int
    {
        for ($i = 0; $i < count($this->buffer); $i++) {
            if ($this->buffer[$i] === self::START_MARKER) {
                return $i;
            }
        }
        
        return null;
    }

    public function parsePacket(array $packet): array
    {
        if (count($packet) !== self::PACKET_SIZE) {
            throw new \InvalidArgumentException('Packet must be exactly 36 bytes');
        }

        $flightNumberBytes = array_slice($packet, 0x01, 10);
        $flightNumber = rtrim(pack('C*', ...$flightNumberBytes), "\0");
        
        $packetNumber = $packet[0x0B];
        
        $altitude = $this->parseFloatBigEndian(array_slice($packet, 0x0D, 4));
        $speed = $this->parseFloatBigEndian(array_slice($packet, 0x11, 4));
        $acceleration = $this->parseFloatBigEndian(array_slice($packet, 0x15, 4));
        $thrust = $this->parseFloatBigEndian(array_slice($packet, 0x19, 4));
        $temperature = $this->parseFloatBigEndian(array_slice($packet, 0x1D, 4));
        
        $crc = ($packet[0x21] << 8) | $packet[0x22];
        
        return [
            'flightNumber' => $flightNumber,
            'packetNumber' => $packetNumber,
            'altitude' => $altitude,
            'speed' => $speed,
            'acceleration' => $acceleration,
            'thrust' => $thrust,
            'temperature' => $temperature,
            'crc' => $crc,
        ];
    }

    private function parseFloatBigEndian(array $bytes): float
    {
        if (count($bytes) !== 4) {
            throw new \InvalidArgumentException('Float must be exactly 4 bytes');
        }
        
        $packed = pack('C4', $bytes[0], $bytes[1], $bytes[2], $bytes[3]);
        
        $unpacked = unpack('G', $packed);
        
        return $unpacked[1];
    }
}
