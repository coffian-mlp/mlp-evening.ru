-- MLP-482: additive schema, install before verifier code. No production activation.
CREATE TABLE IF NOT EXISTS llm_memory_verifier_months (
    month DATE NOT NULL,
    limit_microrub BIGINT UNSIGNED NOT NULL,
    settled_microrub BIGINT UNSIGNED NOT NULL DEFAULT 0,
    reserved_microrub BIGINT UNSIGNED NOT NULL DEFAULT 0,
    profile_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    blocked TINYINT UNSIGNED NOT NULL DEFAULT 0,
    PRIMARY KEY (month)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS llm_memory_verifier_attempts (
    attempt_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    month DATE NOT NULL,
    purpose VARCHAR(8) CHARACTER SET ascii NOT NULL,
    model VARCHAR(120) CHARACTER SET ascii NOT NULL,
    endpoint VARCHAR(120) CHARACTER SET ascii NOT NULL,
    price_revision VARCHAR(120) CHARACTER SET ascii NOT NULL,
    profile_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    input_rate INT UNSIGNED NOT NULL,
    output_rate INT UNSIGNED NOT NULL,
    reservation_microrub BIGINT UNSIGNED NOT NULL,
    state VARCHAR(12) CHARACTER SET ascii NOT NULL,
    usage_id BIGINT UNSIGNED NULL,
    input_tokens BIGINT UNSIGNED NULL,
    output_tokens BIGINT UNSIGNED NULL,
    cost_microrub BIGINT UNSIGNED NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (attempt_id),
    UNIQUE KEY verifier_usage (usage_id),
    KEY verifier_month (month, state),
    KEY verifier_retention (updated_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE IF NOT EXISTS llm_memory_verifier_results (
    turn_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    attempt_id CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NULL,
    reason VARCHAR(40) CHARACTER SET ascii NOT NULL,
    metadata JSON NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    PRIMARY KEY (turn_id),
    KEY verifier_result_retention (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
