<?php

// JSON built from the ID token's claims: keep browsers from rendering it as HTML.
header( 'Content-Type: application/json; charset=utf-8' );
header( 'X-Content-Type-Options: nosniff' );
setcookie('wordpress_nocache', 'true');

$token = bcc_login()->get_client()->get_current_id_token();

if ( $token ) {
    $parts = explode( '.', $token );

    if ( count( $parts ) > 1 ) {
        $json_str = base64_decode(
            str_replace( // Because token is encoded in base64 URL (and not just base64).
                array( '-', '_' ),
                array( '+', '/' ),
                $parts[ 1 ]
            )
        );
        echo $json_str;
    }

} else {
    echo '{}';
}
?>
