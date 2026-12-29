<?php

header('Content-Type: text/html; charset=UTF-8');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path === '/page') {
    echo '<title>Site</title><h1>Public &amp; page</h1>';
    return;
}
if ($path === '/final') {
    echo '<title>Final title</title><h1>Final page</h1>';
    return;
}
if ($path === '/redirect') {
    header('Location: /final', true, 302);
    return;
}
if ($path === '/redirect-absolute') {
    header('Location: http://93.184.216.2/final', true, 301);
    return;
}
if ($path === '/two-hops') {
    header('Location: /redirect', true, 302);
    return;
}
if ($path === '/to-private') {
    header('Location: http://10.0.0.1/secret', true, 302);
    return;
}
if ($path === '/to-loopback') {
    header('Location: http://127.0.0.2/secret', true, 302);
    return;
}
if ($path === '/to-ipv6') {
    header('Location: http://[2606:4700:4700::1111]/secret', true, 302);
    return;
}
http_response_code(404);
echo '<title>Page not found</title>';
