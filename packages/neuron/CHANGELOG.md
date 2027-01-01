# Changelog

Notable changes to `kinetis/neuron`, newest first.

## 1.6.7

### Fixed

- `BedrockProvider` refuses an answer with no content block index, a tool call with no name, or redacted reasoning that is not valid base64, with a `ProviderException` instead of a `TypeError` or corrupted bytes. `BedrockEmbeddingsProvider` refuses an embedding that is not a list of numbers.

## 1.6.6

### Changed

- `InferenceTelemetry` names providers in OpenTelemetry's `gen_ai.provider.name` vocabulary: `AzureOpenAI` reports `azure.ai.openai`, `Mistral` reports `mistral` and `Grok` reports `x_ai`.

## 1.6.0

### Added

- Durable agent runs in `Kinetis\Neuron\Durable`: `AgentRuns` starts runs from a request and executes them in queue workers through `StartAgentRun` and `ContinueAgentRun`; `SqlPersistence` and `SqlMessageStore` keep runs and conversations in MySQL or Postgres over a non-blocking link; `AllowListSerializer` decodes only Neuron's classes and the application's; `neuron:recover-runs` resumes runs whose worker died or whose wait is due, and `neuron:prune-runs` deletes settled runs. The tables come from the `create_kinetis_neuron_tables` migration stubs.
- Requires `kinetis/persistence` and `kinetis/queue`.

### Changed

- `NoWorkerUnsafeNeuronRule` points the blocking stores to `SqlPersistence` and `SqlMessageStore`, and the unrestricted serializers to `AllowListSerializer`.

## 1.3.7

### Changed

- `AgentStream` streams through the framework's `EventStream`: it writes a heartbeat while the provider is silent and writes nothing after the write that found the browser gone. The run is drained without writing, so it still settles with its stop reason.

## 1.3.3

### Fixed

- `NoWorkerUnsafeNeuronRule` no longer aborts PHPStan with an internal error on `new` or a static call naming a built-in class whose constructor has more than one signature, such as `new \ReflectionMethod($class, $method)`.
