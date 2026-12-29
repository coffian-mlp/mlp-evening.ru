-- Validate the verified historical declaration and actual rows before persistent DDL.
-- The same connection may be reused after a preflight failure.
DROP TEMPORARY TABLE IF EXISTS snowball_preflight;
CREATE TEMPORARY TABLE snowball_preflight (
    valid_definition TINYINT NOT NULL,
    valid_rows TINYINT NOT NULL,
    free_prefix TINYINT NOT NULL,
    CONSTRAINT snowball_expected_enum CHECK (valid_definition = 1),
    CONSTRAINT snowball_valid_handlers CHECK (valid_rows = 1),
    CONSTRAINT snowball_prefix_available CHECK (free_prefix = 1)
);
SET @snowball_previous = 'enum(''text'',''schedule'',''poll'',''todo'',''image'',''image_chat'',''memory_add'',''memory_show'',''memory_forget'',''reminder'',''recap'',''oc_set'',''ban'',''mute'',''unban'',''playlist'',''attendance'',''whats_new'')';
SET @snowball_extended = CONCAT(LEFT(@snowball_previous, LENGTH(@snowball_previous)-1), ',''snowball'')');
SET @snowball_current = (SELECT COLUMN_TYPE FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='bot_commands' AND COLUMN_NAME='handler_type'
      AND IS_NULLABLE='NO' AND COLUMN_DEFAULT='text' AND COLLATION_NAME='utf8mb4_unicode_ci'
      AND COLUMN_COMMENT='' AND EXTRA='');
INSERT INTO snowball_preflight
SELECT COALESCE(BINARY @snowball_current IN (@snowball_previous, @snowball_extended), 0),
       NOT EXISTS (SELECT 1 FROM bot_commands WHERE handler_type+0=0),
       NOT EXISTS (SELECT 1 FROM bot_commands WHERE TRIM(LEADING '/' FROM TRIM(command_prefix))='снежок' AND handler_type<>'snowball');
DROP TEMPORARY TABLE snowball_preflight;

SET @snowball_ddl = IF(@snowball_current=@snowball_extended, 'SELECT 1',
    CONCAT('ALTER TABLE bot_commands MODIFY handler_type ', @snowball_extended,
           ' CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT ''text'''));
PREPARE snowball_statement FROM @snowball_ddl;
EXECUTE snowball_statement;
DEALLOCATE PREPARE snowball_statement;

-- Preserve a renamed, disabled or otherwise edited registration.
INSERT INTO bot_commands(command_prefix,description,handler_type,system_prompt,is_active)
SELECT '/снежок','Бросить снежок в @участника, без имени — в себя','snowball',
       'Начни с обращения к получателю через @, не склоняй имя. Коротко и добродушно пошути о своём броске снежка, используя заданную зимнюю деталь.',1
WHERE NOT EXISTS (SELECT 1 FROM bot_commands WHERE handler_type='snowball');
