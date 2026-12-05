# Customer ticket MCP - osTicket side (Tetrabyte, 2026-12)

`api/mcp-customer.php` (+ `include/mcp-customer/`) is the only door the customer-facing MCP server uses. NEW files only; nothing upstream is changed. It is inert until
`include/ost-mcp-customer.php` exists (copy `include/ost-mcp-customer.sample.php`; the real file is git-ignored because it holds the shared secret).

## What it does
POST JSON, signed (HMAC-SHA256 of `<timestamp>\n<sha256(body)>`, headers `X-MCP-Timestamp`, `X-MCP-Signature`, 60 s), from an allow-listed address only. Actions: `selftest`,
`resolve`, `list`, `get`, `reply`, `create`, `attachment`. The body names the customer by email address (already authenticated by the MCP server with Microsoft 365) and the
organisation id(s) allowed for that tenant (from the Tbyte Portal); the customer must belong to one of them.

## Rules enforced here (not in the caller)
* Visibility = osTicket's own portal rule (`Ticket::checkUserAccess`, and the same own / collaborator / organisation union as the portal's ticket list). A ticket the customer may
  not see answers exactly like one that does not exist.
* Only thread entries of type M (customer) and R (staff reply) are returned - never notes, never events. No assignee, department, SLA or internal fields.
* A reply is posted through `Ticket::postMessage` (the portal's own path): staff alerts, last-updated and reopen happen as for a portal reply; the ticket is left Open unless it is
  Closed-Locked (then refused). Every post ends with `[VIA MCP SERVER]`, added here after removing any copy sent by the caller. Repeat of the same text within 5 minutes refused.
* **Archive rule:** a ticket closed for more than `archive_days` (default 30) is archived: `get` still shows it (flagged `archived`), but a reply is refused with "open a new ticket and mention it" - it is never reopened. `list` has two scopes: `recent` (open + closed within the window) and `archive` (older). A new ticket may cite up to 5 earlier tickets the customer can see (`related_tickets`).
* Limits: 10,000 characters of text, 3 attachments / 10 MB, extension allow-list, 20 MB request.

## Deploy
Plesk -> Git -> Pull updates -> Deploy (as usual). Then place `include/ost-mcp-customer.php` (secret + allowed address), then call the `selftest` action once: it reports any osTicket class or
method this code relies on that is missing in the running version (no data is read).

## Tests
`php -n include/mcp-customer/tests/test_lib.php` (pure helpers: signature, footer, text and file rules). The osTicket-dependent code is exercised on a staging osTicket and a Tetrabyte test organisation.

## Switch off / roll back
Set `'disabled' => true` in `include/ost-mcp-customer.php` (immediate), or delete that file, or remove the three new paths. Nothing else depends on them.
