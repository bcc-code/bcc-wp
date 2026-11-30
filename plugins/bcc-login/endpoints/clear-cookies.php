<?php

setcookie('wordpress_nocache', 'true');

// Also delete the session's tokens: without the login cookie they couldn't be read anymore anyway.
bcc_login()->get_client()->end_login();

if ( isset( $_SERVER['HTTP_COOKIE'] ) ) {
    $cookies = explode( ';', $_SERVER['HTTP_COOKIE'] );
    foreach( $cookies as $cookie ) {
        $parts = explode( '=', $cookie );
        $name = trim( $parts[ 0 ] );
        setcookie( $name, '', time() - 1000 );
        setcookie( $name, '', time() - 1000, '/' );
    }
}

$refresh_login_url = '/';

header( 'Location: ' . $refresh_login_url );

?>
