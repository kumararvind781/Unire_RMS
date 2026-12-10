
# Unire Employee Resource Management System

Standalone PHP 8.2+ / MySQL application.

## Requirements
- PHP 8.2 or newer
- MySQL 5.7+/8.0 or MariaDB 10.4+
- PHP extensions: pdo_mysql, mbstring, fileinfo, openssl
- Web server Apache/Nginx

## Installation
1. Create a MySQL database and database user.
2. Import `database/schema.sql` using phpMyAdmin or MySQL CLI.
3. Copy `config/config.example.php` to `config/config.php`.
4. Update database and application settings in `config/config.php`.
5. Point the web root to the project directory (or preferably configure Apache to deny direct access to `config`, `database`, `includes`, `storage`).
6. Ensure `storage/logs` is writable by PHP.
7. Open `/install.php` once and create the first Super Admin.
8. Delete or rename `install.php` after creating the Super Admin.
9. Sign in at `/login.php`.

## Initial setup notes
- The installer creates the first Super Admin only when no users exist.
- Set `APP_URL` correctly for your domain, including HTTPS.
- Configure a working PHP mail transport/relay on the server to send email notifications. The current mail helper uses PHP `mail()`; SMTP host fields are reserved for a future SMTP integration. All notification attempts are logged.
- Bulk import currently supports CSV files. XLSX parsing is not included in this starter build; use Excel's Save As CSV option before upload.
- PDF report export is browser-print friendly in this starter release.

## Current movement and resource-request workflow
- Replacement / Bench: Requesting Manager selects destination TL and Process, source Manager or Training Manager, source TL / Process, resource type and employee (or New for a new resource request). The selected source Manager / Training Manager is the first-stage reviewer when different from the requester; the request then goes to Final Approval.
- Downsize / Suspension: Current Manager / TL / Process / employee is selected, followed by destination Training Manager and Training TL. The Training Manager is the first-stage reviewer; the request then goes to Final Approval.
- A requester does not approve their own movement request; it is routed directly to Final Approval when the selected first-stage reviewer is the same logged-in requester.
- Training Managers can create movement requests, submit New Team Member Requests, and view their own submitted requests plus movement requests assigned to them.
- New Team Member Requests are sent to HR for resource allocation. HR allocation remains separate from Employee Movement.
- Final approval applies approved employee movements and records the before/after data in employee movement history.

## Security
- Passwords use PHP `password_hash`.
- PDO prepared statements.
- CSRF tokens on POST forms.
- Session ID regeneration at login.
- Role checks are enforced server-side.
- Do not expose this app publicly before configuring HTTPS, database credentials, SMTP and access policies.

## Database schema
- `database/schema.sql` is the current schema-only file aligned with the latest supplied `unire_rms` database dump, including the `training_manager` role and Employee Movement workflow columns.
- For a fresh installation, import `database/schema.sql`.
- For an existing installation, do not import the full schema over live data. Take a database backup and apply only a specifically prepared migration if the live schema is missing required columns or indexes.

## Update notes (27 Nov 2026)
- Before deploying this code update, take a full database backup.
- For an existing database, run `database/fix_employee_status_enum.sql` once. It migrates legacy `Billable` employee statuses to `Working`, legacy `Pool` to `Training`, and blank ENUM statuses to `Working`. It does not change `billing_type`.
- All Employees now supports name/EMP code/process/manager/TL search, Manager → TL → Process filtering, Billing Type filtering, and click-to-sort table columns.
- Reports now filters by Manager, TL, Process, Employee Status and Billing Type; Manager and Training Manager users are restricted to their own teams.
- Audit Logs supports date range, actor, Manager and action filters and is available to HR, Admin, Approver and Super Admin.
- Process Management and Dashboard display Management Resource separately from Billable and Non-Billable counts.
- In User Management, a Manager's `Reports To` selection is an Approver. Assign each existing Manager to the relevant Approver manually; existing user assignments are not mass-changed. Approver accounts do not report to a Manager.

The updated PHP files have passed PHP syntax checks. Live database behaviour and approval routing still need to be tested on a staging copy before production deployment.


## Ownership model (November 2026 update)

- One TL reports to one Manager (`tl_master.manager_id`).
- A TL may handle multiple Processes.
- A Process may be assigned to multiple TLs, including TLs under different Managers.
- Employee records keep their own Manager + TL + Process assignment. Direct-to-Manager employees may have no TL.
- Dashboard and resource counts are grouped by Manager + Process and use distinct employee IDs so multiple TL mappings cannot multiply counts. A TL resource record is counted once in the Process stored on that employee record (for example, the separate TL resource Process K).
- Back up the database and run `database/migration_ownership_model.sql` before deploying code changes.
- Use `resource_audit.php` to review employee/master ownership consistency; it is read-only.


## Workflow corrections (December 2026)

- Training Managers can nominate a Training employee as Resigned; HR then processes the resignation in Exit & Leave Management.
- A Training Manager can submit Replacement / Bench movement requests for a Training employee to an operational Manager. The destination Manager reviews first, followed by Final Approval. Replacement changes the employee to Working; Bench remains Non-Billable.
- HR process-change notifications are created only after a final approval successfully changes the employee Process. HR acknowledgement is handled separately and does not require an employee ID in the acknowledgement POST.
- Manager Bench approval is stored as a percentage of the Manager's current active Billable employees. The whole-number count is recalculated dynamically and excludes Non-Billable employees.
- Dashboard and Process Management active resource counts exclude Left, Resigned, Absconding, Long Leave, Asked to Leave and Terminated records, and exclude account-status Left records.

For an existing database, back up the database and run `database/migration_exit_bench_notifications.sql` once. The supplied `database/schema.sql` is a schema-only file based on the Nov 30, 2026 database export and includes the current tables/columns; do not import it over an existing live database.


## December 9, 2026 — Billing consistency and email notifications

- Dashboard, Process Management and Resource Data Audit use shared active-resource and billing classification rules. All Employees and Reports display and filter the effective billing classification.
- Training Manager resources, Bench and Training employees are Non-Billable; Management Resources are counted separately; only active Working Billable employees contribute to Billable counts and Manager Bench percentage.
- Movement request submission notifies the assigned first-stage reviewer. First-stage decisions notify both Managers and copy active Final Approvers. Final decisions notify both Managers. Final approved movement completion notifies both Managers and optional CC recipients.
- HR and resource-request notifications use active user email addresses where the workflow has an automatic recipient. Additional To / CC addresses are configured in Email Notification Settings; CC is optional.
- Email transport remains PHP `mail()` using `config/config.php`. Configure and test the server mail relay before production use.
- See `AUDIT_AND_CHANGELOG.md` for classification rules, event routing and validation limits.
