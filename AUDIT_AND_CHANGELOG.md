# UNIRE RMS Full-Project Audit and Update

## Scope

Reviewed the supplied Unire RMS PHP project, shared helpers, movement and resource-request workflows, dashboard, Process Management, employee directory, reports, Resource Data Audit, email settings, schema and included SQL schema exports.

This is a static source review. No live production database was connected, no employee records were changed, and no emails were sent during validation.

## Billable / Non-Billable consistency

A shared SQL classification rule is now provided in `includes/functions.php` and reused by Dashboard, Process Management and Resource Data Audit.

### Active employee rule

An employee is included in active resource counts when:
- status is not Left, Resigned, Absconding, Long Leave, Asked to Leave or Terminated;
- exit case is Active, with the existing Training + account Working exception retained; and
- account status is not Left.

### Classification precedence

For active employee counts and display:
1. **Non-Billable**: assigned to a Training Manager, `billing_type = Non-Billable`, or status is Bench / Training.
2. **Management Resource**: `billing_type = Management Resource` or employee role is MR / Management Resource, unless the employee is already classified Non-Billable or belongs to a Training Manager.
3. **Billable**: status Working, `billing_type = Billable`, not under a Training Manager, and not an MR role.
4. Other records retain their stored billing type for display; inactive records are not included in active counts.

The categories are mutually exclusive for active counts. Maker / Checker / TL actual breakdowns are counted only from Billable employees. MR is counted separately.

### Pages aligned

- Dashboard summary cards and manager-wise counts.
- Dashboard Manager + Process comparison and mismatch calculation.
- Process Management actual counts and Manager Bench percentage calculation.
- Resource Data Audit counts and employee classification display.
- All Employees Billing Type display, filter, sort and View details.
- Reports Billing Type display and filter.
- Dashboard Training list Billing Type display.
- Employee form display and save validation.
- Bulk upload classification.
- HR resource allocation: allocation to a Training Manager stays Non-Billable; allocation to an operational Manager is Billable, or Management Resource when the employee role is MR.
- Final movement approval: Bench / Training or destination Training Manager stays Non-Billable; moving a Training Manager employee into Operations becomes Billable; an intentionally Non-Billable Working employee stays Non-Billable.

Existing employee records are not mass-updated by this code. The shared display and count rules derive the effective classification from manager role, status and stored billing type. Saving an employee through the form or a new allocation applies the corresponding stored billing type.

## Movement and resource email workflow

Automatic recipients are read from active `users.email` records. Email Settings To / CC addresses are additive.

| Event | Automatic To | Automatic CC |
|---|---|---|
| Movement request submitted | Assigned first-stage Manager / Training Manager; Final Approver(s) if no first-stage reviewer | Optional configured CC |
| Manager / Training Manager decision | Both source/current and destination/requesting Managers | Active Final Approver(s), plus optional configured CC |
| Final Approver approve / reject | Both movement Managers | Optional configured CC |
| Final movement completed after approval | Both movement Managers | Optional configured CC members |
| Resource request decision / allocation | Requesting Manager / selected Manager | Final Approver(s) when a Manager decision sends the request to final review |
| New Team Member Request | Active HR users | Optional configured CC |
| Final process-change HR alert | Active HR users | Optional configured CC |

A final approved movement sends a separate completion notification to both Managers and configured management CC recipients, even when the employee's Process remains unchanged. Rejected final movements send the final decision notification to both Managers, but not a completion notification.

`app_mail()` now catches email delivery / logging exceptions so a mail problem does not undo or misreport a saved RMS request or approval. Delivery still uses the existing PHP `mail()` transport and `config/config.php` mail settings; this update does not introduce an SMTP library or test the server's mail relay.

## Email Settings page

- Reorganized event labels and automatic-recipient explanations.
- To and CC are optional additional recipients.
- An empty CC field is valid and does not stop a notification that has automatic To recipients.
- Invalid email addresses are reported before existing recipients are replaced.
- BCC input was removed because the supplied database schema defines `email_recipients.recipient_type` as `to` / `cc` only. This avoids the previous BCC save error.
- Added the HR process-change event that is already used by the approval workflow.

## Database impact

No database migration is required for these changes. The supplied schema already contains:
- `users.email`, `users.role`, `users.is_active` and `users.can_final_approve`;
- `email_recipients` with `to` / `cc`;
- `email_notification_logs`;
- current movement and resource-request workflow fields.

Do not import a full SQL dump over an existing database. Preserve the live `config/config.php`.

## Validation

- All 30 PHP files passed `php -l`.
- All `app_mail()` event keys in the PHP code have a matching event entry in Email Notification Settings.
- The email recipient enum was checked in the supplied schema and SQL exports; it supports To and CC, not BCC.
- Live MySQL integration, browser layout checks, role-by-role approval tests and actual email delivery were not available in this static review. Complete those tests on a staging copy before production deployment.
