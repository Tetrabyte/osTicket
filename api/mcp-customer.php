<?php
/*
 * Tetrabyte customer ticket MCP (2026-12) - POST /api/mcp-customer.php
 *
 * The ONLY door the customer-facing MCP server (tickets-mcp.tbyte.com) uses to reach tickets. It does what the customer portal does for one signed-in customer - list/read the
 * tickets that customer may see, reply, open a ticket - by calling osTicket's OWN client-side code (the same visibility check the portal uses, the same reply path), so the rules
 * cannot drift from the portal's. A NEW self-contained file: nothing upstream is changed, and it does nothing at all until include/ost-mcp-customer.php exists (see lib/README).
 *
 * Trust: the caller must (1) come from an address on the allow-list in include/ost-mcp-customer.php and (2) sign the exact request body with the shared secret (HMAC-SHA256 of
 * "<timestamp>\n<sha256(body)>", headers X-MCP-Timestamp / X-MCP-Signature, valid for 60 seconds). The body names the customer by email address: the caller has ALREADY authenticated
 * that person with Microsoft 365; this file never sees a password or a token.
 *
 * Never returned: staff/internal notes, ticket events, who is assigned, department, SLA, internal fields, anything about another customer's tickets.
 * Every reply ends with the line [VIA MCP SERVER], added here (not by the caller), after removing any copy the caller sent.
 */
require 'api.inc.php';
require_once INCLUDE_DIR . 'mcp-customer/lib.php';
require_once INCLUDE_DIR . 'mcp-customer/actions.php';
McpCustomerApi::handle();
