<?php
/*
 * Customer ticket MCP - settings. COPY to include/ost-mcp-customer.php (that file is git-ignored and holds the shared secret) and fill in.
 * Without include/ost-mcp-customer.php, api/mcp-customer.php answers 403 to everyone. Set 'disabled' => true to switch the whole thing off at once.
 */
return array(
    'secret'      => 'REPLACE_WITH_THE_SHARED_SECRET_(AT_LEAST_32_CHARACTERS)',
    'allowed_ips' => array('212.221.212.138'),          // the customer MCP server's public address; change when it moves to Azure
    'disabled'    => false,
    // A reply puts any status back to Open EXCEPT these (the ticket is refused with "closed and locked, open a new ticket"):
    'locked_status_ids'   => array(10),
    'locked_status_names' => array('Closed-Locked'),
    // Tickets closed for longer than this many days are ARCHIVED: customers can read and reference them but never reply to or reopen them (search shows them separately):
    'archive_days' => 30,
    // Statuses meaning "waiting for the customer" (shown as waiting_on = customer):
    'customer_wait_status_names' => array('Awaiting Customer'),
    // New tickets opened through the MCP (leave unset to use osTicket's defaults): help topic id and department id.
    // 'create_topic_id' => 0, 'create_dept_id' => 0,
    // Attachment extensions accepted from customers (the MCP server also scans every file for malware):
    // 'allowed_extensions' => array('pdf','png','jpg','jpeg','gif','txt','csv','doc','docx','xls','xlsx','ppt','pptx','msg','eml','zip'),
);
