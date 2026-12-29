# Ticket Action Contracts

**Feature**: `001-support-ticket-system`  
**Source**: [spec.md](../spec.md), [data-model.md](../data-model.md)

## Purpose

Define inputs, preconditions, outputs, and side effects for shared domain actions. Filament pages and resources may call these actions but must not duplicate their rules.

## CreateTicket

- **Input**: title, description, customer id, department id, priority, due date, optional initial status, optional assignee, actor.
- **Preconditions**: Actor is authorized to create tickets; customer, department, and optional assignee satisfy the creation matrix in [authorization.md](./authorization.md); a Supervisor may create for any Active customer in an assigned department, including one with no prior tickets, using only minimum customer information, and cannot create or edit customer records or login accounts; required fields valid; due date not in the past; initial status is `New` for Customers and `New` or `In Progress` for staff; optional assignee is an active Agent in the ticket's department and is required when the initial status is `In Progress`. Only Admin and Supervisor may set an initial assignee. Agent-created tickets remain unassigned and therefore start at `New`.
- **Output**: Persisted Ticket with `version = 0`. Customer submissions force status `New`; staff submissions reject `Pending Response`, `Resolved`, and `Closed`.
- **Side effects**: Immutable creation activity; assignment notification when an assignee is set; relevant Supervisor notification for ticket creation.
- **Invariants**: No separate Admin ticket approval for customer submissions; Customer creates only for self; Agent cannot assign; Supervisor cannot create outside assigned departments; Supervisor first-ticket creation does not create or edit customer records or login accounts; creation cannot bypass initial-status rules; no ticket is created as `In Progress` without an eligible assigned Agent, for any role.

## AssignTicket

- **Input**: ticket id, assignee user id or null, expected version, actor.
- **Preconditions**: Actor is Admin or Supervisor; Actor is authorized for the ticket and assignment action; Supervisor assignment stays within assigned departments; assignee is an active Agent belonging to the ticket's department; expected version matches the stored ticket version inside the transaction.
- **Output**: Updated Ticket assignee and incremented version.
- **Side effects**: Immutable assignment activity with actor and timestamp; assignment notification to the new assignee unless the actor is the assignee.
- **Invariants**: Agents cannot assign or reassign; stale versions are rejected with an actionable conflict message; reassignment removes prior assignee access according to the authorization contract; the accepted change and history commit atomically.

## ChangeTicketStatus

- **Input**: ticket id, target status, expected version, actor.
- **Preconditions**: Actor is Admin, Supervisor, or Agent; ticket is in the actor's visibility scope; target is one of the five declared statuses; source/target pair is listed in the domain transition map; role-specific permissions in authorization.md are satisfied; reopening rules respected; the ticket has an assigned Agent when the target is `In Progress`; expected version matches the stored ticket version inside the transaction.
- **Output**: Updated Ticket status and incremented version.
- **Side effects**: Immutable status activity with before/after; domain events for staff and customer status notifications.
- **Invariants**: Customers cannot change status; only the assigned Agent or an Admin may start, progress, or resolve; only the department's Supervisor or an Admin may close or reopen; Agent may set `Resolved` without Supervisor approval; no unassigned ticket enters `In Progress`, for any role; same-status writes, undeclared transitions, unscoped tickets, and stale versions are rejected; concurrent updates never silently discard an accepted change.

## AddTicketReply

- **Input**: ticket id, body, optional attachments, actor.
- **Preconditions**: Actor authorized for the ticket; Customer actor owns the ticket and has an active User plus Active CustomerAccount; visibility is `CustomerVisible`.
- **Output**: Persisted TicketComment with `CustomerVisible` visibility.
- **Side effects**: Comment attributed to actor and timestamped; domain event for customer-visible reply notification to the assigned Agent and owning Customer, excluding the actor.
- **Invariants**: Customer replies never become internal notes; internal note content never enters customer notifications or exports.

## AddInternalNote

- **Input**: ticket id, body, optional attachments, authorized staff actor.
- **Preconditions**: Actor is authorized staff; Customers are never authorized.
- **Output**: Persisted TicketComment with `InternalNote` visibility.
- **Side effects**: Comment attributed to actor and timestamped.
- **Invariants**: No notification to any recipient; no customer read path; no internal note body in notification, history, export, or download payloads.

## AddAttachment

- **Input**: file, ticket id, optional comment id, actor.
- **Preconditions**: Actor authorized for ticket; when comment id is present, actor authorized for that comment and its visibility permits the action; Customer uploads must be on the Customer's own ticket, either directly on the ticket when creating a ticket without a comment or on a `CustomerVisible` reply; file extension is in the allowed list; MIME type and file signature match an allowed format; file is nonempty; file size is 10 MB or less. Allowed formats are JPEG, PNG, GIF, WebP, PDF, DOC, DOCX, XLS, XLSX, TXT, and CSV. SVG, archives, executables, and signature mismatches are rejected.
- **Output**: Persisted Attachment metadata and stored private file.
- **Side effects**: Uploader and `uploaded_at` recorded.
- **Invariants**: Invalid files create no partial record; Customers may attach directly to their own tickets without a comment; Customers cannot attach files to internal notes; attachment visibility follows parent ticket/comment; no public direct file URL.

## RegisterCustomer

- **Input**: customer identity and contact details, credentials.
- **Preconditions**: Public unauthenticated request on the Customer Panel Register page; unique contact identity; valid required fields; registrant cannot select a staff role.
- **Output**: One Customer, one Customer-role User with `active = true`, and one linked Pending CustomerAccount.
- **Side effects**: Pending account ready for Admin approval.
- **Invariants**: Self-registration never yields Active status, Customer Panel access, or ticket submission; each Customer has one linked User and one CustomerAccount.

## CreateCustomerAccount

- **Input**: customer identity and contact details, credentials, selected status (`Pending` or `Active`), actor.
- **Preconditions**: Actor is an active Admin; Customer contact identity is unique; User email is unique; selected status is Pending or Active.
- **Output**: One Customer, one Customer-role User, and one linked CustomerAccount with the selected status.
- **Side effects**: Active accounts can access the Customer Panel and submit tickets when the User is active; Pending accounts require later Admin activation.
- **Invariants**: Only Admin may provision customers; Supervisors and Agents cannot create Customer records or login accounts; one Customer has one User and one CustomerAccount; provisioning is consistent and transactional.

## ApproveCustomerAccount

- **Input**: customer account id, actor.
- **Preconditions**: Actor is an active Admin; account links to exactly one Customer-role User and one Customer; account is Pending; CustomerAccount uniqueness is preserved.
- **Output**: CustomerAccount status becomes Active with approver and timestamp.
- **Side effects**: Active status permits Customer Panel access and ticket submission when the User is also active.
- **Invariants**: Account approval does not create a ticket-approval stage; Pending accounts remain outside the Customer Panel; approval cannot bypass the User.active gate.

## UpdateCustomerProfile

- **Input**: customer account id or authenticated customer context, permitted profile fields, actor.
- **Preconditions**: Actor is the authenticated Customer; fields are on the explicit Customer Panel profile allowlist; new values are valid.
- **Output**: Updated permitted Customer/User profile fields.
- **Side effects**: Profile changes are attributed to the authenticated Customer.
- **Invariants**: Customers cannot change their role, `User.active`, `CustomerAccount.status`, linked Customer identity, or any staff-managed field; Supervisors and Agents cannot use this action to edit customers.

## Admin Customer Maintenance

- **Input**: customer record fields, optional linked profile fields, actor.
- **Preconditions**: Actor is an active Admin; edits preserve the one-Customer/one-User/one-CustomerAccount relationship.
- **Output**: Updated Customer or linked account details.
- **Side effects**: Admin-managed changes do not grant customer access beyond the existing User.active and CustomerAccount.status gates.
- **Invariants**: Supervisors and Agents cannot create or edit Customer records or customer login accounts; Admin customer maintenance never duplicates the linked User or CustomerAccount.
