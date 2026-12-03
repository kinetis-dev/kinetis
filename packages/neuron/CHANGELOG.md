# Changelog

Notable changes to `kinetis/neuron`, newest first.

## 1.3.7

### Changed

- `AgentStream` streams through the framework's `EventStream`: it sends `Cache-Control: no-cache` and `X-Accel-Buffering: no` with every adapter, writes a heartbeat while the provider is silent, and writes nothing after the write that found the browser gone. The run still settles with its stop reason.

## 1.3.3

### Fixed

- `NoWorkerUnsafeNeuronRule` no longer aborts PHPStan with an internal error on `new` or a static call naming a built-in class whose constructor has more than one signature, such as `new \ReflectionMethod($class, $method)`.
