<?php
/*********************************************************************
    User Search has moved to the Tbyte Portal (Ashley, 2026-12-08): its home page now does what scp/UserSearch.php did (phone search, one contact, sticky notes, the ticket lists)
    inside the Omnisearch box. A GET of scp/UserSearch.php is sent to the matching portal address, before anything else runs - no staff login is asked for here, the portal asks for its own.

        UserSearch.php?UserId=35           ->  https://portal.remoteit.co.uk/home/index.php?userid=35
        UserSearch.php?tel=02037587000     ->  https://portal.remoteit.co.uk/home/index.php?tel=02037587000
        UserSearch.php?keyword=<text>      ->  https://portal.remoteit.co.uk/home/index.php?keyword=<text>     (every ticket user it matches)
        UserSearch.php  (anything else)    ->  https://portal.remoteit.co.uk/home/index.php

    The old page's own order is kept: UserId first, then keyword, then tel. Only GET and HEAD are redirected: a form posted from a page that was already open still reaches the old
    handler, which ends with a GET back to the old page, which is redirected here. ?legacy=1 opens the old page as it was (to undo this for good, remove the hook from scp/UserSearch.php).
    Everything is rebuilt from the values - nothing from the request is copied into the address except a number or an encoded string, and the host is fixed.
**********************************************************************/
if (!defined('TBYTE_PORTAL_HOME_URL')) {
    define('TBYTE_PORTAL_HOME_URL', 'https://portal.remoteit.co.uk/home/index.php');
}

/** The portal address a request for scp/UserSearch.php goes to, or null when the old page should run (not a GET/HEAD, or ?legacy=1). $get is $_GET. */
function usersearch_portal_target(array $get, $method) {
    $method = strtoupper((string) $method);
    if ($method !== 'GET' && $method !== 'HEAD') {
        return null;
    }
    if (isset($get['legacy']) && $get['legacy'] === '1') {
        return null;
    }
    $text = function ($key, $max) use ($get) {
        return (isset($get[$key]) && is_string($get[$key])) ? substr(trim($get[$key]), 0, $max) : '';
    };
    foreach (['UserId', 'userid'] as $key) {
        $id = (int) $text($key, 10);
        if ($id > 0) {
            return TBYTE_PORTAL_HOME_URL . '?userid=' . $id;
        }
    }
    $keyword = $text('keyword', 200);
    if ($keyword !== '') {
        return TBYTE_PORTAL_HOME_URL . '?keyword=' . rawurlencode($keyword);
    }
    $tel = $text('tel', 40);
    if ($tel !== '') {
        return TBYTE_PORTAL_HOME_URL . '?tel=' . rawurlencode($tel);
    }
    return TBYTE_PORTAL_HOME_URL;
}

/** Send the browser to the portal and stop, unless the old page should run. Call it before anything else on the page. */
function usersearch_redirect_to_portal() {
    $target = usersearch_portal_target($_GET, isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET');
    if ($target === null) {
        return;
    }
    header('Cache-Control: no-store');
    header('Location: ' . $target, true, 302);   // 302, not 301: a permanent redirect is remembered by browsers for good, which would make this hard to undo
    exit;
}
