<?php
/*
 * Tbyte Portal staff door - settings. COPY to include/ost-portal-staff.php (that file is git-ignored and holds the shared secret) and fill in.
 * Without include/ost-portal-staff.php, api/portal-staff.php answers 403 to everyone. Set 'disabled' => true to switch the whole thing off at once.
 * The same secret goes into the portal's .env as PORTAL_STAFF_API_SECRET (and PORTAL_STAFF_API_URL = https://tickets.remoteit.co.uk/api/portal-staff.php).
 */
return array(
    'secret'      => 'REPLACE_WITH_THE_SHARED_SECRET_(AT_LEAST_32_CHARACTERS)',
    'allowed_ips' => array('87.106.101.249'),          // the portal's own server (plesk9) - the address its requests to this site come from
    'disabled'    => false,
);
