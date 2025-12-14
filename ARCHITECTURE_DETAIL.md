# Flight Telemetry System - Flow Process Documentation


## 1. Architecture Diagram

```
┌─────────────────────────────────────────────────────────────┐
│                   ProcessTelemetryCommand                   │
│                  (Laravel Artisan Command)                  │
└────────────────────────┬────────────────────────────────────┘
                         │
                         │ creates
                         ▼
┌─────────────────────────────────────────────────────────────┐
│                   TelemetryProcessor                        │
│  ┌──────────────┐  ┌──────────────┐  ┌────────────────────┐ │
│  │Fetch Flights │  │Memory Monitor│  │EventLoop (ReactPHP)│ │ 
│  └──────────────┘  └──────────────┘  └────────────────────┘ │
└────────────────────────┬────────────────────────────────────┘
                         │
                         │ delegates to 
                         ▼
┌─────────────────────────────────────────────────────────────┐
│                   TcpClientManager                          │
│  ┌──────────────┐  ┌──────────────┐  ┌──────────────┐       │
│  │Connect/      │  │Packet        │  │Reconnection  │       │
│  │Disconnect    │  │Processing    │  │Management    │       │
│  └──────────────┘  └──────────────┘  └──────────────┘       │
└────────────────────────┬────────────────────────────────────┘
                         │
                         │ validates with
                         ▼
┌─────────────────────────────────────────────────────────────┐
│         CrcValidator │ PacketParser │ DataValidator         │
└─────────────────────────────────────────────────────────────┘
```

## 2. Complete Data Flow

```
START: TelemetryProcessor::start()
│
├─► 1. fetchAndConnectFlights()
│   │
│   ├─► HTTP GET → Flight API
│   │   └─► Returns: [{ id, telemetryPort, flightNumber }]
│   │
│   └─► For each flight:
│       └─► TcpClientManager::connect(flightId, host, port, interval)
│           │
│           ├─► initializeFlightState() → Setup $flightsState[flightId]
│           │
│           └─► attemptConnection()
│               │
│               ├─► SUCCESS ──────────────────────────────────┐
│               │   │                                         │
│               │   ├─► setStatus(VALID)                      │
│               │   ├─► sendLastDataOnReconnect()             │
│               │   ├─► Setup stream handlers                 │
│               │   ├─► Send subscription JSON                │
│               │   │                                         │
│               │   └─► Stream 'data' event ─────┐            │
│               │                                │            │
│               └─► FAILURE                      │            │
│                   └─► setStatus(ERROR)         │            │
│                       └─► scheduleReconnect()  │            │
│                                                │            │
├─► 2. Periodic Timer (5s) ──► Memory Check      │            │
│                                                │            │
├─► 3. Periodic Timer (60s) ──► Refresh Flights  │            │
│                                                │            │
└─► 4. Event Loop: loop->run() ◄─────────────────┘            │
                                                              │
┌─────────────────────────────────────────────────────────────┘
│
▼
INCOMING DATA FLOW:
│
├─► handleIncomingData(flightId, binaryData)
│   │
│   ├─► PacketParser::processData(binaryData)
│   │   └─► Returns: [packet1, packet2, ...] (36-byte arrays)
│   │
│   └─► For each packet:
│       └─► processPacket(flightId, packet)
│           │
│           ├─► CrcValidator::validate(packet)
│           │   └─► Invalid? → setStatus(CORRUPTED) + errors[]
│           │
│           ├─► PacketParser::parsePacket(packet)
│           │   └─► Returns: { flightNumber, altitude, speed, ... }
│           │
│           ├─► DataValidator::validate(parsed)
│           │   └─► Invalid? → setStatus(CORRUPTED) + errors[]
│           │
│           ├─► Build telemetryData object
│           ├─► Save to $flightsState[flightId]['lastData']
│           │
│           └─► Call onData callback
│               └─► TelemetryProcessor::handleTelemetryData()
│                   └─► broadcast(TelemetryReceived event)
│                       └─► Laravel Reverb → WebSocket → Frontend
```


## 3. Sequence Diagram

```
TelemetryProcessor          TcpClientManager          TCP Server          Frontend(React.js)
      │                            │                      │                  │
      │──start()──────────────────►│                      │                  │
      │                            │                      │                  │
      │──fetchAndConnectFlights()─►│                      │                  │
      │                            │                      │                  │
      │                            │──connect()──────────►│                  │
      │                            │                      │                  │
      │                            │──attemptConnection()─►│                 │
      │                            │                      │                  │
      │                            │◄──Stream Connected───│                  │
      │                            │                      │                  │
      │                            │──Send Subscription──►│                  │
      │                            │                      │                  │
      │                            │◄──Binary Data────────│                  │
      │                            │                      │                  │
      │                            │──processPacket()     │                  │
      │                            │                      │                  │
      │◄──onData callback──────────│                      │                  │
      │                            │                      │                  │
      │──handleTelemetryData()     │                      │                  │
      │                            │                      │                  │
      │──broadcast(event)──────────┼──────────────────────┼─────────────────►│
      │                            │                      │                  │
      │                            │                      │                  │
      │                            │◄──Stream Error───────│                  │
      │                            │                      │                  │
      │                            │──handleDisconnection()│                 │
      │                            │                      │                  │
      │                            │──scheduleReconnect() │                  │
      │                            │                      │                  │
      │                            │──[Wait delay]────────│                  │
      │                            │                      │                  │
      │                            │──attemptConnection()─►│                 │
      │                            │                      │                  │
      │                            │◄──Reconnected────────│                  │
      │                            │                      │                  │
      │◄──onData(lastData)─────────│                      │                  │
      │                            │                      │                  │
      │──broadcast(event)──────────┼──────────────────────┼─────────────────►│
```

---