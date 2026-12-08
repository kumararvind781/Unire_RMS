# UNIRE RMS project review and corrections

## Corrected files
- `includes/functions.php`: Training Manager sidebar now includes `My / Incoming Requests`.
- `resource_request.php`: Training Manager is allowed to open and submit New Team Member Requests.
- `requests.php`: Training Manager can access the page, see their own submitted resource requests and their own/assigned Employee Movement requests. Resource request visibility is restricted to requests submitted by that Training Manager.
- `movement.php`: A Training Manager cannot approve their own movement request; when they are the selected first-stage reviewer for their own request, it routes directly to Final Approval.
- `database/schema.sql`: Rebuilt as a schema-only file from the latest supplied SQL dump. It includes the `training_manager` role, nullable `movement_requests.employee_id`, `source_tl_id`, and its existing index.

## Database finding
The latest supplied `unire_rms(3).sql` already contains:
- `movement_requests.employee_id` as nullable
- `movement_requests.source_tl_id`
- index `idx_mr_source_tl_stage`

Therefore, do not run `ADD COLUMN source_tl_id` or `ADD KEY idx_mr_source_tl_stage` again on that database.

## Deployment
1. Back up the live project and database.
2. Upload/merge the corrected project files, preserving the existing `config/config.php`.
3. Do not overwrite `config/config.php` with `config.example.php`.
4. No database migration is required for the schema shown in the supplied latest SQL dump.
5. Test with Manager, Training Manager, Admin and Final Approver accounts.

## Validation limits
- All PHP files passed `php -l`.
- This was a static code/schema review. Live DB integration, browser UI behavior, email delivery and end-to-end approval testing were not run.


## December 2, 2026 review and fixes

- Both newly uploaded ZIPs were byte-for-byte identical.
- Training Manager employee status now supports Training / Resigned. A resignation is handed to HR; Training Manager cannot edit an employee after resignation is submitted.
- Training Manager Replacement / Bench movements can select an operational destination Manager, TL and Process. The destination Manager is the first-stage reviewer, followed by Final Approval.
- HR process-change acknowledgement no longer fails due to a missing employee_id field. Notifications remain created only after an approved movement actually changes process; rejected requests do not create notifications.
- Bench targets use a saved percentage and a dynamically calculated rounded count from active Billable employees only. Dashboard target counts recalculate from current Billable headcount.
- Dashboard and Process Management active-count filters now consistently exclude all exit statuses and account-status Left.
- `database/schema.sql` regenerated as schema-only from the supplied Nov 30, 2026 SQL dump, with `employees.rehire_allowed`, `manager_bench_targets.bench_percentage`, and HR notification tables.
- Existing databases must run `database/migration_exit_bench_notifications.sql` once after backup.

Validation: all PHP files pass `php -l`. This remains a static review; no live MySQL database connection or browser/end-to-end role testing was available in this run.
