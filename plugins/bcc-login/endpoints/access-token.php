<?php

// A bare token, not HTML: keep browsers from rendering it.
header( 'Content-Type: text/plain; charset=utf-8' );
header( 'X-Content-Type-Options: nosniff' );

$token = bcc_login()->get_client()->get_current_access_token();

if ( '' !== $token ) {
    setcookie('wordpress_nocache', 'true');
}

echo $token;

?>
