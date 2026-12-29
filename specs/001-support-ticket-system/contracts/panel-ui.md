# Panel UI Contract

**Feature**: `001-support-ticket-system`  
**Source**: [spec.md](../spec.md), [data-model.md](../data-model.md), [authorization.md](./authorization.md)

## Purpose

Describe user-facing panel behavior and ownership. UI filtering mirrors server authorization but never replaces it. The four panels share models, relationships, domain actions, policies, scopes, events, and notifications; they do not duplicate business rules.

## Panel Surfaces

| Panel | Primary Surfaces | Scope |
|---|---|---|
| Admin Panel | User/role management, customer records and login provisioning, departments and Supervisor assignments, all tickets, system reports, all authorized exports, system dashboard | Full system subject to security controls |
| Supervisor Panel | Department-scoped tickets, read-only scoped customers (with first-ticket selection of any Active customer in assigned departments), read-only assigned departments, assignment, assigned-department reports, scoped ticket/report exports, department dashboard | Assigned departments only; no customer-record creation or editing |
| Agent Panel | Assigned tickets, My Tickets custom page, comments, attachments, allowed status changes, assigned-ticket reports and exports, assigned-ticket dashboard | Assigned tickets and required customer details; no assignment or customer/department management |
| Customer Panel | Public pre-panel Register page, own tickets, own permitted profile fields, customer-visible replies, direct own-ticket attachments, notifications, own-ticket exports, own dashboard | Active User plus Active CustomerAccount; own tickets and customer-visible fields only; no customer records or internal notes |

## Panel Ownership Matrix

| Capability | Admin Panel | Supervisor Panel | Agent Panel | Customer Panel |
|---|---|---|---|---|
| Users and roles | Manage | None | None | None |
| Customer records and login accounts | Manage all | Read-only, scoped; may select any Active customer in assigned departments for first-ticket creation only; no create/edit | Lookup Active customers for ticket creation | Own permitted profile fields only; no customer records |
| Departments and Supervisor assignments | Manage | Read-only, assigned | View on assigned tickets | View only when allowed for own ticket |
| Tickets | All | Assigned departments | Assigned only | Own only |
| Assignment/reassignment | Any eligible department | Assigned departments only | None | None |
| Status changes | All allowed transitions | Close and reopen in scope | Start, progress, and resolve assigned tickets; no closing or reopening | None |
| History | View | View in scope | View on assigned tickets | Own creation/status history only; no staff-only events or internal note content |
| Reports | System-wide reports | Assigned-department reports | Assigned-ticket reports | None |
| Exports | All tickets, customer directory/customer records, system-wide reports | Scoped tickets and assigned-department reports only; no customer records | Assigned tickets and assigned-ticket reports only; no customer lists | Own tickets and customer-visible fields only; no internal notes or customer records |
| Notifications | System-level monitoring | Department events | Assignment, status, replies | Own status and replies |

## Customer Panel Rules

- The Register page is a public pre-panel surface exposed by the Customer Panel and is exempt from the Active-account panel gate.
- Register page creates one Customer, one Customer-role User, and one Pending CustomerAccount; it cannot assign a staff role.
- Pending CustomerAccounts cannot access the authenticated Customer Panel or submit tickets until an Admin activates them, even when the linked User can authenticate.
- Active CustomerAccounts can access the Customer Panel and submit tickets only when the linked User is active; new tickets start `New` with no separate approval step.
- The ticket view shows only customer-visible replies and permitted attachments whose parent comment visibility allows access. Customers may attach files directly when creating a ticket without a comment and when adding a customer-visible reply.
- Internal staff notes, internal-note attachments, and their content are never displayed or referenced.
- Customers may edit only explicitly permitted profile fields; role, active state, CustomerAccount status, and linked Customer identity are not self-editable.
- Customer ticket exports contain only own tickets and customer-visible fields.

## Staff Panel Rules

- Admin alone creates and maintains Customer records, customer login accounts, and CustomerAccounts through the Admin Panel; the sole exception is the public Customer Panel Register flow, which always creates a Pending CustomerAccount.
- Admin alone creates, edits, deletes departments and assigns Supervisors; Supervisor department views are read-only.
- Admin and Supervisor may assign tickets only to active Agents in the ticket's department; Agents never see assignment controls.
- Agents may set assigned tickets to `Resolved` without Supervisor approval when the transition map permits; Agents cannot close or reopen tickets.
- Admin and Supervisor create forms require an assignee when the status is `In Progress`; the Agent create form offers `New` only. Status controls offer only the changes the user can make, and never `In Progress` on an unassigned ticket.
- Supervisors and Agents cannot create or edit Customer records or customer login accounts.
- Only the Admin Panel exposes customer directory/customer-record exports. Report exports are system-wide for Admin, assigned-department for Supervisor, and assigned-ticket for Agent; Customer has no report export. No panel exposes internal notes in customer exports.

## Dashboards

- **Admin**: total tickets, status counts, priority counts, unassigned tickets, overdue tickets, staff workload, and staff resolved/closed performance across the system.
- **Supervisor**: open tickets, overdue tickets, and staff workload within assigned departments.
- **Agent**: assigned, open, overdue, and resolved tickets.
- **Customer**: own total, open, in-progress, resolved, and closed tickets.
- **Definitions**: Open means New, In Progress, or Pending Response. Overdue means due date before today and not Resolved or Closed. Workload means Open assigned ticket counts by staff member; performance means resolved or closed ticket counts by staff member.

## History and Concurrency UI

- Ticket history is read-only in every panel; no edit or delete controls are rendered, and direct mutation attempts are rejected server-side.
- Assignment and status forms carry the expected ticket version. A stale submission shows an actionable conflict message and refreshes the ticket data.
- Hidden navigation, disabled buttons, or client-side filters are never authorization boundaries.

## Interaction Rules

- Navigation visibility is not authorization; every page, action, widget, relation manager, and download rechecks server policy.
- Livewire-powered components re-resolve records through the scoped query on each request.
- Validation errors identify the affected field and required correction.
- Denied actions return a clear error in-panel and neutral denial for direct record/file URLs.
- Attachment uploads show the 10 MB limit and allowed formats before submission.

## Test Expectations

- Each panel exposes only authorized pages, actions, widgets, exports, and dashboards.
- Guests can register through the public Customer Panel Register page but cannot select a staff role.
- Customers cannot reach staff panels, internal notes, internal-note attachments, other-customer tickets, or other-customer attachments.
- My Tickets matches the signed-in Agent's assignments.
- Customers can attach files directly during ticket creation without a comment and on customer-visible replies, with uploader and timestamp recorded.
- Supervisor first-ticket creation can select an Active customer with no prior tickets in an assigned department without creating or editing a customer record.
- Exports follow the role matrix: Admin-only customer records, Agent assigned-ticket reports, and no customer internal notes or restricted fields.
- Pending CustomerAccounts and inactive Users cannot access the Customer Panel or submit tickets.
- Status actions obey the complete transition map and role permissions, including Agent resolution without Supervisor approval, Agent close and reopen denial, Supervisor limits to closing and reopening, and the assigned-Agent requirement for `In Progress`.
- Customer-visible reply and status notifications appear in the Customer Panel; staff notifications appear only for authorized recipients and never for the actor.
- Attachment uploads enforce size, format, MIME, and signature rules.
- Assignment and status conflicts show a conflict message rather than overwriting accepted data.
- History has no edit/delete affordance and direct mutation is rejected.
