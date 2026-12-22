-- Manual campaigns have no stream number. Keep the unique index for weekly events.
SET @manual_number_ddl=IF(
    (SELECT IS_NULLABLE FROM information_schema.columns WHERE table_schema=DATABASE()
        AND table_name='telegram_announcement_campaigns' AND column_name='stream_number')='YES',
    'SELECT 1',
    'ALTER TABLE telegram_announcement_campaigns MODIFY COLUMN stream_number INT UNSIGNED NULL'
);
PREPARE manual_number_stmt FROM @manual_number_ddl;
EXECUTE manual_number_stmt;
DEALLOCATE PREPARE manual_number_stmt;
