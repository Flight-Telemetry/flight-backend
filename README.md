# Flight Telemetry System - Backend

## 1. Setup Instructions (How to Run Locally)

### Option A: Using Docker
   - git clone <repository-url>
   - cd projectFolder
   - cp .env.example .env
   - docker compose up -d --build

   * Access End Points:
      - API: http://localhost:8001
      - WebSocket: ws://localhost:8080
      - API Endpoint: http://localhost:8001/api/flights

   * Services
      - API: Laravel REST API (port 8001)
      - Reverb: WebSocket server (port 8080)
      - Telemetry: Real-time telemetry processor
      - Redis: Cache (port 6380)

### Option B: Without Docker
   You need PHP 8.4, Composer 2.0, Redis, and other dependencies installed locally.

   - git clone <repository-url>
   - cd projectFolder
   - cp .env.example .env
   - composer install
   - php artisan key:generate
   - php artisan reverb:install

   Then run each service in a separate terminal:

   - php artisan serve             **Terminal 1 - API Server**
   - php artisan reverb:start      **Terminal 2 - Reverb WebSocket Server**
   - php artisan telemetry:process **Terminal 3 - Telemetry Processor**

   * Services
      - API: Laravel REST API (port 8001)
      - Reverb: WebSocket server (port 8080)
      - Telemetry: Real-time telemetry processor
      - Redis: Cache (port 6380)

   * Access
      - API: http://localhost:8001
      - WebSocket: ws://localhost:8080
      - API Endpoint: http://localhost:8001/api/flights


## 2. Architecture Overview

   The system follows an event-driven architecture with three main components:
   ( You can check more detail in **ARCHITECTURE_DETAIL.md** file. )

   * REST API Service
      - Proxies flight list from external API (https://fts.onenex.dev:4000/flights)
      - Provides /api/flights endpoint for frontend
      - Built with Laravel framework

   * Telemetry Processing Service
      - Long-running Laravel Artisan command (telemetry:process)
      - Connects to TCP telemetry servers for each flight
      - Processes binary packets with CRC validation and data range checks
      - Broadcasts telemetry data via WebSocket using Laravel Reverb
      - Implements auto-restart on crash or memory limit exceeded
      - Auto-reconnects with exponential backoff on connection failures

   * WebSocket Server (Reverb)
      - Laravel Reverb for real-time communication
      - Broadcasts telemetry events to connected frontend clients
      - One channel per flight: telemetry.flight.{flightId}

   * Data Flow (You can check more detial in **ARCHITECTURE_DETAIL.md** file.)
      - External API → TelemetryProcessor → TcpClientManager → TCP Server
      - TCP Server → Binary Packet → Validation & Parsing → TelemetryReceived Event
      - TelemetryReceived Event → Laravel Reverb → WebSocket → Frontend(React.js)

   * Key Components
      - TelemetryProcessor: Orchestrates flight connections and data processing
      - TcpClientManager: Manages TCP connections, packet processing, and reconnection logic
      - PacketParser: Handles binary packet parsing with buffer management and re-synchronization
      - CrcValidator: Validates CRC-16/CCITT-FALSE checksums
      - DataValidator: Validates telemetry data ranges (altitude, speed, acceleration, thrust, temperature)
      - MemoryMonitor: Monitors memory usage and triggers restart if limit exceeded

## 3. Technology Choices and Why

   * Backend Framework: Laravel
      - Why: Robust framework with built-in features (artisan commands, event broadcasting, dependency injection)
      - Benefits: Rapid development, excellent documentation, strong ecosystem

   * WebSocket: Laravel Reverb
      - Why: Native Laravel solution, no external dependencies (Pusher), easy integration
      - Benefits: Seamless integration with Laravel events, built-in authentication support

   * TCP Client: ReactPHP (Event-driven architecture)
      - Why: Non-blocking I/O allows handling multiple flight connections simultaneously
      - Benefits: Event-driven architecture, efficient resource usage, handles concurrent connections

   * Redis
      - Why: Required by Laravel Reverb for scaling and pub/sub functionality
      - Benefits: Fast in-memory storage, supports horizontal scaling

## 4. Assumptions

   * External API
      - The external flight API (https://fts.onenex.dev:4000/flights) is accessible and returns valid JSON format
      - API response structure remains consistent with expected format

   * TCP Telemetry Servers
      - Servers may send corrupted packets (invalid CRC, out-of-range values, malformed sizes)
      - Connections may close unexpectedly or experience downtime
      - Servers will eventually recover from temporary failures

   * System Configuration
      - Default memory limit is set to 50MB (configurable via TELEMETRY_MEMORY_LIMIT environment variable)
      - Exponential backoff reconnection strategy (1s → 60s max) is sufficient for connection recovery

   * Data Protocol
      - Binary packets follow the specified protocol: 36 bytes, big-endian byte order, CRC-16/CCITT-FALSE checksum
      - Packet format remains consistent with the documented structure

   * Frontend Integration
      - Frontend will connect to WebSocket server and handle connection states gracefully
      - Frontend can handle WAITING, VALID, CORRUPTED, ERROR, and CLOSED status states

   * Network Environment
      - Network interruptions are temporary and will recover
      - TCP connections can be established and maintained reliably

## 5. Known Limitations

   * Process Architecture
      - Telemetry processor runs as a single process - brief downtime occurs during auto-restart if it crashes
      - Not designed for horizontal scaling - multiple instances would create duplicate TCP connections

   * Monitoring & Performance
      - Memory check runs every 5 seconds - very rapid memory leaks might not be caught immediately
      - Flight list refresh interval is 60 seconds - new flights added to external API may take up to 60 seconds to appear

   * Data Management
      - No data persistence - telemetry data is not stored in database, only real-time streaming to frontend
      - Historical data is not available - only current/live telemetry data is accessible

   * Connection Handling
      - Maximum reconnection delay is 60 seconds - very unstable connections may take time to recover
      - Packet buffer size is fixed - extremely fragmented packets might cause issues (though unlikely with 36-byte packets)

   * Security
      - No authentication implemented - WebSocket channels are public, no authorization checks
      - No rate limiting - unlimited connections and data requests are allowed
