<?php
namespace LLM;

/** Snapshot of fragments actually present in the final provider context, never a retrieval list. */
final readonly class MemoryEvidenceBundle
{
    public function __construct(public array $fragments, public string $completeness, public string $absenceReason, private string $contextHash) {}

    public function matches(array $context): bool
    {
        return hash_equals($this->contextHash, hash('sha256', serialize($context)));
    }

    /** Bindings originate at render time. Prefix truncation drops any incomplete rendered fragment. */
    public static function fromContext(array $context, array $results): self
    {
        $fragments = []; $partial = false; $seen = [];
        foreach ($results as $result) foreach ($result->bindings as $binding) {
            $original = $binding['container'];
            foreach ($context as $index => $message) {
                $content = $message['content'] ?? null;
                if (($message['role'] ?? '') !== $binding['role'] || !is_string($content) || $content === '') continue;
                if (isset($binding['message_id']) && (int)($message['chat_message_id']??0) !== $binding['message_id']) continue;
                if ($content !== $original && !str_starts_with($original, $content)) continue;
                $rendered = $binding['rendered'];
                $offset = mb_strpos($original, $rendered);
                if ($offset === false || $offset + mb_strlen($rendered) > mb_strlen($content)) { $partial = true; continue; }
                $fragment = $binding['fragment'];
                $fragment['context_index'] = $index;
                $fragment['context_start'] = $offset;
                $fragment['context_end'] = $fragment['context_start'] + mb_strlen($rendered);
                $fragment['rendered'] = $rendered;
                if (empty($fragment['signature']) || empty($fragment['utc']) || !($fragment['independent'] ?? false) || ($fragment['excerpt'] ?? false)) $partial = true;
                $key = implode(':', [$index,$fragment['context_start'],$fragment['context_end'],$fragment['type']??'', $fragment['id']??0,$fragment['signature']??'']);
                if (!isset($seen[$key])) $fragments[] = $fragment;
                $seen[$key] = true;
            }
        }
        $legacy = $fragments && !array_filter($fragments, static fn($f) => ($f['type'] ?? '') !== 'memory');
        $complete = $partial ? ($legacy ? 'legacy_only' : 'partial') : ($fragments ? 'complete' : 'none');
        return new self($fragments, $complete, $partial ? 'partial_evidence' : ($fragments ? '' : 'no_used_sources'), hash('sha256', serialize($context)));
    }

    /** Fixed schema, bounded IDs and versions only. Only source version signatures may be serialized; never serialize fragment text. */
    public function sourceMetadata(): array
    {
        $out = [];
        foreach ($this->fragments as $fragment) {
            $type = $fragment['type'] ?? '';
            if (!in_array($type, ['chat','memory','summary','return'], true)) continue;
            $id = (int)($fragment['id'] ?? 0);
            if ($id < 1) continue;
            $revision = max(0, (int)($fragment['revision'] ?? 0));
            $signature = $fragment['signature'] ?? '';
            $key = $type . ':' . $id . ':' . $revision . ':' . $signature;
            if (isset($out[$key])) continue;
            $out[$key] = ['type'=>$type,'id'=>$id,'revision'=>$revision,
                'signature'=>is_string($signature) && preg_match('/^[a-f0-9]{64}$/D', $signature) ? $signature : ''];
            if (count($out) >= 24) break;
        }
        return array_values($out);
    }
}
