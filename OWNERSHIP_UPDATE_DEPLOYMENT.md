# UNIRE RMS Ownership Update — Deployment Guide

## Confirmed ownership rules

- One TL reports to one Manager (`tl_master.manager_id`).
- One TL can be assigned multiple Processes.
- One Process can be assigned to multiple TLs, including TLs reporting to different Managers.
- Employee rows keep their own `manager_id`, `tl_name`, `process_name`, and `process_code`.
- Direct-to-Manager employees are allowed with a blank TL.
- A TL is not automatically counted as a member of the operational Processes assigned to that TL. The TL's own employee/resource row is counted in the Process stored on that row (for example, the separate Process K).
- Manager + Process counts are based on distinct employee IDs, so multiple TL mappings cannot multiply counts.

## Files changed

- `masters.php`: assign the same Process to multiple TLs; remove one exact TL + Process link without disturbing other TL links; retain one Manager per TL.
- `employee_form.php`: TL is optional for direct reports; when a TL is selected, only that TL's mapped Processes are selectable and the mapping must already exist.
- `employees.php`: Manager/Training Manager employee views are scoped to their own team; filters follow that scope.
- `index.php`: Manager + Process dashboard rows are aggregated once per Manager + Process, with distinct employee counts and the assigned TL names listed together.
- `process_management.php`: distinct resource counts.
- `resource_request.php`: Manager process choices include mapped TL processes and processes already used by direct reports.
- `reports.php`: Manager report filters are scoped to their own team.
- `api_employees.php`: Manager API requests cannot read another Manager's employee list.
- `resource_audit.php`: read-only ownership and count audit.
- `includes/sidebar.php`: Resource Data Audit navigation.
- `bulk_upload.php`: clarified TL + Process pair mapping behavior; existing bulk import logic already reuses/creates the exact pair.
- `database/schema.sql`: fresh-install schema updated for the many-to-many TL/Process mapping and `can_final_approve`.
- `database/migration_ownership_model.sql`: existing database migration.
- `database/verification_ownership_model.sql`: read-only verification queries.

## Deployment order (WAMP)

1. Back up the complete project folder and export the current MySQL database from phpMyAdmin.
2. In phpMyAdmin, select the current RMS database and run `database/migration_ownership_model.sql` from the ZIP. Run it before deploying the updated PHP pages. It checks whether `can_final_approve` and the relevant indexes already exist. It does not update or delete employee records or TL/Process mapping rows.
3. Extract this ZIP over the existing `C:\wamp64\www\Unire_RMS` folder.
4. **Do not overwrite or delete your existing `config/config.php`.** This package intentionally omits that local configuration file.
5. Run `database/verification_ownership_model.sql` and review the results.
6. Restart WAMP, then open the RMS in a fresh browser tab and press Ctrl+F5.
7. Open `http://localhost/Unire_RMS/resource_audit.php` and review any employee/master conflicts.

## Process K requirement

The current data model stores TL master rows in `tl_master`, but resource counts are based on `employees` rows. Therefore, to count TL1 and TL2 once under Process K, each TL must also have exactly one employee/resource record with:
- that TL's own employee name,
- the Manager they report to,
- Process K's correct name/code.

Their operational team members remain assigned to their operational Processes (A/B/C/D etc.) with the relevant TL name. Do not copy those team members into Process K. This update does not automatically create or move employee records.

## Expected example

- Manager XX: Process K = TL1 + TL2 (two TL resource employee records); Process A/B/C/D = their respective employees.
- Manager YY: Process K = TL3 (one TL resource employee record); Process E/F = their respective employees.

The Dashboard counts each employee ID once under its own Manager + Process. If Process K does not show 2 / 1, first verify the TL resource employee rows in `employees` and their Manager + Process values.

## Validation performed

- PHP syntax check (`php -l`) passed for every PHP file in the package.
- Static review of ownership queries and form validation completed.
- No connection to your local WAMP database was available in this session, so SQL migration execution, actual record reconciliation, browser UI testing, and end-to-end workflow testing remain to be performed on your backup/staging copy.


## December 2026 workflow migration

Before deploying the December 2 workflow corrections, back up the live project and database. Run `database/migration_exit_bench_notifications.sql` once in the existing `unire_rms` database. It conditionally adds `employees.rehire_allowed` and `manager_bench_targets.bench_percentage`, and creates the HR process-change notification / acknowledgement tables if missing.

Then upload the changed PHP files and the migration file. Preserve the existing `config/config.php`; the updated ZIP intentionally excludes it to avoid distributing database credentials. Do not import `database/schema.sql` over an existing database; that file is for fresh schema creation only.
