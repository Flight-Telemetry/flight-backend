<?php

namespace App\Services;

class MemoryMonitor
{
    private int $memoryLimit;

    public function __construct()
    {
        $this->memoryLimit = config('telemetry.memory_limit', 20 * 1024 * 1024);
    }

    public function getCurrentMemory(): int
    {
        return memory_get_usage(true);
    }

    public function isLimitExceeded(): bool
    {
        return $this->getCurrentMemory() > $this->memoryLimit;
    }

    public function getMemoryLimit(): int
    {
        return $this->memoryLimit;
    }

    public function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= (1 << (10 * $pow));
        
        return round($bytes, 2) . ' ' . $units[$pow];
    }
}
