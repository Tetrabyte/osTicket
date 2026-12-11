<?php
/*
 * Tetrabyte Portal staff door (2026-12) - POST /api/portal-staff.php
 *
 * The ONLY door the Tbyte Portal uses to WRITE to osTicket's contact data and sticky notes, to create a ticket for a ticket user (ticket_create), and to read the live contact card (user, organisation, notes and the four ticket
 * lists of scp/UserSearch.php). It exists so the portal can become the place staff work from (and UserSearch.php and the `notes` table can be retired) WITHOUT the portal ever
 * holding a database account that can write to osTicket: every write calls the same already-fixed code UserSearch.php uses (us_handle_update, notes_handle), so the validation
 * rules (phone characters, 4000-character notes, HTML allow-list, eight colours, expiry, "delete = expire") are identical wherever an edit is made.
 * A NEW self-contained file: nothing upstream is changed, and it does nothing at all until include/ost-portal-staff.php exists (see include/portal-staff/README.md).
 *
 * Trust: the caller must (1) come from an address on the allow-list in include/ost-portal-staff.php and (2) sign the exact request body with the shared secret (HMAC-SHA256 of
 * "<timestamp>\n<sha256(body)>", headers X-Portal-Timestamp / X-Portal-Signature, valid for 60 seconds). Every write names the acting portal user by email and is refused unless
 * that email belongs to an ACTIVE osTicket staff member (their id is recorded as the note's author). Reads need no actor.
 *
 * Actions (JSON body {"action": ...}): selftest, card, note_list, ticket_form (read); contact_update, note_add, note_edit, note_expire, user_create, ticket_create (write).
 * ticket_create runs osTicket's own staff path (Ticket::open) as the acting staff member: source Phone, assigned to that member, Alert All, the organisation's automatic collaborators
 * added by osTicket. Nothing else exists: no changes to existing tickets, no replies, no deletes.
 */
require 'api.inc.php';
require_once INCLUDE_DIR . 'portal-staff/actions.php';
PortalStaffApi::handle();
