<?php

namespace App\Console\Commands;

use App\Services\TelemetryProcessor;
use App\Services\MemoryMonitor;
use App\Services\TcpClientManager;
use App\Services\CrcValidator;
use App\Services\PacketParser;
use App\Services\DataValidator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use React\EventLoop\Loop;

class ProcessTelemetryCommand extends Command
{
    protected $signature = 'telemetry:process';

    protected $description = 'Process flight telemetry data (long-running command)';

    private ?TelemetryProcessor $processor = null;
    private bool $shouldStop = false;
    private int $restartCount = 0;
    private int $maxRestarts;
    private int $restartDelay;

    public function handle(): int
    {
        $autoRestartConfig = config('telemetry.auto_restart', []);
        $this->maxRestarts = $autoRestartConfig['max_restarts'] ?? 0;
        $this->restartDelay = $autoRestartConfig['restart_delay'] ?? 5;
        $autoRestartEnabled = $autoRestartConfig['enabled'] ?? true;

        $this->info('Starting Flight Telemetry Processor...');
        $this->info('Press Ctrl+C to stop');
        
        if ($autoRestartEnabled) {
            $this->info('Auto-restart enabled: crashes and memory limit exceeded will trigger automatic restart');
            if ($this->maxRestarts > 0) {
                $this->info("Maximum restart attempts: {$this->maxRestarts}");
            } else {
                $this->info('Maximum restart attempts: unlimited');
            }
        } else {
            $this->info('Auto-restart disabled');
        }

        if (function_exists('pcntl_signal')) {
            pcntl_signal(SIGTERM, [$this, 'handleShutdownSignal']);
            pcntl_signal(SIGINT, [$this, 'handleShutdownSignal']);
            pcntl_async_signals(true);
        }

        if (!$autoRestartEnabled) {
            return $this->runProcessor();
        }

        while (!$this->shouldStop) {
            try {
                if ($this->maxRestarts > 0 && $this->restartCount >= $this->maxRestarts) {
                    $this->error("Maximum restart attempts ({$this->maxRestarts}) reached. Exiting.");
                    Log::error("Maximum restart attempts reached after {$this->restartCount} restarts");
                    return 1;
                }

                $this->processor = $this->createProcessor();

                if ($this->restartCount > 0) {
                    $this->info("Restarting telemetry processor (attempt {$this->restartCount})...");
                }

                $this->processor->start();

                if (!$this->shouldStop) {
                    $this->warn("Processor stopped unexpectedly. Restarting in {$this->restartDelay} seconds...");
                    sleep($this->restartDelay);
                    $this->restartCount++;
                }

            } catch (\RuntimeException $e) {
                if (str_contains($e->getMessage(), 'Memory limit exceeded') || 
                    str_contains($e->getMessage(), 'restart required')) {
                    $this->warn("Memory limit exceeded. Auto-restarting in {$this->restartDelay} seconds...");
                    Log::warning("Memory limit exceeded. Auto-restarting in {$this->restartDelay} seconds.", [
                        'restart_count' => $this->restartCount,
                        'memory_usage' => memory_get_usage(true),
                    ]);
                    
                    $this->cleanupAndRestart();
                    continue;
                }
                
                $this->error('Runtime error: ' . $e->getMessage());
                Log::error('Telemetry processor runtime error: ' . $e->getMessage(), [
                    'restart_count' => $this->restartCount,
                ]);
                
                $this->cleanupAndRestart();
                continue;
                
            } catch (\Exception $e) {
                $this->error('Fatal error: ' . $e->getMessage());
                Log::error('Telemetry processor fatal error: ' . $e->getMessage(), [
                    'trace' => $e->getTraceAsString(),
                    'restart_count' => $this->restartCount,
                ]);
                
                $this->cleanupAndRestart();
                continue;
            }
        }

        $this->info('Telemetry processor stopped.');
        return 0;
    }

    private function createProcessor(): TelemetryProcessor
    {
        $loop = Loop::get();
        $crcValidator = new CrcValidator();
        $packetParser = new PacketParser();
        $dataValidator = new DataValidator();
        $tcpManager = new TcpClientManager($loop, $crcValidator, $packetParser, $dataValidator);
        $memoryMonitor = new MemoryMonitor();

        return new TelemetryProcessor($loop, $tcpManager, $memoryMonitor);
    }

    private function runProcessor(): int
    {
        try {
            $this->processor = $this->createProcessor();
            $this->processor->start();

        } catch (\RuntimeException $e) {
            if (str_contains($e->getMessage(), 'Memory limit exceeded')) {
                $this->error('Memory limit exceeded. Please restart manually or use a process manager.');
                Log::error('Memory limit exceeded - manual restart required');
                return 1;
            }
            
            $this->error('Error: ' . $e->getMessage());
            Log::error('Telemetry processor error: ' . $e->getMessage());
            return 1;
            
        } catch (\Exception $e) {
            $this->error('Fatal error: ' . $e->getMessage());
            Log::error('Telemetry processor fatal error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);
            return 1;
        }

        return 0;
    }

    private function cleanupAndRestart(): void
    {
        if ($this->processor) {
            try {
                $this->processor->stop();
            } catch (\Exception $cleanupError) {
                Log::error('Error during cleanup: ' . $cleanupError->getMessage());
            }
        }
        
        gc_collect_cycles();
        
        sleep($this->restartDelay);
        $this->restartCount++;
    }

    public function handleShutdownSignal(int $signal): void
    {
        $this->info("\nReceived signal {$signal}. Stopping gracefully...");
        $this->shouldStop = true;
        
        if (isset($this->processor)) {
            $this->processor->stop();
        }
        
        exit(0);
    }
}
