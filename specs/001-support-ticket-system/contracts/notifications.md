# Notification Contract

**Feature**: `001-support-ticket-system`  
**Source**: [spec.md](../spec.md), [data-model.md](../data-model.md), [ticket-actions.md](./ticket-actions.md)

## Purpose

Define which ticket events produce notifications, who receives them, and what those notifications may contain. Staff recipients are derived from tickets assigned to or created by the staff user, the ticket's department, and the event's approved recipient rules.

## Notification Matrix

| Domain Event | Recipients | Channels | Content Guard |
|---|---|---|---|
| TicketCreated | Relevant Supervisors for the ticket's department | `database` | Ticket id, department, priority, creator; no internal note content |
| TicketAssigned | New assignee Agent; relevant Supervisors for the ticket's department | `database` | Ticket id and assignee; actor excluded |
| TicketStatusChanged on a ticket assigned to or created by a staff user | Assigned Agent; staff creator; relevant Supervisors | `database` | Ticket id and status; actor excluded; no internal note content |
| TicketStatusChanged on the customer's own ticket | Owning Customer | `database`, `mail` | Ticket id and status only; actor excluded |
| CustomerVisibleReplyAdded on the customer's own ticket | Assigned Agent; owning Customer | `database` for staff, `database` and `mail` for Customer | Ticket id, reply author, reply timestamp; no staff-only content |
| InternalNote added | None | None | No notification and no content disclosure |
| System-level event | Admin monitoring views | Not a routine notification | Admin may inspect authorized dashboard/audit views |

A user may receive at most one notification for a given event. The actor who performed the action is always excluded from that action's notification recipients. Admin is not added solely because of the Admin role; the staff-creator rule still applies when an Admin created the ticket.

## Ordering and Failure

- Notifications are dispatched from domain events after the originating transaction commits.
- Delivery is queued; mail failure must not roll back the ticket operation.
- In-app notification rows use Laravel's notification storage and expose read state.
- Local mail delivery is inspected through Mailpit; external providers beyond email are out of scope.

## Authorization

- Recipient must match the event matrix and the recipient's current ticket/panel visibility.
- Customer notifications use the same ownership predicate as customer ticket visibility.
- Supervisor notifications are limited to tickets in assigned departments.
- Internal note bodies, attachment contents, and other customers' data must never enter notification payloads.
- Admin monitoring does not broaden per-ticket notification recipients.

## Test Expectations

- Status changes and customer-visible replies produce the expected staff and customer notifications.
- A staff creator is notified about status changes on a created ticket when they are not the actor.
- Ticket creation, assignment, and status changes notify relevant Supervisors for assigned departments.
- Customer status changes and customer-visible replies produce both database and mail notifications.
- Internal note produces no notification for any recipient and no customer-visible payload.
- Actors never receive notifications for their own actions.
- Other-customer or wrong-department events never notify the wrong user.
- `Notification::fake()` assertions verify channels, recipient, actor exclusion, and absence of forbidden content.
- A queued mail failure leaves the ticket mutation committed.
