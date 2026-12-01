<?php

// A bare token, not HTML: keep browsers from rendering it.
header( 'Content-Type: text/plain; charset=utf-8' );
header( 'X-Content-Type-Options: nosniff' );
setcookie('wordpress_nocache', 'true');
$token = bcc_login()->get_client()->get_current_id_token();

echo $token;

?>
