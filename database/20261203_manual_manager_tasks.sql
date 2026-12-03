-- Manual tasks may have no client. Existing rows, history and analytics slots stay intact.
-- Idempotent on MySQL/MariaDB: repeating this definition is allowed.
-- Requires the existing manager_tasks schema and installed lifecycle migration.
ALTER TABLE manager_tasks
    MODIFY COLUMN client_id VARCHAR(255)
    CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL;

-- Edit history stores both old and new task text; UTF-8 text can exceed TEXT's 64 KiB.
ALTER TABLE manager_task_events
    MODIFY COLUMN data_json MEDIUMTEXT NOT NULL;
