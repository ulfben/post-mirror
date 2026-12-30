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
if ($path === '/to-link-local') {
    header('Location: http://169.254.169.254/latest', true, 302);
    return;
}
if ($path === '/to-403') {
    header('Location: /forbidden', true, 302);
    return;
}
if ($path === '/forbidden') {
    http_response_code(403);
    echo '<title>Forbidden</title>';
    return;
}
if ($path === '/to-slow') {
    header('Location: /slow', true, 302);
    return;
}
if ($path === '/slow') {
    usleep(1500000);
    echo '<title>Slow title</title><h1>Slow page</h1>';
    return;
}
if ($path === '/to-pdf') {
    header('Location: /doc.pdf', true, 302);
    return;
}
if ($path === '/doc.pdf') {
    header('Content-Type: application/pdf');
    echo "%PDF-1.4\n";
    return;
}
if ($path === '/to-final') {
    header('Location: /final', true, 302);
    return;
}
http_response_code(404);
echo '<title>Page not found</title>';
