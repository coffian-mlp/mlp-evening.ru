<?php
require_once dirname(__DIR__).'/integration_helpers.php';
$probe=it_require_db();$probe->close();
require_once __DIR__.'/memory_verifier_fixture.php';
$ledger=new LLM\MemoryVerifierLedger(new LLM\MemoryVerifierDatabase());
echo $ledger->reserve(bin2hex(random_bytes(16)),'shadow',verifierProfile(),$argv[1]);
