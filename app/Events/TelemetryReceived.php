<?php

namespace App\Events;

use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class TelemetryReceived implements ShouldBroadcastNow
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    public int $flightId;
    public string $flightNumber;
    public string $status;
    public array $data;
    public int $packetNumber;
    public string $timestamp;
    public array $errors;

    public function __construct(
        int $flightId,
        string $flightNumber,
        string $status,
        array $data,
        int $packetNumber,
        string $timestamp,
        array $errors = []
    ) {
        $this->flightId = $flightId;
        $this->flightNumber = $flightNumber;
        $this->status = $status;
        $this->data = $data;
        $this->packetNumber = $packetNumber;
        $this->timestamp = $timestamp;
        $this->errors = $errors;
    }

    public function broadcastOn(): array
    {
        return [
            new Channel("telemetry.flight.{$this->flightId}"),
        ];
    }

    public function broadcastAs(): string
    {
        return 'telemetry.received';
    }

    public function broadcastWith(): array
    {
        return [
            'flightId' => $this->flightId,
            'flightNumber' => $this->flightNumber,
            'status' => $this->status,
            'data' => $this->data,
            'packetNumber' => $this->packetNumber,
            'timestamp' => $this->timestamp,
            'errors' => $this->errors,
        ];
    }
}
