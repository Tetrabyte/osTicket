<?php
/*
 * Reopened-ticket auto re-close - settings. COPY to include/ost-mcp-reclose.php (that file is git-ignored and holds the shared secret) and fill in.
 * Without include/ost-mcp-reclose.php, api/mcp-reclose.php answers 403 to everyone. Set 'disabled' => true to switch it off at once.
 */
return array(
    'secret'         => 'REPLACE_WITH_THE_SHARED_SECRET_(AT_LEAST_32_CHARACTERS)',
    'allowed_ips'    => array('212.221.212.138'),     // the osticket-mcp server's public address (the home egress); change when it moves
    'disabled'       => false,
    'note_staff_id'  => 28,                           // the ClaudeAI staff account: author of the internal note
    'closed_status_id' => 3,                          // the plain "Closed" status (not Closed-Locked)
);
