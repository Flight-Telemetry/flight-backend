<?php

namespace App\Services;

use React\EventLoop\LoopInterface;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use App\Events\TelemetryReceived;

class TelemetryProcessor
{
    private LoopInterface $loop;
    private TcpClientManager $tcpManager;
    private MemoryMonitor $memoryMonitor;
    private array $flights = [];

    public function __construct(
        LoopInterface $loop,
        TcpClientManager $tcpManager,
        MemoryMonitor $memoryMonitor
    ) {
        $this->loop = $loop;
        $this->tcpManager = $tcpManager;
        $this->memoryMonitor = $memoryMonitor;
    }

    public function start(): void
    {
        $this->fetchAndConnectFlights();
        
        $this->loop->addPeriodicTimer(5, function () {
            if ($this->memoryMonitor->isLimitExceeded()) {
                Log::warning('Memory limit exceeded: ' . $this->memoryMonitor->formatBytes($this->memoryMonitor->getCurrentMemory()));
                $this->restart();
            }
        });
        
        $this->loop->addPeriodicTimer(60, function () {
            $this->fetchAndConnectFlights();
        });
        
        $this->loop->run();
    }

    public function stop(): void
    {
        $this->tcpManager->disconnectAll();
        
        $this->loop->stop();
        // if ($this->loop->isRunning()) {
        //     $this->loop->stop();
        // }
    }

    private function fetchAndConnectFlights(): void
    {
        try {
            $url = config('telemetry.api_url');
            $response = Http::timeout(10)->get($url);

            if (!$response->successful()) {
                Log::error('Failed to fetch flight list: ' . $response->status());
                return;
            }

            $flights = $response->json();
            
            if (!is_array($flights)) {
                Log::error('Invalid flight list format');
                return;
            }

            $this->flights = $flights;

            foreach ($flights as $flight) {
                $flightId = $flight['id'] ?? null;
                $telemetryPort = $flight['telemetryPort'] ?? null;

                if (!$flightId || !$telemetryPort) {
                    continue;
                }

                if (!$this->tcpManager->isConnected($flightId)) {
                    $host = config('telemetry.host');
                    $intervalMs = config('telemetry.subscription.default_interval', 1000);

                    $this->tcpManager->connect(
                        $flightId,
                        $host,
                        $telemetryPort,
                        $intervalMs,
                        function (int $flightId, array $data) {
                            $this->handleTelemetryData($flightId, $data);
                        },
                        function (int $flightId, string $status) {
                            $this->handleStatusChange($flightId, $status);
                        }
                    );
                }
            }

        } catch (\Exception $e) {
            Log::error('Error fetching flight list: ' . $e->getMessage());
            Log::error('Stack trace: ' . $e->getTraceAsString());
        }
    }

    private function handleTelemetryData(int $flightId, array $data): void
    {
        $status = $this->tcpManager->getStatus($flightId);
        
        $event = new TelemetryReceived(
            $flightId,
            $data['flightNumber'] ?? '',
            $status,
            $data['data'] ?? [],
            $data['packetNumber'] ?? 0,
            $data['timestamp'] ?? now()->toIso8601String(),
            $data['errors'] ?? []
        );
        
        try {
            broadcast($event);
        } catch (\Exception $e) {
            Log::error("Failed to broadcast event for flight {$flightId}: " . $e->getMessage());
            Log::error("Broadcast error trace: " . $e->getTraceAsString());
        }
    }

    private function handleStatusChange(int $flightId, string $status): void
    {
        if ($status === 'CLOSED') {
            return;
        }
        
        $flight = collect($this->flights)->firstWhere('id', $flightId);
        $flightNumber = $flight['flightNumber'] ?? '';
        
        $event = new TelemetryReceived(
            $flightId,
            $flightNumber,
            $status,
            [],
            0,
            now()->toIso8601String(),
            []
        );
        
        try {
            broadcast($event);
        } catch (\Exception $e) {
            Log::error("Failed to broadcast status change for flight {$flightId}: " . $e->getMessage());
            Log::error("Broadcast error trace: " . $e->getTraceAsString());
        }
    }

    private function restart(): void
    {
        Log::warning('Memory limit exceeded. Signaling restart...', [
            'memory_usage' => $this->memoryMonitor->formatBytes($this->memoryMonitor->getCurrentMemory()),
            'memory_limit' => $this->memoryMonitor->formatBytes($this->memoryMonitor->getMemoryLimit()),
        ]);
        $this->stop();
        
        throw new \RuntimeException('Memory limit exceeded - restart required');
    }
}
