-- UNIRE RMS ownership model migration
-- 1) Keep one Manager per TL (tl_master.manager_id).
-- 2) Allow each TL to handle multiple Processes.
-- 3) Allow each Process to be assigned to multiple TLs (including across Managers).
-- 4) Preserve all employee records and existing TL-Process mapping rows.
--
-- BACK UP THE DATABASE BEFORE RUNNING.
-- This migration is safe to re-run for the two schema changes below.
-- Before running, inspect duplicate TL+Process pairs using the query at the end.

-- Add the Final Approver flag if the current database does not already have it.
SET @has_final_approve := (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'users'
      AND COLUMN_NAME = 'can_final_approve'
);
SET @sql := IF(@has_final_approve = 0,
    'ALTER TABLE users ADD COLUMN can_final_approve TINYINT(1) NOT NULL DEFAULT 0 AFTER manager_id',
    'SELECT ''users.can_final_approve already exists'' AS migration_note'
);
PREPARE rms_stmt FROM @sql;
EXECUTE rms_stmt;
DEALLOCATE PREPARE rms_stmt;

-- Remove the old one-Process-to-one-TL unique index if it exists.
SET @has_old_process_unique := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'tl_process_mapping'
      AND INDEX_NAME = 'uq_tl_process_mapping_process'
);
SET @sql := IF(@has_old_process_unique > 0,
    'ALTER TABLE tl_process_mapping DROP INDEX uq_tl_process_mapping_process',
    'SELECT ''old process-only unique index not present'' AS migration_note'
);
PREPARE rms_stmt FROM @sql;
EXECUTE rms_stmt;
DEALLOCATE PREPARE rms_stmt;

-- Add uniqueness to the TL + Process pair, not to Process alone.
SET @has_pair_unique := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'tl_process_mapping'
      AND INDEX_NAME = 'uq_tl_process_mapping_tl_process'
);
SET @sql := IF(@has_pair_unique = 0,
    'ALTER TABLE tl_process_mapping ADD UNIQUE KEY uq_tl_process_mapping_tl_process (tl_id, process_id)',
    'SELECT ''TL+Process unique index already exists'' AS migration_note'
);
PREPARE rms_stmt FROM @sql;
EXECUTE rms_stmt;
DEALLOCATE PREPARE rms_stmt;

-- Add an index for reverse lookup by Process if missing.
SET @has_process_lookup := (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'tl_process_mapping'
      AND INDEX_NAME = 'idx_tl_process_mapping_process'
);
SET @sql := IF(@has_process_lookup = 0,
    'ALTER TABLE tl_process_mapping ADD KEY idx_tl_process_mapping_process (process_id)',
    'SELECT ''process lookup index already exists'' AS migration_note'
);
PREPARE rms_stmt FROM @sql;
EXECUTE rms_stmt;
DEALLOCATE PREPARE rms_stmt;

-- Verification: this query should return zero rows.
SELECT tl_id, process_id, COUNT(*) AS duplicate_count
FROM tl_process_mapping
GROUP BY tl_id, process_id
HAVING COUNT(*) > 1;

-- Review all Manager -> TL -> Process relationships.
SELECT u.name AS manager_name, t.tl_name, p.process_name, p.process_code
FROM tl_process_mapping m
JOIN tl_master t ON t.id=m.tl_id
LEFT JOIN users u ON u.id=t.manager_id
JOIN process_master p ON p.id=m.process_id
ORDER BY u.name, t.tl_name, p.process_name;
