<?php

setcookie('wordpress_nocache', 'true');

// OIDC Back-Channel Logout: 200 if the sessions are ended (or there were none), 400 if the request can't be
// handled or the logout failed, so login.bcc.no doesn't take it as done.
header( 'Cache-Control: no-cache, no-store' );

/** backchannel logout */
$logout_token = $_POST['logout_token'] ?? '';
$client = bcc_login()->get_client();
$ended = false;

if ( $logout_token && is_string( $logout_token ) )
{
    // OIDC backchannel logout. Retrieve session ID from logout_token.
    $logout_token_claims = BCC_Login_Token_Utility::get_token_claims( $logout_token );
    $sid = $logout_token_claims['sid'] ?? '';
    if ( ! empty( $sid ) && is_string( $sid ) ) {
        $ended = $client->end_session_by_sid( $sid );
    }

} else {
    // "Old" backchannel logout, based on state parameter
    $state = $_GET['state'] ?? '';
    if ( ! $state ) {
        $state = $_POST['state'] ?? '';
    }

    if ( ! empty( $state ) && is_string( $state ) ) {
        $ended = $client->end_session_by_state( $state );
    }
}

status_header( $ended ? 200 : 400 );

?>
