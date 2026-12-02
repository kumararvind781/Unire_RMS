-- Run after exporting/backing up the employees table.
-- Converts legacy status values to the current employee-status model.
-- billing_type is intentionally not modified.

ALTER TABLE employees
  MODIFY COLUMN status ENUM(
    'Billable', 'Working', 'Bench', 'Pool', 'Training',
    'New Joining', 'Rejoin', 'Resigned', 'About to Leave',
    'Absconding', 'Long Leave', 'Left'
  ) NOT NULL DEFAULT 'Working';

UPDATE employees
SET status = CASE
  WHEN status IN ('Billable', '') THEN 'Working'
  WHEN status = 'Pool' THEN 'Training'
  ELSE status
END;

ALTER TABLE employees
  MODIFY COLUMN status ENUM(
    'Working', 'Bench', 'Training', 'New Joining', 'Rejoin',
    'Resigned', 'About to Leave', 'Absconding', 'Long Leave', 'Left'
  ) NOT NULL DEFAULT 'Working';
