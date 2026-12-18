<?php
// Router for PHP's built-in web server, started by TransportTest
// (php -S 127.0.0.1:<port> echo-server.php). Every request is answered with
// its method and raw path, and its raw body when it has one. GET
// /api/v2/invoices/redirect is a 302 to /collect whose body decodes like any
// other answer, so only a client that refuses redirects fails there, whether
// it follows them or reads their body.

$path = $_SERVER['REQUEST_URI'];
if ($path === '/api/v2/invoices/redirect') {
    header('Location: http://' . $_SERVER['HTTP_HOST'] . '/collect', true, 302);
}
$echo = ['method' => $_SERVER['REQUEST_METHOD'], 'path' => $path];
$body = (string) file_get_contents('php://input');
if ($body !== '') {
    $echo['body'] = $body;
}
header('Content-Type: application/json');
echo json_encode(['ok' => true, 'result' => $echo]);
