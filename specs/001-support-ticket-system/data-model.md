# Data Model: Support Ticket Management System

**Feature**: `001-support-ticket-system`  
**Date**: 2026-11-30  
**Source**: [spec.md](./spec.md), [research.md](./research.md)

## Scope

This model covers persisted entities, their relationships, validation rules, and state invariants derived from the feature specification. It does not define implementation code. Authorization predicates are documented centrally in [contracts/authorization.md](./contracts/authorization.md) and apply to every entity surface.

## Entity Overview

```text
User ──< Spatie role assignment >── Role
User ──< department assignment >── Department
Department ──< Ticket

User 1──0..1 CustomerAccount
Customer 1──1 CustomerAccount
CustomerAccount 1──1 User (Customer role)
Customer ──< Ticket

Ticket ──> Customer
Ticket ──> Department
Ticket ──> User (assignee)
Ticket ──> User (creator)
Ticket ──< TicketComment
Ticket ──< Attachment
Ticket ──< TicketActivity

TicketComment ──> User (author)
TicketComment ──< Attachment

Attachment ──> User (uploader)

Notification ──> User (notifiable)

Report/Export Definition (query DTO; no persisted table required)
```

## Entities

### User

- **Purpose**: Authenticated identity with exactly one application role.
- **Fields**: `id`, `name`, `email` (unique), `password`, `active`, `timestamps`.
- **Role**: Exactly one of Admin, Supervisor, Agent, or Customer via Spatie Permission role assignment. Assigning zero or multiple application roles is invalid.
- **Active semantics**: `active` controls whether the account is globally allowed to log in. It is separate from CustomerAccount approval.
- **Relationships**: Belongs to many Departments for Supervisor scope and Agent assignment eligibility; has one CustomerAccount when the user has the Customer role; has many created tickets, assigned tickets, comments, attachments, and ticket activities.
- **Validation**: Email unique; role creation and role changes replace any existing application role; deactivation requires explicit handling of open assigned tickets; role changes take effect on the next request.
- **Agent departments**: An Agent belongs to at least one department. Removing a department is rejected while the Agent has open tickets there.
- **Role changes**: Changing an Agent to any other role is rejected while any open ticket is assigned to them, and clears their memberships once accepted. Any actual change to Admin or Customer clears memberships, including from Supervisor. Assigning the role a user already has keeps them. Any change to Customer also requires a Pending or Active CustomerAccount linked to that user, checked in the same transaction; the role change itself never creates one. A new user created on the Admin Users page has no account, so cannot be a Customer.

### Role

- **Purpose**: Spatie role record representing one of the four approved roles.
- **Fields**: `id`, `name`, `guard_name`, `timestamps`.
- **Allowed names**: `Admin`, `Supervisor`, `Agent`, `Customer`.
- **Permissions**: Granular capabilities mapped by role; default deny when no explicit grant exists.

### Customer

- **Purpose**: Person or organization served by the support team.
- **Fields**: `id`, `name`, `contact_identity` (unique), `contact_details`, `timestamps`.
- **Relationships**: Has one linked CustomerAccount and one linked Customer-role User through that account; has many Tickets.
- **Validation**: Unique contact identity and required contact details as specified in FR-003. A Customer has one linked User login account and one CustomerAccount in the current project scope. Admin alone creates and maintains Customer records through the Admin Panel, except for the public Customer Panel Register flow; Supervisors and Agents cannot create or edit them. Supervisors may select any Active customer in an assigned department for first-ticket creation using minimum customer information; this lookup does not create or edit a Customer record or login account. Customers may edit only their own explicitly permitted profile fields.

### CustomerAccount

- **Purpose**: Links a Customer-role User to a Customer record and controls Customer Panel access and ticket submission.
- **Fields**: `id`, `user_id` (unique), `customer_id` (unique), `status`, `approved_by_user_id` (nullable), `approved_at` (nullable), `timestamps`.
- **Status enum**: `Pending`, `Active`.
- **Rules**: Each Customer-role User has exactly one CustomerAccount and each Customer has exactly one CustomerAccount. Once an operation completes, the linked User must have the Customer role. Only inside the single transaction of Admin provisioning or public registration is the CustomerAccount saved just before its new User receives the Customer role; if any step fails, nothing is saved. The approver must be an active Admin. Self-registration is a public pre-panel action and always creates `Pending`; Admin-created accounts use the Admin-selected `Pending` or `Active`; Admin provision creates the Customer record, Customer-role User, and CustomerAccount consistently. `Active` permits Customer Panel access and ticket submission only when the linked User is also active; `Pending` denies both until an Admin activates the account. Approval does not create a ticket-approval stage.
- **Relationships**: Belongs to User, Customer, and optional approving User.

### Department

- **Purpose**: Support grouping used for ticket categorization and Supervisor scope.
- **Fields**: `id`, `name`, `timestamps`.
- **Relationships**: Has many Tickets; belongs to many Users through `department_user`.
- **Validation**: Name unique; Admin alone manages Department creation, editing, deletion, and Supervisor-department assignments. Supervisors have read-only access to assigned departments; Agents see department information relevant to assigned tickets; Customers see only department information explicitly allowed for their tickets. Supervisor department assignments define the only permitted supervisory scope.

### Ticket

- **Purpose**: Core support request tracked through its lifecycle.
- **Fields**: `id`, `title`, `description`, `customer_id`, `department_id`, `status`, `priority`, `assignee_user_id` (nullable), `due_date`, `created_by_user_id`, `version`, `timestamps`.
- **Statuses**: `New`, `In Progress`, `Pending Response`, `Resolved`, `Closed`.
- **Priorities**: `Low`, `Medium`, `High`, `Urgent`.
- **Relationships**: Belongs to Customer, Department, assignee User, creator User; has many TicketComments, Attachments, and TicketActivities.
- **Creation rules**: Admin may create for any customer and department; Supervisor may create for any Active customer in assigned departments, including a customer with no prior tickets, using only minimum customer information and without creating or editing customer records or login accounts; Agent may create for existing Active customers with the new ticket unassigned and without assignment permission, always starting at `New`; Customer may create only for themselves.
- **Validation**: Title, description, customer, department, priority, and due date required; due date cannot be in the past; assignee must be an active Agent belonging to the ticket's department; customer-submitted tickets force `New`; staff submissions accept only `New` or `In Progress`; `In Progress` requires an assigned Agent both at creation and on a status change; undeclared status transitions, same-status changes, and Customer status changes are rejected; repeated concurrent writes must not silently discard accepted changes.
- **Concurrency**: `version` starts at 0. Assignment and status updates must receive the expected version, compare it inside a transaction using `lockForUpdate()` where appropriate, reject stale versions with a conflict message, and increment `version` only on success.

### TicketComment

- **Purpose**: Dated reply or internal note attributed to its author.
- **Fields**: `id`, `ticket_id`, `author_user_id`, `visibility`, `body`, `timestamps`.
- **Visibility enum**: `CustomerVisible`, `InternalNote`.
- **Relationships**: Belongs to Ticket and author User; has many Attachments.
- **Rules**: Customers may create only `CustomerVisible` replies on tickets they own; authorized staff may create both types; customers may read only `CustomerVisible` comments on their own tickets; internal note content must never appear in customer notifications, exports, history, or download responses.

### Attachment

- **Purpose**: File associated with a ticket or ticket comment.
- **Fields**: `id`, `ticket_id`, `ticket_comment_id` (nullable), `uploader_user_id`, `storage_key`, `original_name`, `mime_type`, `size_bytes`, `uploaded_at`, `timestamps`.
- **Relationships**: Belongs to Ticket, optional TicketComment, and uploader User.
- **Rules**: Every attachment records uploader and upload timestamp. Each file is limited to 10 MB. Allowed formats are JPEG, PNG, GIF, WebP, PDF, DOC, DOCX, XLS, XLSX, TXT, and CSV. Validate extension, MIME type, and file signature; reject SVG, archives, executables, and signature mismatches. Customers may upload directly to their own tickets when creating a ticket without a comment and when adding a customer-visible reply, and may view attachments on their own tickets uploaded by themselves or authorized staff. An attachment linked to a comment must satisfy the parent comment's visibility for the actor; attachments attached to internal notes are not exposed to Customers. Unsupported, empty, oversized, or unsafe files are rejected without creating a partial record. Direct download requests use object-level policy checks, including parent comment visibility, and return a neutral denial for out-of-scope ids.

### TicketActivity

- **Purpose**: Append-only audit record for ticket changes.
- **Fields**: `id`, `ticket_id`, `actor_user_id`, `event`, `before` (JSON), `after` (JSON), `created_at`.
- **Event catalog**: Ticket created, status changed, assignment changed, priority changed, and department changed. Additional structured audit events may be added when the specification requires them.
- **Relationships**: Belongs to Ticket and actor User.
- **Rules**: Every listed change appends an entry in the same transaction as the change. Corrections append new events; existing rows are not updated or deleted. Internal note bodies are not copied into audit payloads. Customers may read only creation and status-change events for their own tickets; assignment, priority, and department events are staff-only, and internal note bodies never enter history. Immutability is enforced by model-level guards that reject update/delete, no edit/delete UI, and database-level protection that rejects direct `UPDATE`/`DELETE`.

### Notification

- **Purpose**: In-app notification record using Laravel's notification storage.
- **Fields**: `id`, `type`, `notifiable_type`, `notifiable_id`, `data` (JSON), `read_at`, `timestamps`.
- **Recipient rules**: Assigned Agents receive assignment, status-change, and new customer-visible-reply notifications. A staff creator receives status-change notifications for a ticket they created. Relevant Supervisors receive ticket creation, status-change, and assignment-change notifications for their assigned departments. Admin can monitor system-level events through authorized dashboard/audit views and is not a routine per-ticket recipient solely because of the Admin role; the staff-creator status-change rule still applies when an Admin created the ticket. Customers receive only status-change and new customer-visible-reply notifications on their own tickets. The actor is never notified about their own action. No notification about an internal staff note or its content is generated. Both `database` and `mail` channels are delivered for customer events; staff notifications use in-app delivery. Mail delivery failure does not roll back the originating ticket operation.

### Report/Export Definition

- **Purpose**: Query definition used by dashboards, reports, and exports.
- **Fields**: `filters`, `authorized_scope`, `columns`, `format` (`CSV` or `XLSX`), `sort`, `page`/`chunk` metadata.
- **Persistence**: No dedicated table is required for this feature; definitions are represented as query DTOs built from authorized user context. Queued export files are stored privately and their downloads recheck authorization and scope.
- **Role matrix**: Admin exports all tickets, the customer directory/customer records, and system-wide reports; Supervisor exports only tickets and reports in assigned departments and has no customer-record export; Agent exports only assigned tickets and assigned-ticket reports; Customer exports only own tickets and customer-visible fields, with no report export. Customer exports never include internal notes, internal-note attachments, customer directory data, restricted staff fields, or another customer's data.
- **Rules**: Every definition must reuse the same authorized visibility predicates as list queries. Raw or query-builder SQL must compile the same scope. Empty authorized sets produce a valid header-only CSV or XLSX file. Free-text cells beginning with spreadsheet formula prefixes are sanitized.

## Reporting Metrics

- **Admin**: Total tickets, status counts, priority counts, unassigned tickets, overdue tickets, and staff workload/performance across the whole system.
- **Supervisor**: Open tickets, overdue tickets, and staff workload within assigned departments.
- **Agent**: Assigned, open, overdue, and resolved tickets assigned to that Agent.
- **Customer**: Own total, open, in-progress, resolved, and closed tickets.
- **Definitions**: Open means `New`, `In Progress`, or `Pending Response`. Overdue means the due date is before today and the status is not `Resolved` or `Closed`. Staff workload means Open assigned ticket counts by staff member. Staff performance means resolved or closed ticket counts by staff member. Every metric uses the same authorization scope as the relevant panel.

## Relationships and Aggregates

- A Customer has one CustomerAccount and one linked Customer-role User in the current project scope; that User has exactly one CustomerAccount. A Customer may have many Tickets.
- A Ticket belongs to exactly one Customer and one Department, may have one assignee, carries an optimistic `version`, and has an immutable activity stream.
- A TicketComment and Attachment always belong to a Ticket; an Attachment may also belong to one TicketComment.
- Supervisor ticket scope is derived from `department_user`; a Supervisor may view a full Customer record only when that Customer has at least one Ticket in the Supervisor's assigned departments. As an explicit first-ticket exception, a Supervisor may select any Active customer in an assigned department and see only minimum customer information for ticket creation, without creating or editing a Customer record or login account. Agent scope is derived from `ticket.assignee_user_id`; Customer scope is derived from `ticket.customer_id` through the customer's linked User.
- Dashboard and report aggregates are derived from the same scoped Ticket and Customer queries.

## State Transitions

The domain transition map is the single authority for allowed ticket status changes. Roles apply only within their visibility scope: Admin may act on any ticket; Supervisor may act only on tickets in assigned departments; Agent may act only on tickets assigned to that Agent; Customer has no status-transition permission. Within that scope, work progression from `New`, `In Progress`, and `Pending Response` belongs to the assigned Agent or an Admin, while closing and reopening from `Resolved` and `Closed` belong to the department's Supervisor or an Admin.

- **Initial state**: Customer-submitted tickets start at `New`; staff-submitted tickets start at `New`, or at `In Progress` only with an eligible assigned Agent; Agent-submitted tickets start at `New`; no separate Admin ticket approval step exists.
- **Assigned-Agent rule**: No ticket enters `In Progress` without an assigned Agent, whether at creation or through a status change, and whoever the actor is.
- **Agent resolution**: Agent may set an assigned ticket to `Resolved` without Supervisor approval when the transition map permits it.
- **Active workflow statuses**: `New`, `In Progress`, and `Pending Response`.
- **Reopening**: Only `Resolved` or `Closed` may be reopened, only by an Admin or the responsible department Supervisor, and only to `In Progress` or `Pending Response`. A ticket without an assigned Agent may be reopened only to `Pending Response`.
- **Audit requirement**: Every accepted status or assignment transition appends a TicketActivity entry with actor and timestamp.

| From | To | Allowed roles | Conditions |
|---|---|---|---|
| `New` | `In Progress` | Admin, Agent | Agent must be assigned to the ticket; ticket must have an assigned Agent, including for Admin |
| `New` | `Resolved` | Admin, Agent | Agent must be assigned to the ticket |
| `In Progress` | `Pending Response` | Admin, Agent | Agent must be assigned to the ticket |
| `In Progress` | `Resolved` | Admin, Agent | Agent must be assigned to the ticket |
| `Pending Response` | `In Progress` | Admin, Agent | Agent must be assigned to the ticket; ticket must have an assigned Agent, including for Admin |
| `Pending Response` | `Resolved` | Admin, Agent | Agent must be assigned to the ticket |
| `Resolved` | `Closed` | Admin, Supervisor | Ticket must be in scope; Agents cannot close |
| `Resolved` | `In Progress` | Admin, Supervisor | Reopening; ticket must be in scope; Agents cannot reopen; ticket must have an assigned Agent |
| `Resolved` | `Pending Response` | Admin, Supervisor | Reopening; ticket must be in scope; Agents cannot reopen; allowed without an assigned Agent |
| `Closed` | `In Progress` | Admin, Supervisor | Reopening; ticket must be in scope; Agents cannot reopen; ticket must have an assigned Agent |
| `Closed` | `Pending Response` | Admin, Supervisor | Reopening; ticket must be in scope; Agents cannot reopen; allowed without an assigned Agent |

Every source/target pair not listed above is rejected with an actionable validation message. Same-status writes, Customer status changes, changes to `In Progress` without an assigned Agent, and reopening to `New`, `Resolved`, `Closed`, or the current status are rejected.

## Concurrency and Immutable History

- **Optimistic lock**: Ticket assignment and status updates require an expected `version`; a transaction re-reads and locks the ticket row, compares the version, rejects stale writes with a conflict message, and increments the version only after success.
- **Atomic audit**: The accepted ticket change and its TicketActivity row are written in the same transaction.
- **History protection**: TicketActivity updates and deletes are rejected by model guards, no edit/delete UI is exposed, and database-level protection rejects direct `UPDATE`/`DELETE` on the history table. Corrections append new events.
- **No sensitive payloads**: Internal note bodies are never stored in or exposed through TicketActivity.

## Validation and Integrity Rules

- Required ticket fields: title, description, customer, department, priority, due date.
- Staff-created tickets start at New, or at In Progress only with an eligible assigned Agent; Pending Response, Resolved, and Closed are rejected at creation.
- Each user has exactly one application role; role changes replace the existing role. A Customer-role user is not converted directly to a staff role; staff access for the same person uses a separate staff User, preserving the Customer record, linked records, and ticket history.
- Each Customer has one CustomerAccount and one linked Customer-role User; `user_id` and `customer_id` are unique on CustomerAccount.
- Customer account status is Pending or Active only; self-registration cannot produce Active.
- `User.active` controls global login; `CustomerAccount.status` controls Customer Panel access and ticket submission; both must permit access.
- Customer role cannot be self-assigned by a registrant; the registration page is public and exempt from the Active-account panel gate.
- Admin alone creates and maintains Customer records, customer login accounts, and CustomerAccounts through the Admin Panel, except for the public Customer Panel Register flow; Supervisors and Agents cannot create or edit them.
- Admin alone manages departments and Supervisor-department assignments; Supervisors have read-only access.
- Agents cannot assign or reassign tickets; Admin and Supervisor assign only to an active Agent belonging to the ticket's department.
- Due dates cannot be in the past.
- Attachments are limited to 10 MB and the approved formats; extension, MIME type, and signature must agree; unsafe files are rejected before persistence.
- Comment-linked attachments must satisfy parent comment visibility for upload, view, and download; Customers cannot access internal-note attachments.
- Status and priority values are enum-backed; raw strings or unvalidated integers are invalid.
- Access denials reveal no record existence, including for attachments, history, reports, and exports.
- Stale ticket versions are rejected without overwriting the accepted change.

## Indexing Notes

- Unique indexes: `users.email`, `customers.contact_identity`, `customer_accounts.user_id`, `customer_accounts.customer_id`, `attachments.storage_key`, and one application-role assignment per `(model_type, model_id)` through the role-assignment pivot for the application guard.
- Foreign keys: ticket customer/department/assignee/creator; comment ticket/author; attachment ticket/comment/uploader; activity ticket/actor; customer account user/customer/approver.
- Query-support indexes: tickets by `department_id`, `assignee_user_id`, `status`, `customer_id`, and `due_date`; comments by `ticket_id` and `visibility`; attachments by `ticket_id`; activities by `ticket_id` and `created_at`; Laravel notifications by notifiable columns. No index is required for `tickets.version`, which is compared per row.
