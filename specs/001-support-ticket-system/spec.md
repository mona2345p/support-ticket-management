# Feature Specification: Support Ticket Management System

**Feature Branch**: `001-support-ticket-system`

**Created**: 2026-11-30

**Status**: Approved (18 planning decisions incorporated)

**Input**: User description: "Build a support ticket management system for a 7-working-day technical assignment with four role-specific panels (Admin, Supervisor, Agent, Customer), strict server-side authorization and data visibility, ticket/customer/comment/attachment/history/dashboard/report/notification/export capabilities, and clear validation and error handling."

## Clarifications

### Session 2026-11-30

- Q: What defines the set of tickets, customers, and reports a Supervisor may access? (FR-021) → A: Department assignment; Supervisor access is limited to tickets in departments assigned to that Supervisor.
- Q: How many roles and role-specific panels does the system provide? → A: Exactly four roles (Admin, Supervisor, Agent, Customer) and four separate Filament Panels in one Laravel application.
- Q: What may Agents create, assign, and access? → A: Agents may create tickets for existing Active customers, newly created tickets remain unassigned, Agents cannot assign or reassign tickets, and Agents access only tickets permitted by their role and assignment scope; My Tickets shows only their own tickets and statistics.
- Q: How do customers register and gain access to the Customer Panel? → A: Customers register on the public Customer Panel Register page, which is a pre-panel surface exposed by the Customer Panel and exempt from the Active-account panel gate; self-registration creates one Customer, one Customer-role User, and one Pending CustomerAccount, requires Admin approval before Customer Panel access, and can never assign the registrant a staff role.
- Q: Can an approved customer submit a ticket and what approval does the ticket need? → A: Yes; an Active Customer with an enabled User account submits tickets that start with New status and do not require separate Admin approval.
- Q: What status should an Admin-created customer account have immediately after creation? (FR-024) → A: Admin chooses Pending or Active at creation; Active grants immediate Customer Panel access and ticket submission, while Pending denies both until an Admin activates the account. Approval is the account/panel gate; there is no separate ticket approval for Active customers.
- Q: How should replies on a ticket be divided between what customers may see and notes reserved for staff? (FR-008, FR-028, FR-029) → A: Two explicit reply types: customer-visible replies for the ticket owner and authorized staff, and internal staff notes for authorized staff only; the Customer Panel shows only customer-visible replies, enforced server-side and covered by authorization tests.
- Q: May customers attach files to their own tickets, and may they view attachments added by staff? (FR-008) → A: Yes; customers may upload attachments directly to their own tickets when creating a ticket without a comment or when adding a customer-visible reply, and may view attachments from themselves and authorized staff on those tickets, with every attachment recording uploader and timestamp, server-side ownership checks, and download authorization tests.
- Q: Which ticket events should notify Customers, and through which channels? (FR-016) → A: Email and in-app notifications on ticket status changes and new customer-visible replies on the customer's own tickets; no notifications or content for internal staff notes, with ownership and authorization enforced.
- Q: Which planning decisions were approved on 2026-11-30? → A: Attachment limits and formats; Filament CSV/XLSX exports using queued/chunked private files; optimistic concurrency for ticket assignment and status changes; four-panel ownership with shared business logic; ticket creation and assignment permissions; immutable history; export authorization matrix; verified technology versions; account activation semantics; notification recipients; department management; dashboard/report metrics; and customer provisioning. The requirements below incorporate these decisions; technical version details are recorded in plan.md and research.md.
- Q: Which five follow-up planning decisions were approved on 2026-11-30? → A: Supervisor and Agent users are linked to departments through `department_user`, and assignment requires an active Agent in the ticket's department; Customers may attach files directly to their own tickets without a comment or with a customer-visible reply; Customer accounts are never converted to staff roles and staff access requires a separate staff account; Supervisors may create the first ticket for any Active customer in an assigned department using minimum customer information; and export permissions are updated so only Admin exports customer records, report exports are scoped by role, and Customers export only their own tickets and customer-visible fields. The requirements below incorporate these five decisions without superseding the earlier approved decisions.

## User Scenarios & Testing *(mandatory)*

### User Story 1 - Record and Track a Support Ticket (Priority: P1)

A staff member or an Active Customer records a customer's issue, captures the customer, department, priority, status, due date, and description, then tracks the ticket through its lifecycle.

**Why this priority**: Ticket capture and tracking is the core value of the system; without it no other capability is useful.

**Independent Test**: Create one ticket for one customer with all required fields and confirm it appears in an authorized work queue with the entered values.

**Acceptance Scenarios**:

1. **Given** an authenticated user authorized to create tickets, **When** they submit a complete ticket with customer, description, department, priority, and due date, **Then** the ticket is recorded and visible in their authorized work queue.
2. **Given** a ticket submission missing a required field, **When** the user submits it, **Then** the system rejects the submission and identifies the missing field.
3. **Given** a ticket exists, **When** an authorized user opens it, **Then** they see its current status, priority, assignee, due date, and customer details permitted by their role.
4. **Given** an Active CustomerAccount with an active User, **When** they submit a ticket, **Then** the ticket is recorded with New status and is visible to that Customer as their own ticket without separate Admin approval.

---

### User Story 2 - Work an Assigned Ticket (Priority: P1)

An Agent works only the tickets assigned to them, using the customer information needed to resolve the issue, adding comments and attachments, and moving the ticket to a resolved state without requiring Supervisor approval.

**Why this priority**: This is the primary day-to-day workflow for the Agent role and demonstrates the system's operational value.

**Independent Test**: Assign one ticket to an Agent and confirm they can comment, attach a file, and resolve it, while a ticket assigned to someone else is not visible to them.

**Acceptance Scenarios**:

1. **Given** a ticket assigned to an Agent, **When** the Agent adds a comment, **Then** the comment is attached to that ticket and attributed to the Agent.
2. **Given** a ticket assigned to an Agent, **When** the Agent attaches an allowed file within the size limit, **Then** the attachment is available on that ticket.
3. **Given** a ticket assigned to another user, **When** the Agent attempts to open it, **Then** access is denied and no ticket details are revealed.
4. **Given** an assigned ticket in New, In Progress, or Pending Response, **When** the Agent sets it to Resolved, **Then** the change is accepted without Supervisor approval and recorded with actor and time.
5. **Given** a Resolved or Closed ticket assigned to an Agent, **When** the Agent attempts to close or reopen it, **Then** the change is denied, because only an Admin or the responsible department Supervisor may close or reopen tickets.
6. **Given** an Agent, **When** they create a ticket for an existing Active customer, **Then** the ticket is recorded unassigned and the Agent cannot assign or reassign it.
7. **Given** an Agent opens My Tickets, **When** the page loads, **Then** it shows only that Agent's own tickets and statistics.
8. **Given** a ticket with a customer-visible reply and an internal staff note, **When** the ticket owner opens it in the Customer Panel, **Then** only the customer-visible reply is shown and the internal staff note is not accessible.
9. **Given** a ticket with both reply types, **When** an authorized staff member opens it, **Then** both the customer-visible reply and the internal staff note are available.
10. **Given** a Customer creating a ticket or adding a customer-visible reply to their own ticket, **When** they attach an allowed file of 10 MB or less, **Then** the attachment is stored with their identity and upload timestamp and is visible to authorized staff, including when the attachment is attached directly to the ticket without a comment.
11. **Given** a Customer viewing their own ticket, **When** they open an attachment uploaded by themselves or authorized staff, **Then** the download is allowed only after server-side ownership and authorization checks pass.

---

### User Story 3 - Enforce Role Visibility Boundaries (Priority: P1)

Admin, Supervisor, Agent, and Customer users each see and act only within their defined boundary: Admin across the system subject to security controls, Supervisor on tickets in departments assigned to them, Agent on tickets permitted by their role and assignment scope, and Customer on their own tickets only.

**Why this priority**: Unauthorized data exposure is the highest-risk failure mode and a non-negotiable project principle.

**Independent Test**: For each role, attempt to access a record outside the role's boundary and confirm denial without revealing the record's existence.

**Acceptance Scenarios**:

1. **Given** an Admin user, **When** they access any customer, ticket, user, or report, **Then** access is granted subject to security controls.
2. **Given** a Supervisor user, **When** they request tickets, customers, or reports outside their assigned departments, **Then** the request is denied or returns no records.
3. **Given** an Agent user, **When** they request an unassigned ticket or unrelated customer details, **Then** the request is denied or returns no records.
4. **Given** any authenticated user, **When** they invoke an action they are not permitted to perform, **Then** the action is rejected with a clear error.
5. **Given** a Supervisor, **When** they request a ticket in a department not assigned to them, **Then** access is denied or returns no records.
6. **Given** a Customer, **When** they request another customer's ticket or an internal staff note, **Then** access is denied and no details are revealed.
7. **Given** a Customer, **When** they attempt to open a staff panel, **Then** access is denied.
8. **Given** an internal staff note on a customer's ticket, **When** the customer requests it by any path, **Then** access is denied by the server and no note content is revealed.
9. **Given** an attachment on another customer's ticket, **When** a Customer requests the file by any path including direct download, **Then** the server denies access and reveals no file content.
10. **Given** a Customer with no tickets in a Supervisor's assigned departments, **When** the Supervisor requests the full customer record, **Then** the request is denied or returns no records; the Supervisor may still select that Active customer for first-ticket creation using only the minimum customer information needed.
11. **Given** a Supervisor creating the first ticket for an Active customer in an assigned department, **When** they search for and select the customer, **Then** only minimum ticket-creation information is shown and no customer account creation or customer-record editing is available.

---

### User Story 4 - Manage Users and Roles (Priority: P1)

An Admin creates users, assigns one of the four roles, deactivates users, and controls who may access each of the four role-specific panels.

**Why this priority**: Role assignment is the foundation for every other authorization decision.

**Independent Test**: Create a user, assign the Agent role, sign in as that user, and confirm only the Agent panel and its permitted records are available.

**Acceptance Scenarios**:

1. **Given** an Admin, **When** they create a user with a valid identity and assign a staff role, **Then** the user can sign in with that role's access.
2. **Given** a user with open assigned tickets, **When** an Admin attempts to deactivate them, **Then** the system warns and requires an explicit reassignment decision.
3. **Given** a non-Admin user, **When** they attempt user or role management, **Then** access is denied.
4. **Given** an Admin, **When** they create a customer account through the Admin Panel, **Then** the account is created for Customer access.
5. **Given** a Customer, **When** they attempt to assign themselves a staff role, **Then** the request is denied.
6. **Given** an Admin creating a customer account, **When** the Admin selects Active or Pending, **Then** the account receives that status and Customer Panel access follows the selected status.
7. **Given** an Admin-created Pending customer account with an active linked User, **When** an Admin activates it, **Then** the customer can access the Customer Panel.
8. **Given** a staff user with an existing application role, **When** an Admin assigns a different staff role or changes department membership as permitted by FR-037, **Then** the previous role is replaced or the membership is updated so the user has exactly one role and valid department relationships.
9. **Given** an Admin, **When** they create or edit a department, delete one as permitted by the department-deletion rules in the [authorization contract](./contracts/authorization.md), or assign a Supervisor to a department, **Then** the change is accepted and controls that Supervisor's ticket scope.
10. **Given** a Supervisor or Agent, **When** they attempt to create, edit, or delete a department or change Supervisor assignments, **Then** the action is denied.
11. **Given** a Supervisor, **When** they view their assigned departments, **Then** the information is read-only.
12. **Given** a Customer-role user, **When** an Admin attempts to convert that user directly to a staff role, **Then** the conversion is rejected, the Customer account and its linked records and ticket history are preserved, and any staff access requires a separate staff account.
13. **Given** a staff role or department-membership change, **When** it would leave invalid department relationships for a Supervisor or Agent, **Then** the change is rejected with a clear message.
14. **Given** an Agent with at least one open ticket, **When** an Admin changes their role to any other role, **Then** the change is rejected until every open ticket is reassigned.
15. **Given** an Agent with open tickets in a department, **When** an Admin removes that department from them, **Then** the change is rejected and all their memberships stay unchanged.
16. **Given** a staff user with no linked CustomerAccount, **When** an Admin selects Customer in the role field on the Users page, **Then** the change is rejected, no account is created, and nothing changes.
17. **Given** an Admin creating a user on the Users page, **When** they submit the Customer role, **Then** the user is not created.

---

### User Story 5 - Assign and Schedule Tickets (Priority: P2)

An Admin or Supervisor assigns or reassigns tickets to eligible active Agents in the ticket's department and sets department, priority, status, and due date to manage delivery.

**Why this priority**: Assignment and scheduling are needed to coordinate work but depend on tickets and roles existing first.

**Independent Test**: Reassign one ticket to a different active Agent and confirm the new assignee sees it while the previous assignee no longer does.

**Acceptance Scenarios**:

1. **Given** an unassigned ticket, **When** an Admin or Supervisor assigns it to an active Agent in the ticket's department, **Then** the ticket shows the new assignee and the assignee can access it.
2. **Given** a ticket, **When** an Admin or Supervisor attempts to assign it to an inactive Agent or an Agent outside the ticket's department, **Then** the system rejects the assignment with a clear reason.
3. **Given** a due date in the past or an invalid status change, **When** the user saves the ticket, **Then** the system rejects the value with a clear message.
4. **Given** an Agent, **When** they attempt to assign or reassign any ticket, **Then** the action is denied even if the ticket is assigned to them.
5. **Given** two users updating the same ticket concurrently, **When** the later update carries a stale ticket version, **Then** the update is rejected with a conflict message and the accepted change remains intact.

---

### User Story 6 - Review Ticket Activity History (Priority: P2)

An authorized user reviews an immutable chronological audit trail showing ticket creation, status changes, assignment changes, and priority or department changes with the actor and timestamp.

**Why this priority**: Traceability is required by the project constitution and supports accountability in support work.

**Independent Test**: Change a ticket's status and assignee, then confirm both changes appear in the ticket's history with the correct actor and time.

**Acceptance Scenarios**:

1. **Given** a ticket, **When** an authorized user opens its history after creation, **Then** the creation event, actor, and timestamp are shown.
2. **Given** a ticket with a status change, **When** an authorized user opens its history, **Then** the change, actor, and timestamp are shown.
3. **Given** a ticket with an assignment change, **When** an authorized user opens its history, **Then** the previous and new assignee, actor, and timestamp are shown.
4. **Given** a ticket with a priority or department change, **When** an authorized user opens its history, **Then** the structured before and after values, actor, and timestamp are shown.
5. **Given** an authorized user viewing ticket history, **When** they attempt to edit or delete a history entry, **Then** no edit or delete operation is available and the server rejects direct attempts.
6. **Given** a user without access to a ticket, **When** they attempt to view its history, **Then** access is denied.
7. **Given** a Customer viewing their own ticket history, **When** the ticket has assignment, priority, or department changes, **Then** only creation and status-change events are shown and no internal note content is revealed.

---

### User Story 7 - Monitor Workload with Dashboard and Reports (Priority: P2)

Users see a dashboard appropriate to their role, and Admin or Supervisor users see reports, limited to the records they are authorized to view.

**Why this priority**: Visibility into workload enables supervision and delivery decisions.

**Independent Test**: Compare a Supervisor's report totals with the tickets in their assigned departments and confirm no out-of-scope records are counted.

**Acceptance Scenarios**:

1. **Given** an Admin, **When** they open the dashboard, **Then** total tickets, status counts, priority counts, unassigned tickets, overdue tickets, staff workload, and staff resolved/closed performance cover the whole system subject to security controls.
2. **Given** a Supervisor, **When** they open the dashboard, **Then** open tickets, overdue tickets, and staff workload reflect only tickets within their assigned departments.
3. **Given** an Agent, **When** they open the dashboard, **Then** assigned, open, overdue, and resolved counts reflect only their assigned tickets.
4. **Given** a Customer, **When** they open the dashboard, **Then** total, open, in-progress, resolved, and closed counts reflect only their own tickets.
5. **Given** an Admin, **When** they run a report, **Then** the report covers the whole system subject to security controls.
6. **Given** a Supervisor, **When** they run a report, **Then** the report covers only their assigned departments.
7. **Given** any dashboard or report query, **When** it is executed, **Then** it uses the same authorization scope as the relevant panel.

---

### User Story 8 - Receive Ticket Notifications (Priority: P2)

The assigned Agent is notified about assignment, status changes, and new customer-visible replies. Relevant Supervisors are notified about important events in tickets belonging to their departments. Admin can monitor system-level events. Customers receive notifications only for their own tickets and only for status changes and customer-visible replies; actors are never notified about their own actions.

**Why this priority**: Timely awareness prevents missed work and supports the ticket workflow.

**Independent Test**: Assign a ticket and add a comment, then confirm the intended recipients receive notifications linked to that ticket.

**Acceptance Scenarios**:

1. **Given** a ticket assigned to an Agent, **When** assignment occurs, **Then** the Agent receives a notification for that ticket.
2. **Given** a status change on a ticket assigned to or created by a relevant staff user, **When** the change is saved, **Then** that user receives a notification unless they performed the change.
3. **Given** a new customer-visible reply on an assigned ticket, **When** the reply is added, **Then** the ticket's assigned Agent receives a notification.
4. **Given** a ticket created, assigned, or status-changed within a Supervisor's assigned departments, **When** the event is saved, **Then** the relevant Supervisor receives a notification unless they performed the action.
5. **Given** a status change on a Customer's own ticket, **When** the change is saved, **Then** the owning Customer receives both an email and an in-app notification.
6. **Given** a new customer-visible reply on a Customer's own ticket, **When** the reply is saved, **Then** the owning Customer receives both an email and an in-app notification.
7. **Given** an internal staff note on a Customer's ticket, **When** the note is saved, **Then** no notification or note content is sent to the Customer or any other recipient.
8. **Given** an actor performing any ticket action, **When** notifications are generated, **Then** the actor is excluded from recipients for that action.
9. **Given** an Admin, **When** system-level ticket events occur, **Then** Admin monitoring views expose them subject to security controls.

---

### User Story 9 - Export Authorized Data (Priority: P3)

An authorized user exports tickets or permitted report results as CSV or XLSX, containing only records and fields they may view. Only Admin may export the customer directory or customer records.

**Why this priority**: Export is valuable for offline analysis but depends on the underlying data and authorization rules being correct.

**Independent Test**: Export ticket data as an Agent and confirm the file contains only assigned tickets and no out-of-scope rows.

**Acceptance Scenarios**:

1. **Given** an authorized user with visible records, **When** they export the current result set as CSV or XLSX, **Then** the file contains only authorized records and fields.
2. **Given** an Admin, **When** they export tickets, **Then** the export covers all tickets subject to security controls.
3. **Given** a Supervisor, **When** they export tickets, **Then** the export covers only tickets in assigned departments.
4. **Given** an Agent, **When** they export tickets, **Then** the export covers only tickets assigned to that Agent.
5. **Given** a Customer, **When** they export tickets, **Then** the export covers only their own tickets and customer-visible fields, with no internal notes or restricted staff data.
6. **Given** a user with no visible records, **When** they export, **Then** an empty CSV or XLSX file with headers is produced.
7. **Given** an export request with filters, **When** the file is generated, **Then** it respects both filters and visibility boundaries.
8. **Given** an export generated by any role, **When** it is downloaded, **Then** authorization and data scoping are enforced again and the file is read from private storage.
9. **Given** a Supervisor or Agent, **When** they attempt to export the customer directory or customer records, **Then** the export is denied.
10. **Given** an Admin, Supervisor, or Agent exporting report results, **When** the export is generated, **Then** Admin receives system-wide reports, Supervisor receives assigned-department reports, and Agent receives assigned-ticket reports only; Customers have no report export.
11. **Given** a Customer exporting their own tickets, **When** the file is generated, **Then** only own tickets and customer-visible fields are included with no internal notes, customer directory data, restricted staff data, or another customer's data.

---

### User Story 10 - Register and Approve a Customer Account (Priority: P1)

A Customer registers through the Customer Panel Register page, or an Admin creates the Customer record and login account, and the Customer can access the Customer Panel only when both the User account is active and the CustomerAccount is Active.

**Why this priority**: Customer self-service ticket submission depends on a safe, approved account; it is required by the approved governance.

**Independent Test**: Register a new customer account, confirm it starts Pending and cannot enter the Customer Panel, approve it as Admin, then confirm ticket submission becomes available.

**Acceptance Scenarios**:

1. **Given** a new customer, **When** they register on the Customer Panel Register page, **Then** one Customer, one Customer-role User, and one Pending CustomerAccount are created.
2. **Given** a Pending customer account, **When** the customer attempts to access the Customer Panel or submit a ticket, **Then** access and submission are denied.
3. **Given** a Pending CustomerAccount with an active linked User, **When** an Admin activates it, **Then** the customer can access the Customer Panel and submit tickets.
4. **Given** an Active Customer with an active User, **When** they submit a ticket, **Then** the ticket starts with New status and needs no separate Admin approval.
5. **Given** an Admin creating a customer, **When** they save the Customer record, login User, and CustomerAccount together with Active status, **Then** the customer can access the Customer Panel immediately.
6. **Given** an Admin creating a customer with Pending status, **When** the customer attempts access, **Then** access and ticket submission are denied until an Admin activates the account.
7. **Given** an Active CustomerAccount whose User is deactivated, **When** the customer attempts to sign in, **Then** access is denied because both the User account and CustomerAccount must permit access.
8. **Given** a Supervisor or Agent, **When** they attempt to create or edit a customer record or customer login account, **Then** the action is denied.
9. **Given** a Customer, **When** they update their own profile, **Then** only explicitly permitted profile fields are editable and role, active state, CustomerAccount status, and linked Customer identity cannot be changed.
10. **Given** a Supervisor creating the first ticket for an Active customer with no prior tickets in an assigned department, **When** the ticket is saved, **Then** the ticket is accepted using only minimum customer information and no customer login account or customer record is created or edited.

---

### Ticket Status Transition Map

- **Statuses**: `New`, `In Progress`, `Pending Response`, `Resolved`, and `Closed`.
- **Initial states**: Customer submissions always start at `New`; staff submissions start at `New` or `In Progress` only. A ticket may be created as `In Progress` only with an eligible assigned Agent (an active Agent belonging to the ticket's department); this binds Admin and Supervisor alike. Agents cannot assign, so Agent-created tickets always start at `New`.
- **Assigned-Agent rule**: A ticket without an assigned Agent cannot move to `In Progress` from any status, whoever makes the change, including Admin.
- **Role scope**: Admin users may use all allowed transitions; the assigned Agent may use the allowed transitions from `New`, `In Progress`, and `Pending Response`, and cannot close or reopen; Supervisor users may close and reopen tickets (transitions from `Resolved` and `Closed`) only in departments assigned to them, and cannot start, progress, or resolve tickets; Customers have no status-transition permission. Agents may set a ticket to `Resolved` without Supervisor approval when the transition map permits it.
- **Reopening**: `Resolved` and `Closed` may be reopened only by an Admin or the responsible department Supervisor, and only to `In Progress` or `Pending Response`. A ticket without an assigned Agent may be reopened only to `Pending Response`.
- **Rejections**: All other source/target pairs, same-status changes, direct creation in `Pending Response`, `Resolved`, or `Closed`, creation in or a change to `In Progress` without an assigned Agent, and any Customer status change are rejected with an explanation.

| From | To | Permitted roles |
|---|---|---|
| `New` | `In Progress` | Admin, assigned Agent; requires an assigned Agent |
| `New` | `Resolved` | Admin, assigned Agent |
| `In Progress` | `Pending Response` | Admin, assigned Agent |
| `In Progress` | `Resolved` | Admin, assigned Agent |
| `Pending Response` | `In Progress` | Admin, assigned Agent; requires an assigned Agent |
| `Pending Response` | `Resolved` | Admin, assigned Agent |
| `Resolved` | `Closed` | Admin, Supervisor in assigned departments |
| `Resolved` | `In Progress` | Admin, Supervisor in assigned departments; requires an assigned Agent |
| `Resolved` | `Pending Response` | Admin, Supervisor in assigned departments |
| `Closed` | `In Progress` | Admin, Supervisor in assigned departments; requires an assigned Agent |
| `Closed` | `Pending Response` | Admin, Supervisor in assigned departments |

---

### Edge Cases

- A ticket submitted without a customer, description, or due date is rejected with specific validation messages.
- A request for a record outside the user's visibility boundary is denied without revealing whether the record exists.
- Assignment to an inactive or nonexistent user, or to an Agent outside the ticket's department, is rejected.
- An invalid status transition or a past due date is rejected with an explanation.
- A Customer attempts to change any ticket status and is rejected.
- A ticket is created directly in Pending Response, Resolved, or Closed and is rejected.
- A reopen targets New, Resolved, Closed, or the same status and is rejected.
- A ticket is created as, or moved to, In Progress without an assigned Agent and is rejected for every role, including Admin.
- An Agent attempts to close or reopen a ticket and is rejected.
- A Supervisor attempts to start, progress, or resolve a ticket and is rejected.
- An attachment that is unsupported, empty, or larger than 10 MB is rejected and does not create a partial record; SVG, archives, executables, and other unsafe formats are rejected even if their extension or MIME type claims otherwise.
- Two users update the same ticket assignment or status concurrently; the stale update is rejected with a conflict message and the history reflects only the accepted change.
- Ticket history is edited or deleted through a direct request; the operation is rejected and the existing audit trail remains unchanged.
- Deactivation of a user with open assigned tickets requires reassignment or explicit confirmation.
- A notification delivery failure does not prevent the underlying ticket operation from completing.
- A notification would target the actor who performed the action; the actor is excluded.
- An internal staff note is added to a customer's ticket and no notification or note content is generated for any recipient.
- An export with zero authorized records produces a valid header-only CSV or XLSX file.
- A role change for a user takes effect immediately on their next request.
- A Pending customer account attempts Customer Panel access and is denied.
- A Customer attempts to assign themselves a staff role and is denied.
- An Admin attempts to convert a Customer-role user directly to a staff role; the request is rejected, the Customer account, linked records, and ticket history remain intact, and staff access requires a separate staff account.
- A staff role or department-membership change would leave invalid department relationships for a Supervisor or Agent and is rejected.
- An Agent attempts to assign or reassign a ticket and is rejected.
- A Supervisor or Agent attempts to create or edit a customer record or customer login account and is rejected.
- A Supervisor attempts to create, edit, or delete a department or change Supervisor assignments and is rejected.
- A Customer attempts to submit a ticket while the CustomerAccount is Pending or the User account is inactive and is denied.
- A Supervisor requests a ticket in a department not assigned to them and receives no records.
- A Supervisor creates the first ticket for an Active customer with no prior tickets in an assigned department; the ticket is accepted with only minimum customer information and no customer login account or customer-record edit is created.
- A Customer submits a ticket with missing required fields and receives specific validation messages.
- A Customer attempts a direct download of an attachment from another customer's ticket and the server denies the request without revealing file content.
- A Customer uploads an attachment while creating a ticket without a comment or while adding a customer-visible reply, and the uploader and timestamp are recorded with the attachment.
- A Customer attempts to upload, view, or download an attachment linked to an internal note and is denied without file content or note content being revealed.

## Requirements *(mandatory)*

### Functional Requirements

- **FR-001**: System MUST authenticate users and associate each user with exactly one of four roles: Admin, Supervisor, Agent, or Customer; role assignment MUST replace any existing application role, and zero or multiple application roles MUST be rejected. Staff role changes MUST be controlled by Admin and MUST preserve valid department relationships for Supervisors and Agents. A Customer-role user MUST NOT be directly converted to a staff role.
- **FR-002**: System MUST allow Admin users to create, update, and deactivate users and assign their role, and MUST allow Admin users alone to create customer records, customer login accounts, and CustomerAccounts through the Admin Panel.
- **FR-003**: System MUST allow Admin users alone to create, update, and maintain customer records through the Admin Panel, with a unique contact identity and required contact details, except for the public Customer Panel Register flow defined in FR-023. Each Customer MUST have one linked Customer-role User login account and one linked CustomerAccount in the current project scope. Every Customer-role User MUST have exactly one CustomerAccount, and non-Customer-role users MUST NOT have a CustomerAccount. These rules apply to saved data once an operation completes. Only inside the single transaction of Admin customer provisioning (FR-024) or public registration (FR-023) may a CustomerAccount briefly exist before its new User receives the Customer role; if any step fails, nothing is saved. Customers MUST be able to edit only their own explicitly permitted profile fields; Supervisors and Agents MUST NOT create or edit customer records or customer login accounts.
- **FR-004**: System MUST allow staff and Active Customers with active User accounts to create tickets with a title, description, customer, department, priority, status, due date, and optional assignee under these rules: Admin may create for any customer and department; Supervisor may create for any Active customer, including a customer with no prior tickets, only within assigned departments and using only the minimum customer information needed for ticket creation; Agent may create for existing Active customers with the new ticket unassigned and without assignment permission; Customer may create only for themselves. Supervisors and Agents MUST NOT create or edit customer records or customer login accounts. Customer submissions MUST start at `New`, staff submissions MUST start at `New` or `In Progress`, a ticket MUST NOT be created as `In Progress` without an eligible assigned Agent, Agent submissions MUST therefore start at `New`, and staff submissions MUST NOT start at `Pending Response`, `Resolved`, or `Closed`.
- **FR-005**: System MUST validate all required ticket and customer fields and reject invalid values with actionable messages.
- **FR-006**: System MUST allow only Admin and Supervisor users to assign or reassign tickets, and only to an eligible assignee who is an active Agent belonging to the ticket's department. Department membership for both Supervisors and Agents MUST be enforced from the same staff department membership source. Admin may assign within any department; Supervisor may assign only within assigned departments. Agents MUST NOT assign or reassign tickets.
- **FR-007**: System MUST maintain the defined ticket statuses, priorities, initial-status rules, and Ticket Status Transition Map; it MUST reject all other source/target pairs, same-status changes, changes to `In Progress` on a ticket without an assigned Agent, and Customer status changes with actionable messages. Only the assigned Agent or an Admin may start, progress, or resolve a ticket; only an Admin or the responsible department Supervisor may close or reopen one. Agents MUST be able to set assigned tickets to `Resolved` without Supervisor approval when the transition map permits it.
- **FR-008**: System MUST allow a user to add a comment and an attachment only to a ticket they are authorized to access.
- **FR-009**: System MUST record every ticket creation, status change, assignment change, and priority or department change in immutable ticket history with the actor and timestamp.
- **FR-010**: System MUST prevent ticket history from being edited or deleted through normal application operations or direct mutation, using model-level safeguards, no edit/delete UI, and database-level protection where appropriate.
- **FR-011**: System MUST display ticket history in chronological order to authorized viewers. Customers MUST see only creation and status-change events on their own tickets; assignment, priority, and department changes are staff-only, and internal note content MUST never appear in history.
- **FR-012**: System MUST restrict every ticket, customer, dashboard, report, and export result to the viewer's authorized visibility boundary.
- **FR-013**: System MUST deny access and actions by default when no explicit grant exists.
- **FR-014**: System MUST apply the same business and authorization rules across all four role-specific panels.
- **FR-015**: System MUST provide dashboards and reports whose figures respect the viewer's authorized scope and use the metric definitions in FR-034.
- **FR-016**: System MUST notify the assigned Agent on assignment, status change, and new customer-visible reply events; notify a staff creator about status changes on a ticket they created; notify relevant Supervisors about ticket creation, status changes, and assignment changes in their assigned departments; and allow Admin to monitor system-level events. Actors MUST NOT receive notifications for their own actions, and internal notes MUST NOT generate notifications for any recipient.
- **FR-017**: System MUST allow authorized export of visible data as CSV or XLSX with this role matrix: ticket exports are Admin all tickets, Supervisor tickets in assigned departments only, Agent tickets assigned to that Agent only, and Customer own tickets and customer-visible fields only; customer directory/customer record exports are Admin only; report exports are Admin system-wide, Supervisor assigned departments only, and Agent assigned tickets only, with no report export for Customer. Customer exports MUST NOT expose internal notes, customer directory data, restricted staff data, or another customer's data. All exports MUST enforce the same panel authorization and data scopes on generation and download.
- **FR-018**: System MUST reject operations on records outside the user's scope without disclosing those records.
- **FR-019**: System MUST preserve an auditable link between a comment, an attachment, and its author and ticket.
- **FR-020**: System MUST provide sample reference data for departments, statuses, priorities, roles, and demonstration users across all four roles.
- **FR-021**: Supervisor visibility scope MUST be limited to tickets whose department is assigned to that Supervisor; a full Customer record MUST be visible only when that Customer has at least one ticket in those departments, and related customer details and reports MUST be derived from that same scoped ticket set. As an explicit exception, a Supervisor creating a ticket in an assigned department MAY select any Active customer, including one with no prior tickets, and MUST see only the minimum customer information needed for ticket creation.
- **FR-022**: Agents MUST be able to create tickets for existing Active customers, newly created tickets MUST remain unassigned by default, Agents MUST NOT assign or reassign tickets, and Agents MUST access only tickets permitted by their role and assignment scope.
- **FR-023**: Customers MUST be able to register through the public Customer Panel Register page, a pre-panel surface exempt from the Active-account gate; self-registration MUST create one Customer, one Customer-role User, and one Pending CustomerAccount, MUST require Admin approval before Customer Panel access or ticket submission, and MUST NOT allow customers to assign themselves a staff role.
- **FR-024**: Admin users MUST choose Pending or Active when creating a customer account through the Admin Panel. `User.active` controls whether the account may log in globally; `CustomerAccount.status` controls whether the customer has Admin approval to access the Customer Panel and submit tickets. Active CustomerAccount plus active User MUST permit immediate Customer Panel access and ticket submission; Pending CustomerAccount MUST deny both until an Admin activates it.
- **FR-025**: Customers MUST be able to submit tickets only when both the linked User account is active and the CustomerAccount is Active; newly submitted tickets MUST start with New status and MUST NOT require separate Admin approval.
- **FR-026**: The My Tickets view MUST show only the Agent's own tickets and statistics.
- **FR-027**: The system MUST provide four separate role-specific panels in one application: Admin Panel, Supervisor Panel, Agent Panel, and Customer Panel; each panel MUST expose only the pages, resources, actions, and data authorized for its role.
- **FR-028**: Customers MUST be able to view and track only their own tickets and MUST NOT access another customer's data or internal staff notes.
- **FR-029**: Customer ticket submissions and customer-visible replies MUST be attributed to the authenticated customer and timestamped.
- **FR-030**: The system MUST distinguish customer-visible replies from internal staff notes; customers MUST access only customer-visible replies on tickets they own, while authorized staff MUST access both types. The Customer Panel MUST display only customer-visible replies, and this restriction MUST be enforced on the server side rather than only in the interface.
- **FR-031**: Customers MAY upload attachments directly to their own tickets when creating a ticket without a comment or when adding a customer-visible reply, and MAY view attachments on their own tickets that were uploaded by themselves or authorized staff. Every attachment MUST record its uploader and upload timestamp. Attachments MUST be limited to 10 MB per file and to JPEG, PNG, GIF, WebP, PDF, DOC, DOCX, XLS, XLSX, TXT, and CSV; validation MUST check extension, MIME type, and file signature; SVG, archives, executables, and unsafe formats MUST be rejected. Attachment access MUST follow both parent ticket visibility and parent comment visibility when a comment is present; Customers MUST NOT upload, view, or download attachments linked to internal notes or other customers' tickets. Ownership and authorization MUST be enforced on the server side for all attachment access, including file download requests.
- **FR-032**: Customers MUST receive both an email and an in-app notification when the status of one of their own tickets changes or when a new customer-visible reply is added to one of their own tickets. Customers MUST NOT receive notifications about internal staff notes or any internal note content. Notification generation MUST respect ticket ownership and customer authorization.
- **FR-033**: Admin alone MUST manage Department creation, editing, deletion, and Supervisor-department assignments. Supervisors MUST have read-only access to their assigned departments, Agents MUST see department information relevant to their assigned tickets, and Customers MUST see only department information explicitly allowed for their tickets.
- **FR-034**: Dashboard and report metrics MUST be defined and scoped as follows: Admin sees total tickets, status counts, priority counts, unassigned tickets, overdue tickets, and staff workload/performance across the system; Supervisor sees open tickets, overdue tickets, and staff workload within assigned departments; Agent sees assigned, open, overdue, and resolved tickets; Customer sees own total, open, in-progress, resolved, and closed tickets. Open means New, In Progress, or Pending Response. Overdue means the due date is before today and the ticket is not Resolved or Closed. Staff workload means Open assigned ticket counts by staff member, and staff performance means resolved or closed ticket counts by staff member.
- **FR-035**: Ticket assignment and status updates MUST use optimistic concurrency: the update MUST compare the ticket version supplied by the client with the current stored version inside a database transaction using `lockForUpdate()` where appropriate, reject stale updates with an actionable conflict message, and increment the version only when the update is accepted.
- **FR-036**: System MUST preserve a Customer account, its linked User and Customer records, and its ticket history when the same person needs staff access. A Customer-role user MUST NOT be converted directly to a staff role; staff access MUST use a separate staff User account created and controlled by Admin.
- **FR-037**: Agents MUST belong to at least one department. While an Agent has any open assigned ticket, the system MUST reject changing their role to any other role and removing them from a department containing such a ticket. Changing an Agent to any other role MUST clear their department memberships. Any change to Admin or Customer, including from Supervisor, MUST also clear department memberships. Assigning the role a user already has MUST keep their memberships. `Resolved` and `Closed` tickets MUST NOT block these changes and MUST stay unchanged. Open is defined in FR-034.
- **FR-041**: Through the role field on the Admin Users page, system MUST reject creating a Customer or changing any staff user to Customer unless a Pending or Active CustomerAccount is already linked to that user. A role change MUST NOT create an account, and this check does not permit linking a CustomerAccount to a staff user (FR-003). The link check, role change, and membership clearing MUST be one all-or-nothing operation. Admin customer provisioning (FR-024) and public registration (FR-023) are separate, because they create the account in the same operation.

### Key Entities *(include if feature involves data)*

- **User**: A person with a role, active state, and contact details. A Customer-role User is never converted directly to a staff role; staff access for the same person requires a separate staff User account.
- **Role**: One of Admin, Supervisor, Agent, or Customer, carrying the authorization boundary for its users.
- **Customer Account**: An account used by a Customer role with a status of Pending or Active; each Customer-role User links to one CustomerAccount and each Customer has one linked CustomerAccount and one User login account in the current project scope. Admin-created accounts use the status selected by the Admin, self-registered accounts always start Pending, and the account links to a Customer record. `User.active` and `CustomerAccount.status` are separate gates. A Customer account, its linked records, and its ticket history are preserved if the same person requires separate staff access.
- **Customer**: A person or organization served by the support team, with contact details, one linked User login account, one linked CustomerAccount, and associated tickets.
- **Department**: A support grouping used to categorize tickets, define supervisory scope, and establish Agent assignment eligibility; Supervisor and Agent users are linked to departments through the same staff department membership. Admin alone manages departments, Supervisor assignments, and staff department memberships.
- **Ticket**: A support request with title, description, customer, department, status, priority, assignee, due date, version, and timestamps.
- **Ticket Comment**: A dated reply on a ticket attributed to its author, typed as either customer-visible or internal staff note, with access determined by that type.
- **Attachment**: A file associated with a ticket and optionally a comment, with uploader, upload timestamp, file metadata, and access derived from parent ticket and parent comment visibility.
- **Ticket Activity**: An immutable audit event on a ticket recording event type, actor, timestamp, and structured before/after values. Events include creation, status changes, assignment changes, and priority or department changes; internal note bodies are never stored or exposed as customer-visible history.
- **Notification**: A user-facing message linked to a ticket event with read state, delivery channels, and delivery time.
- **Report/Export Definition**: A set of filters and scope rules used to produce a dashboard view or exported file. Only Admin exports customer directory/customer records; report exports are system-wide for Admin, assigned-department for Supervisor, and assigned-ticket for Agent.

## Success Criteria *(mandatory)*

### Measurable Outcomes

- **SC-001**: An authorized user can create a complete ticket in under 3 minutes.
- **SC-002**: An Agent can locate an assigned ticket and its permitted customer details in under 30 seconds.
- **SC-003**: 100% of access attempts outside a user's visibility boundary are denied without revealing restricted records.
- **SC-004**: 100% of status and assignment changes appear in ticket history with the correct actor and timestamp.
- **SC-005**: 100% of dashboards, reports, and exports contain only records the viewer is authorized to see.
- **SC-006**: 100% of assignment, status-change, ticket-creation, and customer-visible-reply events produce the notifications defined in FR-016 for the relevant recipients, with 0 notifications to the actor and 0 notifications for internal notes.
- **SC-007**: At least 90% of users complete the primary create, assign, comment, and resolve workflows on first attempt in an evaluation walkthrough.
- **SC-008**: All nine capability areas listed in the user request are demonstrable within the 7-working-day assignment.
- **SC-009**: Validation errors identify the affected field and required correction in 100% of rejected submissions.
- **SC-010**: 100% of Supervisors see only tickets in departments assigned to them, and 100% of Agents see only tickets permitted by their role and assignment scope.
- **SC-011**: My Tickets shows only the signed-in Agent's own tickets and statistics in 100% of checks.
- **SC-012**: 100% of self-registered customer accounts remain outside the Customer Panel until an Admin approves them.
- **SC-013**: 100% of tickets submitted by approved Customers start with New status and require no separate Admin approval.
- **SC-014**: 100% of customer attempts to access internal staff notes are denied by server-side authorization checks, with no note content disclosed.
- **SC-015**: 100% of attachments record the uploader identity and upload timestamp.
- **SC-016**: 100% of customer requests for attachments on other customers' tickets are denied by server-side authorization checks, including direct download requests.
- **SC-017**: 100% of ticket status changes and customer-visible replies on a customer's own tickets produce both an email and an in-app notification to the owning Customer, and 0 notifications contain internal staff note content.
- **SC-018**: 100% of accepted status changes match the Ticket Status Transition Map and the actor's role scope, and 100% of rejected status changes produce an actionable message.
- **SC-019**: 100% of users have exactly one application role after creation and role changes.
- **SC-020**: 100% of full Customer records visible to a Supervisor have at least one ticket in departments assigned to that Supervisor; 100% of first-ticket creation selections are restricted to Active customers in assigned departments with only minimum customer information shown.
- **SC-021**: 100% of comment-linked attachment uploads, views, and downloads obey parent comment visibility, with 0 internal-note attachments exposed to Customers.
- **SC-022**: 100% of attachments enforce the 10 MB limit and allowed-format rules, with 0 SVG, archive, executable, or signature-mismatched files accepted.
- **SC-023**: 100% of ticket assignment and status updates reject stale versions with a conflict message and preserve the accepted change.
- **SC-024**: 100% of ticket history entries for creation, status, assignment, priority, and department changes are immutable; 0 direct edit or delete operations succeed.
- **SC-025**: 100% of exports follow the role matrix, are stored privately, recheck authorization on download, and contain 0 internal-note, customer-directory, or restricted staff fields for Customers. 100% of customer directory/customer record exports are restricted to Admin, and report exports are limited to Admin system-wide, Supervisor assigned-department, and Agent assigned-ticket scopes.
- **SC-026**: 100% of dashboard and report metrics match the definitions and authorization scopes in FR-034.
- **SC-027**: 100% of Pending CustomerAccounts are denied Customer Panel access and ticket submission even when the linked User account can authenticate.
- **SC-028**: 100% of Customers have exactly one linked User login account and one linked CustomerAccount; 0 Supervisor or Agent users can create or edit customer records or customer login accounts.
- **SC-029**: 100% of department create, edit, delete, and Supervisor-assignment actions are restricted to Admin; Supervisors have 0 department-management permissions.
- **SC-030**: 100% of notification recipients match FR-016, with 0 self-notifications and 0 internal-note notifications.
- **SC-031**: 100% of direct Customer-to-staff role conversion attempts are rejected; 100% of Customer accounts, linked records, and ticket history remain intact when separate staff access is created.
- **SC-032**: 100% of staff role and department-membership changes preserve valid Supervisor and Agent department relationships, and 0 staff users have invalid membership for their role.
- **SC-033**: 100% of Supervisor first-ticket creations use an Active customer and an assigned department, show only minimum customer information, and create 0 customer login accounts or customer-record edits.

## Assumptions

- The system is accessed through a standard web browser; no native mobile application is included.
- Users sign in with a username and password; external identity providers are out of scope.
- Staff may record tickets on behalf of customers; Admin may create for any customer and department, Supervisor may create for any Active customer including one with no prior tickets only within assigned departments using minimum customer information, Agent may create for existing Active customers with the ticket unassigned, staff-created tickets start at New, or at In Progress only with an eligible assigned Agent, and Active Customers may submit tickets through the Customer Panel starting at New. Supervisors and Agents cannot create or edit customer records or customer login accounts.
- Ticket statuses are New, In Progress, Pending Response, Resolved, and Closed; the Ticket Status Transition Map defines every allowed change, reopening targets only In Progress or Pending Response and is limited to Admin and the responsible department Supervisor, In Progress requires an assigned Agent, customer-submitted tickets start with New, and Agents may resolve assigned tickets without Supervisor approval.
- The Customer Panel Register page is a public pre-panel surface; the Active CustomerAccount requirement applies only to authenticated Customer Panel access and ticket submission after registration.
- Priorities follow a standard scale of low, medium, high, and urgent.
- Attachments are limited to 10 MB per file and to JPEG, PNG, GIF, WebP, PDF, DOC, DOCX, XLS, XLSX, TXT, and CSV; extension, MIME type, and signature are validated, and SVG, archives, and executables are rejected.
- Notification delivery is in-app for all users and also by email for the customer events defined in FR-032; external channels beyond email are deferred.
- Export formats are CSV and XLSX, may be queued or chunked for large result sets, are stored privately, and recheck authorization on download. Only Admin exports customer directory/customer records; report exports are system-wide for Admin, assigned-department for Supervisor, and assigned-ticket for Agent.
- The project is greenfield with no existing application code or legacy data to migrate.
- Sample demonstration data is provided so all four role panels can be evaluated immediately.
- The 7-working-day constraint is addressed by delivering P1 capabilities first, followed by P2 and P3.
- Admin-created customer accounts start with the status selected by the Admin during creation: Pending or Active.
- A Customer and a staff identity for the same person are separate User accounts; converting the Customer account directly to a staff role is not supported, and the Customer account and its history are retained.
- Supervisor and Agent department memberships use the same staff department membership source; assignment eligibility requires an active Agent in the ticket's department.
