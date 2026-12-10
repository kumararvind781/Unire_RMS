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


## December 9, 2026 — Full project audit and notification update

- Added shared active-employee and Billable / Non-Billable / Management Resource SQL rules for Dashboard, Process Management and Resource Data Audit.
- Aligned Dashboard, Process Management and Resource Data Audit active filters, including `account_status <> 'Left'`.
- Billable Maker / Checker / TL actuals now exclude Non-Billable and MR resources; MR is reported separately.
- All Employees, Reports, Dashboard Training list, Resource Data Audit and Employee Form display the effective billing classification.
- HR allocation now assigns a request to its selected Manager / Training Manager; Training Manager allocations remain Non-Billable.
- Final movement approval preserves an intentional Non-Billable Working classification, applies Non-Billable for Bench / Training / Training Manager destinations, and reclassifies a Training Manager resource moved into Operations as Billable.
- Movement submission emails the assigned first-stage reviewer. First-stage decisions notify both Managers and copy active Final Approvers. Final approve / reject notifies both Managers. Final approved movement completion notifies both Managers plus optional management CC recipients.
- Resource request decisions / allocations notify the requesting or selected Manager. New-hire and HR process-change events automatically target active HR users.
- Email Settings now supports optional additional To / CC, validates addresses before replacing saved recipients, and removes BCC because the supplied schema only supports `to` / `cc`.
- Email delivery/logging exceptions are non-blocking. Existing PHP `mail()` transport is retained; SMTP delivery was not tested.

Validation: all 30 PHP files pass `php -l`. Event keys were cross-checked against Email Notification Settings. This is a static review only; live database, browser, role-based workflow and email delivery tests must be completed on a staging copy.
