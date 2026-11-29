<?php
namespace LLM;

/** Rendered context and out-of-band provenance; never attach evidence to provider messages. */
final readonly class MemoryContextResult
{
    public function __construct(public array $context, public array $bindings = []) {}
}
