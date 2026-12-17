# Tbyte Portal staff door - osTicket side (Tetrabyte, 2026-12)

`api/portal-staff.php` (+ `include/portal-staff/`) is the only door the Tbyte Portal uses to WRITE osTicket contact data and sticky notes, and to read the live contact card
(user, organisation, notes, the four ticket lists of `scp/UserSearch.php`). NEW files only; nothing upstream is changed. Inert until `include/ost-portal-staff.php` exists
(copy `include/ost-portal-staff.sample.php`; the real file is git-ignored because it holds the shared secret). Purpose: the portal becomes the place staff work from and
`scp/UserSearch.php` plus the `notes` table can be retired, WITHOUT giving the portal a database account that can write to osTicket.

## What it does
POST JSON, signed (HMAC-SHA256 of `<timestamp>\n<sha256(body)>`, headers `X-Portal-Timestamp`, `X-Portal-Signature`, 60 s), from an allow-listed address only.
* Read: `selftest`, `card` (`user_id` -> user, organisation, their notes, user open/closed and company open/closed tickets), `note_list` (all sticky notes, or `refs` = up to 50 `{type,id}`),
  `ticket_form` (`user_id`, optional `actor_email` -> everything the portal's new-ticket modal needs: the user, the organisation and the collaborators it adds automatically, help topics with the default
  "Request Support", selectable statuses (Closed only for staff who may close), subject/details limits, what the actor may do).
* Write (each names `actor_email`; refused unless it belongs to an ACTIVE osTicket staff member): `contact_update` (`target` user|org, `id`, `field` phone|notes, `value`),
  `note_add` (`type` u|c, `id`, `text`, `colour`, `expiry`), `note_edit` (`id_note`, `text`, `colour`, `expiry`, optional `base_changed` for a conflict check), `note_expire`.
* `ticket_create` (`user_id`, `topic_id`, `status_id`, `subject`, `message` plain text, or HTML when `message_format` is `html` (default `text`; HTML is size-capped and then purified by osTicket), optional `files` (<= 10 {name, data base64}; osTicket's own size and type rules apply, 15 MB in all with pictures), optional `ccs` (<= 20 ticket-user ids), optional `notice` all|user|none): osTicket's own staff path
  * **Internal note (2026-12-17):** optional `internal_note` (plain text, <= 20000 characters) is posted into the ticket AFTER it is created (title "Internal note", posted as the acting staff member, no alert). `files_target` chooses where `files` go: `ticket` (default, the old behaviour: the first message) or `note` (the internal note; with no note text a basic note titled and reading "Attachments" carries them). The answer then has `note` = `{ok, id, title, attachments}` or `{ok:false, error}`: the ticket already exists, so a failed note is reported, never thrown. Pictures pasted into an HTML message stay inline on the message either way.
  (`Ticket::open`) as the acting staff member - source Phone, assigned to that member, notice Alert All (default), signature "mine", the organisation's automatic collaborators added by osTicket,
  department/SLA/due date/priority left to the help topic and system defaults. The caller cannot set source, assignee, team or department. The text is shown literally (escaped twice, see
  `psd_text_to_html`). Tests: `php include/portal-staff/tests/test_lib.php` (helpers) and the staging end-to-end script.
* Nothing else: no changes to existing tickets, no replies, no deletes.

## Rules enforced here (not in the caller)
Writes call the SAME code as `scp/UserSearch.php`: `us_handle_update()` (updates BOTH the cdata table and the real `ost_form_entry_values`; phone = digits/space/+()- max 30, +44 -> 0;
notes = allow-listed HTML, max 4000) and `notes_handle()` (max 2000 characters, eight colours, YYYY-MM-DD expiry, "delete" = expire a year ago). Prepared statements throughout.

## Deploy / tests
Plesk -> Git -> Pull + Deploy (auto on push). Then create `include/ost-portal-staff.php` (secret >= 32 chars, `allowed_ips` = the portal server) and call `selftest` once.
`php -n include/portal-staff/tests/test_lib.php` (signature, ids, request shapes checked against the real notes/usersearch libraries). The osTicket-dependent code is exercised on a staging osTicket.
