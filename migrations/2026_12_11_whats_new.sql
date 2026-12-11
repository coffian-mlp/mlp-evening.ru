-- Validate the verified historical declaration and actual rows before persistent DDL.
-- The same connection may be reused after a preflight failure.
DROP TEMPORARY TABLE IF EXISTS whats_new_preflight;
CREATE TEMPORARY TABLE whats_new_preflight (
    valid_definition TINYINT NOT NULL,
    valid_rows TINYINT NOT NULL,
    free_prefix TINYINT NOT NULL,
    CONSTRAINT whats_new_expected_enum CHECK (valid_definition = 1),
    CONSTRAINT whats_new_valid_handlers CHECK (valid_rows = 1),
    CONSTRAINT whats_new_prefix_available CHECK (free_prefix = 1)
);
SET @whats_new_previous = 'enum(''text'',''schedule'',''poll'',''todo'',''image'',''image_chat'',''memory_add'',''memory_show'',''memory_forget'',''reminder'',''recap'',''oc_set'',''ban'',''mute'',''unban'',''playlist'',''attendance'')';
SET @whats_new_extended = CONCAT(LEFT(@whats_new_previous, LENGTH(@whats_new_previous)-1), ',''whats_new'')');
SET @whats_new_current = (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bot_commands' AND COLUMN_NAME='handler_type'
      AND IS_NULLABLE='NO' AND COLUMN_DEFAULT='text' AND COLLATION_NAME='utf8mb4_unicode_ci'
      AND COLUMN_COMMENT='' AND EXTRA='');
INSERT INTO whats_new_preflight
SELECT COALESCE(BINARY @whats_new_current IN (@whats_new_previous, @whats_new_extended), 0),
       NOT EXISTS (SELECT 1 FROM bot_commands WHERE handler_type+0=0),
       NOT EXISTS (SELECT 1 FROM bot_commands WHERE command_prefix='/чтонового' AND handler_type<>'whats_new');
DROP TEMPORARY TABLE whats_new_preflight;

SET @whats_new_ddl = IF(@whats_new_current=@whats_new_extended, 'SELECT 1',
    CONCAT('ALTER TABLE bot_commands MODIFY handler_type ', @whats_new_extended,
           ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''text'''));
PREPARE whats_new_statement FROM @whats_new_ddl;
EXECUTE whats_new_statement;
DEALLOCATE PREPARE whats_new_statement;

CREATE TABLE IF NOT EXISTS whats_new_entries (
    id INT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    audience ENUM('viewer','admin') NOT NULL,
    draft_key VARCHAR(100) CHARACTER SET ascii COLLATE ascii_bin NULL,
    title VARCHAR(200) NOT NULL,
    list_line VARCHAR(255) NOT NULL DEFAULT '',
    body MEDIUMTEXT NOT NULL,
    aliases JSON NOT NULL,
    ticket VARCHAR(80) NULL,
    released_at DATETIME NULL,
    is_published TINYINT(1) NOT NULL DEFAULT 0,
    revision INT UNSIGNED NOT NULL DEFAULT 1,
    announced_at DATETIME NULL,
    announcement_state ENUM('none','queued','sent','failed') NOT NULL DEFAULT 'none',
    announcement_error VARCHAR(500) NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    UNIQUE KEY supplied_draft (draft_key),
    KEY published_release (audience,is_published,released_at,id),
    CONSTRAINT whats_new_viewer_publication CHECK (is_published IN (0,1) AND (is_published=0 OR (audience='viewer' AND released_at IS NOT NULL)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A renamed or edited registration is still owned by the administrator.
INSERT INTO bot_commands(command_prefix,description,handler_type,system_prompt,is_active)
SELECT '/чтонового','Список новых функций и справки для зрителей','whats_new','',0
WHERE NOT EXISTS (SELECT 1 FROM bot_commands WHERE handler_type='whats_new');
