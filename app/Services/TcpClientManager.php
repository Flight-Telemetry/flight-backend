<?php

namespace App\Services;

use React\EventLoop\LoopInterface;
use React\Socket\Connector;
use React\Stream\ReadableStreamInterface;
use React\Stream\WritableStreamInterface;
use React\Stream\DuplexStreamInterface;
use Illuminate\Support\Facades\Log;

class TcpClientManager
{
    private LoopInterface $loop;
    private Connector $connector;
    
    private array $flightsState = []; 
    
    private CrcValidator $crcValidator;
    private PacketParser $packetParser;
    private DataValidator $dataValidator;
    
    private const STATUS_WAITING = 'WAITING';
    private const STATUS_VALID = 'VALID';
    private const STATUS_CORRUPTED = 'CORRUPTED';
    private const STATUS_ERROR = 'ERROR';
    private const STATUS_CLOSED = 'CLOSED';

    public function __construct(
        LoopInterface $loop,
        CrcValidator $crcValidator,
        PacketParser $packetParser,
        DataValidator $dataValidator
    ) {
        $this->loop = $loop;
        $this->connector = new Connector($loop);
        $this->crcValidator = $crcValidator;
        $this->packetParser = $packetParser;
        $this->dataValidator = $dataValidator;
    }

    public function connect(int $flightId, string $host, int $port, int $intervalMs, callable $onData, ?callable $onStatusChange = null): bool
    {
        $config = config('telemetry.subscription');
        if ($intervalMs < $config['interval_min'] || $intervalMs > $config['interval_max']) {
            Log::error("Invalid interval for flight {$flightId}: {$intervalMs}ms");
            $this->setStatus($flightId, self::STATUS_ERROR);
            return false;
        }

        $this->initializeFlightState($flightId, $host, $port, $intervalMs, $onData, $onStatusChange);

        $this->attemptConnection($flightId);

        return true;
    }
    
    private function initializeFlightState(int $flightId, string $host, int $port, int $intervalMs, callable $onData, ?callable $onStatusChange): void
    {
        $this->disconnect($flightId); 

        $this->flightsState[$flightId] = [
            'host' => $host,
            'port' => $port,
            'intervalMs' => $intervalMs,
            'onData' => $onData,
            'onStatusChange' => $onStatusChange,
            'status' => self::STATUS_CLOSED,
            'reconnectDelay' => config('telemetry.reconnect.initial_delay', 1),
            'lastReconnectAttempt' => 0,
            'lastData' => [],
            'timer' => null,
            'stream' => null,
            'parser' => null,
        ];
    }

    private function attemptConnection(int $flightId): void
    {
        if (!isset($this->flightsState[$flightId])) {
            return;
        }

        $state = $this->flightsState[$flightId];
        $host = $state['host'];
        $port = $state['port'];
        $intervalMs = $state['intervalMs'];
        $onData = $state['onData'];

        $this->connector->connect("tcp://{$host}:{$port}")->then(
            function ($stream) use ($flightId, $intervalMs, $onData) {
                // 1. Status ကို VALID သို့ ပြောင်းသည် (TelemetryProcessor သည် Data အလွတ် ပို့မည်)
                $this->setStatus($flightId, self::STATUS_VALID);
                
                // Reconnect State များကို ပြန်စသည်
                $this->flightsState[$flightId]['reconnectDelay'] = config('telemetry.reconnect.initial_delay', 1);
                $this->flightsState[$flightId]['lastReconnectAttempt'] = time();
                
                // Reconnect Timer ရှိရင် ဖြုတ်သည်
                if (isset($this->flightsState[$flightId]['timer'])) {
                    $this->loop->cancelTimer($this->flightsState[$flightId]['timer']);
                    $this->flightsState[$flightId]['timer'] = null;
                }
                
                // 2. Connection အောင်မြင်သည်နှင့် နောက်ဆုံး သိမ်းထားသော Data ကို ချက်ချင်း ပို့သည် (FIX: Empty Data ဖြစ်ခြင်းကို ဖြေရှင်းရန်)
                $this->sendLastDataOnReconnect($flightId);
                
                // Stream နှင့် Parser အသစ်ကို State ထဲသို့ ထည့်သည်
                $parser = new PacketParser();
                $this->flightsState[$flightId]['stream'] = $stream;
                $this->flightsState[$flightId]['parser'] = $parser;
                
                // Stream သည် Data ဖတ်နိုင်ကြောင်း စစ်ဆေးပြီး Event Listener ထည့်သည်
                if ($stream instanceof ReadableStreamInterface || $stream instanceof DuplexStreamInterface) {
                    if (method_exists($stream, 'resume')) {
                        $stream->resume();
                    }
                    
                    $stream->on('data', function ($data) use ($flightId, $onData) {
                        if (isset($this->flightsState[$flightId])) {
                            $this->handleIncomingData($flightId, $data, $onData);
                        }
                    });
                } else {
                    Log::error("Stream is not readable for flight {$flightId}.");
                    $this->setStatus($flightId, self::STATUS_ERROR);
                    return;
                }
                
                // Subscription Message ပို့သည်
                $subscriptionJson = json_encode([
                    'type' => 'subscribe',
                    'flightId' => (string)$flightId,
                    'intervalMs' => (int)$intervalMs,
                ], JSON_UNESCAPED_SLASHES);
                
                if ($stream instanceof WritableStreamInterface || $stream instanceof DuplexStreamInterface) {
                    $stream->write($subscriptionJson);
                } else {
                    Log::error("Stream is not writable for flight {$flightId}.");
                    $this->setStatus($flightId, self::STATUS_ERROR);
                    return;
                }
                
                // Error နှင့် Close Event Listener များ
                $stream->on('error', function ($error) use ($flightId) {
                    Log::error("Connection error for flight {$flightId}: " . $error->getMessage());
                    $this->setStatus($flightId, self::STATUS_ERROR);
                    $this->handleDisconnection($flightId);
                });
                
                $stream->on('close', function () use ($flightId) {
                    $this->handleDisconnection($flightId);
                });
                
            },
            // Connection မအောင်မြင်သောအခါ
            function ($error) use ($flightId) {
                Log::error("Failed to connect to flight {$flightId}: " . $error->getMessage());
                $this->setStatus($flightId, self::STATUS_ERROR);
                $this->scheduleReconnect($flightId);
            }
        );
    }
    
    /**
     * New Method: Reconnection အောင်မြင်သောအခါ နောက်ဆုံး Data ကို Status VALID ဖြင့် ပို့သည်
     */
    private function sendLastDataOnReconnect(int $flightId): void
    {
        if (!isset($this->flightsState[$flightId]) || empty($this->flightsState[$flightId]['lastData'])) {
            return;
        }

        $lastData = $this->flightsState[$flightId]['lastData'];
        
        // Data ကို VALID Status နှင့် Error ရှင်းလင်းပြီး ပြန်ပို့သည်
        $lastData['status'] = self::STATUS_VALID; 
        $lastData['errors'] = []; 
        $lastData['timestamp'] = now()->toIso8601String();
        
        if (isset($this->flightsState[$flightId]['onData'])) {
            $onData = $this->flightsState[$flightId]['onData'];
            $onData($flightId, $lastData);
        }
    }


    private function handleIncomingData(int $flightId, string $data, callable $onData): void
    {
        if (!isset($this->flightsState[$flightId])) {
            return;
        }
        
        $parser = $this->flightsState[$flightId]['parser'];
        
        try {
            $packets = $parser->processData($data);
            
            foreach ($packets as $packet) {
                $this->processPacket($flightId, $packet, $onData);
            }
        } catch (\Exception $e) {
            Log::error("Error processing packet for flight {$flightId}: " . $e->getMessage());
            $this->setStatus($flightId, self::STATUS_ERROR);
        }
    }

    private function processPacket(int $flightId, array $packet, callable $onData): void
    {
        if (!isset($this->flightsState[$flightId])) {
            return;
        }

        $isCorrupted = false;
        $errors = [];
        
        if (!$this->crcValidator->validate($packet)) {
            $this->setStatus($flightId, self::STATUS_CORRUPTED);
            $isCorrupted = true;
            $errors[] = 'CRC Mismatch';
        }

        $parsed = null;
        try {
            $parser = $this->flightsState[$flightId]['parser'];
            $parsed = $parser->parsePacket($packet);
        } catch (\Exception $e) {
            Log::warning("Failed to parse packet for flight {$flightId}: " . $e->getMessage());
            $this->setStatus($flightId, self::STATUS_CORRUPTED);
            return;
        }

        $validation = $this->dataValidator->validate($parsed);
        
        if (!$validation['valid']) {
            $this->setStatus($flightId, self::STATUS_CORRUPTED);
            $isCorrupted = true;
            $errors = array_merge($errors, $validation['errors']);
        }

        $finalStatus = $isCorrupted ? self::STATUS_CORRUPTED : self::STATUS_VALID;
        
        if (!$isCorrupted) {
            $this->setStatus($flightId, self::STATUS_VALID);
        }

        $dataToSend = $validation['valid'] ? $validation['data'] : $this->extractRawData($parsed);
        
        $telemetryData = [
            'flightNumber' => $parsed['flightNumber'],
            'packetNumber' => $parsed['packetNumber'],
            'status' => $finalStatus,
            'data' => $dataToSend,
            'errors' => $errors,
            'timestamp' => now()->toIso8601String(),
        ];
        
        // lastData ကို flightsState ထဲတွင် သိမ်းသည်
        $this->flightsState[$flightId]['lastData'] = $telemetryData;
        
        $onData($flightId, $telemetryData);
    }

    private function extractRawData(array $parsed): array
    {
        return [
            'altitude' => round($parsed['altitude'] ?? 0, 2),
            'speed' => round($parsed['speed'] ?? 0, 2),
            'acceleration' => round($parsed['acceleration'] ?? 0, 2),
            'thrust' => round($parsed['thrust'] ?? 0, 2),
            'temperature' => round($parsed['temperature'] ?? 0, 2),
        ];
    }

    private function handleDisconnection(int $flightId): void
    {
        $this->setStatus($flightId, self::STATUS_CLOSED);
        
        $state = $this->flightsState[$flightId] ?? null;
        if ($state) {
            $this->flightsState[$flightId]['stream'] = null;
            $this->flightsState[$flightId]['parser'] = null;
            $this->scheduleReconnect($flightId);
        }
    }

    private function scheduleReconnect(int $flightId): void
    {
        if (!isset($this->flightsState[$flightId])) {
            return;
        }

        $state = $this->flightsState[$flightId];
        
        if (isset($state['timer'])) {
            $this->loop->cancelTimer($state['timer']);
        }
        
        $delay = $state['reconnectDelay'];
        $maxDelay = config('telemetry.reconnect.max_delay', 60);
        $multiplier = config('telemetry.reconnect.backoff_multiplier', 2);
        
        $nextDelay = min($delay * $multiplier, $maxDelay);
        $this->flightsState[$flightId]['reconnectDelay'] = $nextDelay;
        
        $this->flightsState[$flightId]['timer'] = $this->loop->addTimer($delay, function () use ($flightId) {
            $this->flightsState[$flightId]['timer'] = null;
            $this->flightsState[$flightId]['lastReconnectAttempt'] = time();
            $this->attemptConnection($flightId);
        });
    }

    private function getReconnectDelay(int $flightId): int
    {
        return $this->flightsState[$flightId]['reconnectDelay'] ?? config('telemetry.reconnect.initial_delay', 1);
    }

    public function disconnect(int $flightId): void
    {
        if (!isset($this->flightsState[$flightId])) {
            return;
        }
        
        $state = $this->flightsState[$flightId];

        if (isset($state['timer'])) {
            $this->loop->cancelTimer($state['timer']);
        }
        
        if (isset($state['stream']) && $state['stream'] instanceof ReadableStreamInterface) {
            $state['stream']->close();
        }
        
        unset($this->flightsState[$flightId]);
    }

    public function getStatus(int $flightId): string
    {
        return $this->flightsState[$flightId]['status'] ?? self::STATUS_WAITING;
    }

    private function setStatus(int $flightId, string $status): void
    {
        if (!isset($this->flightsState[$flightId])) {
            $this->flightsState[$flightId] = [
                'status' => self::STATUS_WAITING,
                'lastData' => [],
            ];
        }

        $oldStatus = $this->flightsState[$flightId]['status'];
        
        if ($oldStatus === $status) {
            return;
        }
        
        $this->flightsState[$flightId]['status'] = $status;
        
        if ($status === self::STATUS_CLOSED) {
            if (isset($this->flightsState[$flightId]['onData'])) {
                $closedDataPayload = [
                    'flightNumber' => $this->flightsState[$flightId]['lastData']['flightNumber'] ?? '',
                    'packetNumber' => 0,
                    'status' => self::STATUS_CLOSED,
                    'data' => [],
                    'errors' => ['Connection Closed'],
                    'timestamp' => now()->toIso8601String(),
                ];
                
                $onData = $this->flightsState[$flightId]['onData'];
                $onData($flightId, $closedDataPayload); 
            }
        }
        
        if (isset($this->flightsState[$flightId]['onStatusChange'])) {
            $callback = $this->flightsState[$flightId]['onStatusChange'];
            $callback($flightId, $status);
        }
    }

    public function disconnectAll(): void
    {
        foreach (array_keys($this->flightsState) as $flightId) {
            $this->disconnect($flightId);
        }
    }

    public function isConnected(int $flightId): bool
    {
        return isset($this->flightsState[$flightId]) && 
               isset($this->flightsState[$flightId]['stream']);
    }

}