<?php

namespace App\Services;

class CrcValidator
{
    private const POLYNOMIAL = 0x1021;
    private const INITIAL_VALUE = 0xFFFF;
    private const XOR_OUTPUT = 0x0000;

    public function calculate(array $bytes): int
    {
        $crc = self::INITIAL_VALUE;

        foreach ($bytes as $byte) {
            $crc ^= ($byte << 8);
            
            for ($i = 0; $i < 8; $i++) {
                if ($crc & 0x8000) {
                    $crc = (($crc << 1) ^ self::POLYNOMIAL) & 0xFFFF;
                } else {
                    $crc = ($crc << 1) & 0xFFFF;
                }
            }
        }

        return $crc ^ self::XOR_OUTPUT;
    }

    public function validate(array $packet): bool
    {
        if (count($packet) < 36) {
            return false;
        }

        $crcBytes = array_slice($packet, 0, 31);
        
        $receivedCrc = ($packet[0x21] << 8) | $packet[0x22];
        
        $calculatedCrc = $this->calculate($crcBytes);
        
        return $calculatedCrc === $receivedCrc;
    }
}
