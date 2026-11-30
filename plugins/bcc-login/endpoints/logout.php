<?php

setcookie('wordpress_nocache', 'true');

/** backchannel logout */
$logout_token = $_POST['logout_token'] ?? '';
$client = bcc_login()->get_client();

if ( $logout_token && is_string( $logout_token ) )
{
    // OIDC backchannel logout. Retrieve session ID from logout_token.
    $logout_token_claims = BCC_Login_Token_Utility::get_token_claims( $logout_token );
    $sid = $logout_token_claims['sid'] ?? '';
    if ( ! empty( $sid ) && is_string( $sid ) ) {
        $client->end_session_by_sid( $sid );
    }

} else {
    // "Old" backchannel logout, based on state parameter
    $state = $_GET['state'] ?? '';
    if ( ! $state ) {
        $state = $_POST['state'] ?? '';
    }

    if ( ! empty( $state ) && is_string( $state ) ) {
        $client->end_session_by_state( $state );
    }
}


?>
