<?php
namespace LLM;

/** One synchronous turn. Owned by LLMManager's explicit scope and released in finally. */
final class MemoryVerificationTurn
{
    public readonly string $id;
    public readonly float $started;
    public readonly string $startedUtc;
    public ?float $generationDeadline;
    public array $generationStages = [];
    public ?float $draftReadyAt = null;
    public ?float $verificationDeadline = null;
    public int $rulesMs = 0;
    public string $eligibilityReason = 'observation_error';
    public array $results = [];
    public ?MemoryEvidenceBundle $bundle = null;
    public function __construct(public readonly array $scope, public readonly string $mode = 'observe')
    {
        $this->id = bin2hex(random_bytes(16));
        $this->started = RequestDeadline::now();
        $this->startedUtc = gmdate('Y-m-d\TH:i:s\Z');
        $this->generationDeadline = RequestDeadline::at();
    }
    public function collectsEvidence(): bool {
        return !($this->scope['backlogged']??false) && in_array($this->scope['path']??'', ['worker','worker_mention'], true)
            && in_array($this->scope['task']??'', ['mention','reply'], true);
    }
    public function capture(array $context): void { $this->bundle = MemoryEvidenceBundle::fromContext($context, $this->results); }
}
