# Authorization Contract

**Feature**: `001-support-ticket-system`  
**Source**: [spec.md](../spec.md), [data-model.md](../data-model.md)

## Purpose

Define the single authorization contract shared by panels, resources, actions, reports, dashboards, exports, notifications, history, and direct attachment downloads. This contract is the normative source for visibility predicates; UI state is never an authorization boundary.

## Roles and Panels

| Role | Panel | Panel Access Rule |
|---|---|---|
| Admin | Admin Panel | Admin role; full system access subject to security controls |
| Supervisor | Supervisor Panel | Supervisor role; access to assigned departments only |
| Agent | Agent Panel | Agent role; assigned tickets and required customer information only |
| Customer | Customer Panel | Customer role, active User, and Active CustomerAccount; own tickets only; public registration page exempt |

A user has exactly one application role; role assignment operations replace the existing role and reject zero or multiple application roles. Access is denied when no explicit grant exists. `User.active` controls global login; `CustomerAccount.status` controls Customer Panel access and ticket submission. Both must permit access. The public Customer Panel Register page is a pre-panel surface exempt from the Customer Panel gate.

## Visibility Predicates

- **Admin**: All tickets, customers, users, departments, reports, and activity records subject to security controls.
- **Supervisor**: Tickets where `department_id` is in the Supervisor's assigned departments. A full Customer record is visible only when that Customer has at least one ticket in those departments; customer details and reports derive from that same scoped ticket set. As an explicit exception, a Supervisor creating a ticket in an assigned department may select any Active customer, including one with no prior tickets, and see only minimum customer information.
- **Agent**: Tickets where `assignee_user_id` is the authenticated user, plus customer details required to handle those tickets. Unassigned tickets and tickets assigned to other users are denied. My Tickets applies the same assignment predicate.
- **Customer**: Tickets where the linked Customer record belongs to the authenticated user; comments restricted to `CustomerVisible`; attachments restricted to visible tickets and parent comments with customer-visible visibility; history limited to creation and status-change events on own tickets, with assignment, priority, and department changes reserved for staff and no internal note content; no staff panel access.

## Ticket Creation Matrix

| Actor | Customer | Department | Initial Assignee |
|---|---|---|---|
| Admin | Any customer | Any department | Optional eligible active Agent in the ticket's department; required when created as `In Progress` |
| Supervisor | Any Active customer in assigned departments, including one with no prior tickets; minimum information only | Assigned departments only | Optional eligible active Agent in the ticket's department; required when created as `In Progress` |
| Agent | Existing Active customer | Allowed by panel scope | None; new ticket remains unassigned and starts at `New` |
| Customer | Self only | Allowed selection from customer-visible departments | None |

Supervisor first-ticket creation is a lookup of an Active customer in an assigned department and does not create or edit a Customer record or login account; full Customer-record visibility still requires a ticket in the Supervisor's assigned departments.

## Assignment Matrix

| Actor | Assign/Reassign Permission | Eligible Assignees |
|---|---|---|
| Admin | Any ticket | Active Agent belonging to the ticket's department |
| Supervisor | Tickets in assigned departments | Active Agent belonging to the ticket's department and assigned departments |
| Agent | None | None |
| Customer | None | None |

Agents cannot assign or reassign tickets under any permission. Reassignment removes the previous assignee's access unless another grant applies.

## Department Management

| Actor | Create/Edit/Delete Department | Assign Supervisors | View Department |
|---|---|---|---|
| Admin | Yes | Yes | All |
| Supervisor | No | No | Assigned departments, read-only |
| Agent | No | No | Department information relevant to assigned tickets |
| Customer | No | No | Only department information explicitly allowed for own tickets |

A department cannot be deleted while it has any ticket, in any status, or while it is the only department of any Agent, active or inactive.

## Staff Role and Department Changes

Only an active Admin may change a user's role or departments.

| Action on an Agent | With open tickets | Without open tickets |
|---|---|---|
| Change to Supervisor | Denied | Allowed; memberships cleared |
| Change to Admin | Denied | Allowed; memberships cleared |
| Change to Customer | Denied | Allowed only with an already linked Pending or Active CustomerAccount; memberships cleared |
| Remove a department | Denied when any open ticket is in that department | Allowed when at least one department remains |

- Any actual role change to Admin or Customer clears department memberships, including from Supervisor. Assigning the role a user already has keeps them.
- Open means `New`, `In Progress`, or `Pending Response`. `Resolved` and `Closed` tickets never block these actions and keep their assignee and history.
- Through the Users page role field, creating a Customer or changing any staff user to Customer requires an already linked Pending or Active CustomerAccount. The role field never creates one, and the check and the change succeed or fail together.

## Customer Management

| Actor | Create/Edit Customer Record | Create/Edit Login Account | CustomerAccount Status | Profile Edit |
|---|---|---|---|---|
| Admin | Yes | Yes | Creates Pending or Active; activates Pending | N/A |
| Supervisor | No | No | No | No |
| Agent | No | No | No | No |
| Customer | No | No | No | Own explicitly permitted fields only |

Agents may search for existing Active customers only for ticket creation. Supervisors may select any Active customer in an assigned department for first-ticket creation using minimum customer information only; this does not create or edit a Customer record or login account. A Customer has one linked User login account and one CustomerAccount in the current project scope. The public Customer Panel Register flow is the only non-Admin customer creation path, and it always creates a Pending CustomerAccount.

## Status Transition Permissions

- The complete transition map is defined in [data-model.md](../data-model.md); no other edge is permitted.
- Admin may use every allowed transition on any ticket.
- Supervisor may close and reopen tickets (transitions from `Resolved` and `Closed`) only in assigned departments, and may not start, progress, or resolve tickets.
- Agent may use the allowed transitions from `New`, `In Progress`, and `Pending Response` only on tickets assigned to that Agent, and may not close or reopen. Agents may set `Resolved` without Supervisor approval.
- No actor, including Admin, may create a ticket as `In Progress` or move one to `In Progress` without an assigned Agent. An unassigned `Resolved` or `Closed` ticket may be reopened to `Pending Response` by an Admin or the department's Supervisor.
- Customer has no status-transition permission.
- Same-status writes, reopening to `New`, `Resolved`, `Closed`, or the current status, and direct creation in `Pending Response`, `Resolved`, or `Closed` are rejected.

## Export Authorization Matrix

| Export Surface | Admin | Supervisor | Agent | Customer |
|---|---|---|---|---|
| Ticket export | All tickets | Assigned departments only | Assigned tickets only | Own tickets, customer-visible fields only |
| Customer-list export (customer directory/customer records) | All customers; Admin only | Not available | Not available | Not available |
| Report export | System-wide reports | Assigned-department reports only | Assigned-ticket reports only | Not available |

Every export reuses the matching list/report scope, rechecks authorization on download, and contains headers only when empty. Only Admin exports the customer directory/customer records. Customer exports contain only own tickets and customer-visible fields; they never include internal notes, internal-note attachments, customer directory data, restricted staff fields, or another customer's data.

## Surface Rules

| Surface | Required Enforcement |
|---|---|
| Panel access | `canAccessPanel()` checks role plus active User and CustomerAccount status where applicable |
| Resource lists | Named global scope applied before filters, search, sorting, and pagination |
| Record view/edit | Policy ability checked against the same visibility predicate |
| Custom pages | Page access and My Tickets queries use the central access context |
| Dashboards/widgets | Widget access checked separately; widget data uses the scoped query and defined metrics |
| Reports/exports | Same scope and filters as authorized list queries; no scope removal; private files reauthorized on download |
| Direct downloads | Resolve attachment id through visible-ticket scope, then authorize `download` |
| Notifications | Recipient must match the notification matrix; actor is excluded; no internal note content |
| History | Read-only authorized view; no edit/delete surface; direct mutation rejected by model and database protection |
| Actions | Domain action preconditions call policy/scope predicates before mutation |

## Denial Semantics

- Denied access returns a clear authorization error for in-panel actions and a neutral not-found response for direct record/file requests.
- Denials reveal no record existence, title, customer identity, or file content.
- Failed mutations leave no partial state.
- Customer-role users cannot assign themselves a staff role.
- Agents cannot assign or reassign tickets.
- Supervisors and Agents cannot create or edit Customer records or customer login accounts.
- Stale ticket versions are rejected with an actionable conflict message rather than silently overwritten.

## Test Expectations

Authorization tests must cover role × panel, role × resource list/view/action, wrong-department Supervisor, Supervisor access to a customer with no scoped tickets, Supervisor first-ticket creation for an Active customer with no prior tickets, unassigned Agent, other-customer ticket, internal note, internal-note attachment, comment-less Customer ticket attachment, other-customer attachment, direct download, ticket creation and assignment matrices, Admin-only customer provisioning, Admin-only department management, status-transition permissions, Agent Resolved without Supervisor approval, one-role enforcement, public registration, Pending/Active and User.active gates, dashboard/report metrics, export authorization and private download, Admin-only customer-list export, Agent assigned-ticket report export, Customer export field exclusions, concurrency conflicts, immutable history, and My Tickets. Spatie permission cache must be reset in test setup.
