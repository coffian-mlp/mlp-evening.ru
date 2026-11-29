-- MLP-482: freeze the requested response cap on each receipt; legacy receipts retain 256.
SET @mlp482_cap_sql = IF(
    (SELECT COUNT(*) FROM information_schema.COLUMNS
     WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='llm_memory_verifier_attempts' AND COLUMN_NAME='output_cap') = 0,
    'ALTER TABLE llm_memory_verifier_attempts ADD COLUMN output_cap SMALLINT UNSIGNED NOT NULL DEFAULT 256 AFTER output_rate',
    'SELECT 1'
);
PREPARE mlp482_cap_stmt FROM @mlp482_cap_sql;
EXECUTE mlp482_cap_stmt;
DEALLOCATE PREPARE mlp482_cap_stmt;
