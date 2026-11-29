-- MLP-481: install schema before observer code; rollback uses mode off, never DROP.
CREATE TABLE IF NOT EXISTS llm_memory_verification_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    turn_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    policy_version VARCHAR(40) CHARACTER SET ascii NOT NULL,
    mode VARCHAR(12) CHARACTER SET ascii NOT NULL,
    reason VARCHAR(40) CHARACTER SET ascii NOT NULL,
    path VARCHAR(24) CHARACTER SET ascii NOT NULL,
    job_ids JSON NOT NULL,
    source_message_ids JSON NOT NULL,
    source_refs JSON NOT NULL,
    completeness VARCHAR(16) CHARACTER SET ascii NOT NULL,
    rules_ms INT UNSIGNED NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (id),
    UNIQUE KEY memory_verification_turn (turn_id),
    KEY memory_verification_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
