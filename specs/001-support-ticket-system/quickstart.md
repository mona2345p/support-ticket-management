# Quickstart: Support Ticket Management System

**Feature**: `001-support-ticket-system`  
**Date**: 2026-11-30  
**Audience**: Reviewers validating the completed feature

## Purpose

Use this guide to validate the implemented feature end to end. It references the detailed rules in [data-model.md](./data-model.md) and [contracts/](./contracts/); it does not include implementation code.

## Prerequisites

- PHP `^8.4` (8.4 and 8.5 supported), Composer, Git, Node.js/npm, MySQL 8.4.
- Composer resolves Laravel 13.23+, Filament 5.4+, Livewire 4.4.9+ as required by current Filament, Spatie Permission 8.5.2+, and Pest 5.
- Docker with WSL2 for Laravel Sail, or Laravel Herd with local MySQL for Windows-native development.
- Mailpit for local email inspection.
- A `.env` file created from `.env.example`; real secrets must never be committed.

## Setup Commands

Run from the repository root.

### Sail path

```powershell
composer install
cp .env.example .env
.\vendor\bin\sail.bat up -d
.\vendor\bin\sail.bat artisan key:generate
.\vendor\bin\sail.bat artisan migrate --seed
.\vendor\bin\sail.bat npm install
.\vendor\bin\sail.bat npm run build
.\vendor\bin\sail.bat artisan queue:work
```

Run the queue worker in a separate terminal. Open Mailpit at its configured local address and confirm the seeded users are available.

### Herd/native path

```powershell
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
npm install
npm run build
php artisan queue:work
```

Configure `DB_*`, `MAIL_*`, and `QUEUE_CONNECTION=database` in `.env` before migrating. Run the queue worker in a separate terminal.

## Validation Commands

```powershell
php vendor/bin/pest --ci
php artisan test --filter=Authorization
php artisan test --filter=Attachments
php artisan test --filter=Concurrency
php artisan test --filter=Customers
php artisan test --filter=Dashboards
php artisan test --filter=Departments
php artisan test --filter=Exports
php artisan test --filter=History
php artisan test --filter=Notifications
```

Expected baseline: all tests pass, with no skipped authorization tests.

## End-to-End Validation Scenarios

### 1. Four panels and role access

1. Sign in as each seeded user: Admin, Supervisor, Agent, Customer.
2. Confirm the user reaches only their own panel.
3. Confirm customers cannot reach any staff panel, pending customers cannot reach the Customer Panel or submit tickets, and inactive Users cannot sign in even when the CustomerAccount is Active.

Expected: panel routing and panel-access behavior match [contracts/panel-ui.md](./contracts/panel-ui.md).

### 2. Customer provisioning, registration, and activation

1. As a guest, register through the public Customer Panel Register page and confirm exactly one Customer, one Customer-role User, and one Pending CustomerAccount are created.
2. Confirm the Pending account cannot enter the authenticated Customer Panel or submit tickets until an Admin activates it.
3. As an Admin, create one customer with Active status and one with Pending status; confirm each has one linked User and one CustomerAccount.
4. Confirm Supervisors and Agents cannot create or edit customer records or customer login accounts.
5. As an Active Customer, edit only permitted profile fields and confirm role, active state, account status, and linked customer identity cannot be changed.
6. As an Active Customer with an active User, submit a ticket and confirm it starts at `New` with no Admin approval.

Expected: [contracts/ticket-actions.md](./contracts/ticket-actions.md) customer and provisioning rules hold.

### 3. Ticket creation and assignment matrix

1. As Admin, create a ticket for any customer and department and assign it to an active Agent in that department.
2. As Supervisor, create a ticket for any Active customer in an assigned department, including a customer with no previous tickets, using only minimum customer information, and assign only to an active Agent in that department; confirm no customer record or login account is created or edited.
3. As Agent, create a ticket for an existing Active customer and confirm it remains unassigned with no assignment control.
4. As Customer, confirm tickets can be created only for the signed-in customer.
5. Attempt assignment to an inactive Agent or an Agent outside the ticket's department and confirm rejection.
6. Attempt assignment as an Agent and confirm denial.

Expected: [contracts/authorization.md](./contracts/authorization.md) creation and assignment matrices hold.

### 4. Role visibility isolation

1. Create tickets across two departments, two Agents, and two Customers.
2. Attempt out-of-scope access as Supervisor, Agent, and Customer.
3. Confirm denial without record details.

Expected: [contracts/authorization.md](./contracts/authorization.md) predicates hold across lists, views, and actions.

### 5. Status transitions, history, and concurrency

1. Change status and assignee; confirm history entries show actor and timestamp.
2. Change priority and department; confirm both appear as structured history events.
3. Attempt a same-status write, an undeclared transition, a Customer status change, an Agent close or reopen, and a Supervisor start, progress, or resolve; confirm rejection with an actionable message.
4. As an Agent, set an assigned ticket to `Resolved` and confirm no Supervisor approval is required. As the department's Supervisor, close and reopen it.
   - As an Admin, create a ticket as `In Progress` without an assignee and move an unassigned ticket to `In Progress`; confirm both are rejected, then confirm both succeed with an eligible Agent assigned.
   - Reopen an unassigned `Resolved` or `Closed` ticket to `Pending Response` as a Supervisor or Admin and confirm it is accepted.
5. Attempt to edit or delete a history entry and confirm the operation is rejected.
6. Open the same ticket in two sessions, submit a status or assignment update from each, and confirm the stale version is rejected with a conflict message while the accepted change remains.
7. Confirm internal note bodies never appear in history.
8. As a Customer, confirm history shows only creation and status-change events on the Customer's own tickets, with no assignment, priority, department, or internal note content.

Expected: the transition map and [contracts/ticket-actions.md](./contracts/ticket-actions.md) hold, including immutable history and optimistic concurrency.

### 6. Replies, notes, and attachments

1. Add a customer-visible reply and an internal staff note to the same ticket.
2. Confirm the customer sees only the visible reply.
3. Upload an attachment directly while creating a ticket without a comment and confirm the uploader and timestamp are recorded.
4. Upload an attachment on a customer-visible reply and as staff, then download each from the owner and unauthorized accounts.
5. Attempt direct download of another customer's attachment id.
6. Attempt uploads of a file over 10 MB, an SVG, an archive, an executable, and a signature-mismatched file; confirm all are rejected without metadata or stored files.

Expected: [contracts/ticket-actions.md](./contracts/ticket-actions.md) and [contracts/attachment-download.md](./contracts/attachment-download.md) hold; unauthorized downloads reveal no content.

### 7. Notifications

1. Assign a ticket and confirm the assigned Agent is notified.
2. Create, assign, and change status on a ticket in a Supervisor's department and confirm relevant Supervisors are notified.
3. Change status on a ticket created by a staff user and confirm the creator is notified when they are not the actor.
4. Confirm the owning Customer receives both in-app and email notifications for status changes and visible replies only.
5. Confirm no actor receives a notification for their own action.
6. Confirm an internal note produces no notification for any recipient and no note content is exposed.

Expected: [contracts/notifications.md](./contracts/notifications.md) holds.

### 8. Dashboards and reports

1. Compare Admin dashboard totals, status counts, priority counts, unassigned, overdue, workload, and performance with system data.
2. Compare Supervisor dashboard open, overdue, and workload metrics with assigned-department tickets only.
3. Compare Agent dashboard assigned, open, overdue, and resolved counts with the signed-in Agent's tickets.
4. Compare Customer dashboard total, open, in-progress, resolved, and closed counts with the signed-in Customer's tickets.
5. Confirm every dashboard and report query uses the same authorization scope as its panel.

Expected: the metric definitions in [contracts/panel-ui.md](./contracts/panel-ui.md) and [data-model.md](./data-model.md) hold.

### 9. Exports

1. Export as Admin, Supervisor, Agent, and Customer; confirm each ticket export follows the approved role matrix.
2. Confirm only Admin exposes customer directory/customer-record exports; Supervisor, Agent, and Customer cannot export customer records.
3. Confirm Supervisor report exports cover only assigned departments and Agent report exports cover only assigned tickets; Customer has no report export.
4. Confirm empty results produce a valid header-only CSV and XLSX file.
5. Apply filters and confirm the export respects both filters and visibility boundaries.
6. Confirm generated files are private and download authorization is rechecked.
7. Confirm formula-prefixed cells are sanitized and Customer exports contain only own tickets and customer-visible fields, with no internal notes, internal-note attachments, customer directory data, restricted staff fields, or another customer's data.

Expected: [contracts/exports.md](./contracts/exports.md) holds.

### 10. Department management

1. As Admin, create, edit, and delete a department and assign or remove a Supervisor.
2. Confirm Supervisor ticket scope changes immediately.
3. Confirm Supervisors see assigned departments read-only and cannot manage departments.
4. Confirm Agents see department information relevant to assigned tickets and Customers see only allowed department information.

Expected: [contracts/authorization.md](./contracts/authorization.md) and [contracts/panel-ui.md](./contracts/panel-ui.md) hold.

### 11. Agent role and department changes

1. Save an Agent with no department and confirm rejection.
2. With an open ticket assigned to an Agent, attempt to change their role to Supervisor and to Admin, and remove them from the ticket's department; confirm each is rejected and nothing changes.
3. Reassign all of the Agent's open tickets and confirm the same changes are accepted, provided the Agent keeps at least one department when one is removed. Confirm a change to Supervisor or Admin clears their departments, that changing a Supervisor to Admin also clears theirs, and that saving a user with the same role keeps them.
4. Confirm `Resolved` and `Closed` tickets do not block these changes and are unchanged.
5. With the role field on the Users page, change an Admin, a Supervisor, and an Agent with no open tickets to Customer without a linked CustomerAccount, and try to create a new Customer; confirm each is rejected and no account is created.

Expected: [data-model.md](./data-model.md) User rules and [contracts/authorization.md](./contracts/authorization.md) hold.

## Completion Criteria

- All validation commands pass.
- No authorization test is skipped.
- Every panel demonstrates only its authorized pages, actions, exports, and data.
- Each user has exactly one application role after creation and role changes.
- Public registration creates Pending accounts; Admin-created accounts use the selected status; only active Users with Active CustomerAccounts enter the Customer Panel or submit tickets.
- Ticket creation and assignment follow the approved matrix; Agents never assign.
- Status changes match the complete transition map, Agents can resolve without Supervisor approval, Agents cannot close or reopen, and no ticket enters `In Progress` without an assigned Agent.
- Ticket history is immutable and records creation, status, assignment, priority, and department changes.
- Stale ticket assignment or status updates are rejected with a conflict message.
- Attachment uploads enforce the 10 MB limit, allowed formats, MIME type, and signature rules.
- No internal note content or internal-note attachment appears in customer views, history, notifications, or exports.
- Notifications follow the approved recipient matrix, exclude actors, and never notify anyone about internal notes.
- Dashboard and report metrics match the defined scopes and definitions.
- Exports follow the role matrix, use private queued/chunked output, contain headers for empty results, and sanitize formulas; Admin alone exports customer records, Supervisor and Agent report exports are scoped to assigned departments and assigned tickets respectively, and Customer exports contain no internal notes or restricted staff fields.
- Admin alone provisions and maintains customer records and login accounts through the Admin Panel; public Customer registration is the only exception and always creates Pending accounts. Customers edit only their permitted profile fields. Admin alone manages departments and Supervisor assignments.
- No out-of-scope record or attachment content is revealed.
- Sample data supports immediate evaluation of all four panels.
