<?php

// A bare token, not HTML: keep browsers from rendering it.
header( 'Content-Type: text/plain; charset=utf-8' );
header( 'X-Content-Type-Options: nosniff' );

$token = bcc_login()->get_client()->get_current_access_token();

// Only the member's own browser may keep the token, and only at the address the widgets get for it: any other
// request, and an empty answer, is never kept.
$max_age = bcc_login()->get_client()->get_access_token_max_age( $_GET['v'] ?? '' );
header_remove( 'Expires' );
header_remove( 'Pragma' );
header( 'Cache-Control: ' . ( $max_age > 0 ? "private, max-age={$max_age}" : 'no-store, private' ) );

if ( '' !== $token ) {
    setcookie('wordpress_nocache', 'true');
}

echo $token;

?>
