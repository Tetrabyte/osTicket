<?php
/*
 * Tetrabyte "reopened ticket auto re-close" (2026-12) - POST /api/mcp-reclose.php
 *
 * WHY THIS EXISTS: closing a ticket in the staff panel makes the CLOSING agent the ticket's agent (Ticket::setStatus: `if ($thisstaff && $set_closing_agent) $this->staff = $thisstaff;`),
 * and a later customer reply then re-assigns the ticket to that closing agent. For the automation account that would take tickets away from the staff who own them. The panel cannot turn
 * that off; this endpoint calls osTicket's OWN Ticket::setStatus() with $set_closing_agent = false, so the agent and team are left exactly as they were.
 *
 * It does ONE thing: re-close a ticket that a customer's thank-you / auto-reply / reaction reopened - post the fixed internal note, then set the status Closed. It cannot assign, release,
 * transfer, reply, delete or edit anything. A NEW self-contained file: nothing upstream is changed, and it does nothing at all until include/ost-mcp-reclose.php exists (see
 * include/ost-mcp-reclose.sample.php).
 *
 * Trust: the caller must (1) come from an address on the allow-list and (2) sign the exact request body with the shared secret (HMAC-SHA256 over "<timestamp>\n<sha256(body)>", headers
 * X-MCP-Timestamp / X-MCP-Signature, valid for 60 seconds). The caller also sends the agent / team / department it saw; if the ticket no longer matches, a person has acted and nothing is done.
 */
require 'api.inc.php';
require_once INCLUDE_DIR . 'mcp-reclose/lib.php';
require_once INCLUDE_DIR . 'mcp-reclose/actions.php';
McpRecloseApi::handle();
