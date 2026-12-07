<?php

namespace LLM;

/** Только коды исходов извлечения. Сообщения провайдера не входят в payload задания. */
final class MemoryScribeFailure extends \RuntimeException {
    public function __construct(public readonly array $reasons) {
        parent::__construct('Memory extraction failed');
    }
}
