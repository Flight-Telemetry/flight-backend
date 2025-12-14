<?php

namespace App\Services;

class DataValidator
{
    private array $ranges;

    public function __construct()
    {
        $this->ranges = config('telemetry.validation');
    }

    public function validate(array $data): array
    {
        $errors = [];
        $formatted = [];

        if (!$this->isInRange($data['altitude'], 'altitude')) {
            $errors[] = 'Altitude out of range: ' . $data['altitude'];
        }
        $formatted['altitude'] = $this->formatDecimal($data['altitude']);

        if (!$this->isInRange($data['speed'], 'speed')) {
            $errors[] = 'Speed out of range: ' . $data['speed'];
        }
        $formatted['speed'] = $this->formatDecimal($data['speed']);

        if (!$this->isInRange($data['acceleration'], 'acceleration')) {
            $errors[] = 'Acceleration out of range: ' . $data['acceleration'];
        }
        $formatted['acceleration'] = $this->formatDecimal($data['acceleration']);

        if (!$this->isInRange($data['thrust'], 'thrust')) {
            $errors[] = 'Thrust out of range: ' . $data['thrust'];
        }
        $formatted['thrust'] = $this->formatDecimal($data['thrust']);

        if (!$this->isInRange($data['temperature'], 'temperature')) {
            $errors[] = 'Temperature out of range: ' . $data['temperature'];
        }
        $formatted['temperature'] = $this->formatDecimal($data['temperature']);

        return [
            'valid' => empty($errors),
            'data' => $formatted,
            'errors' => $errors,
        ];
    }

    private function isInRange(float $value, string $field): bool
    {
        if (!isset($this->ranges[$field])) {
            return false;
        }

        $range = $this->ranges[$field];
        return $value >= $range['min'] && $value <= $range['max'];
    }

    private function formatDecimal(float $value): float
    {
        return round($value, 2);
    }
}
