<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';

[$script, $method, $uri, $body] = $argv;
$kernel = $app->make(Kernel::class);
$request = Request::create($uri, $method, server: [
    'CONTENT_TYPE' => 'application/json',
    'HTTP_ACCEPT' => 'application/json',
    'HTTP_AUTHORIZATION' => 'Bearer '.getenv('INTEGRITY_TEST_JWT'),
    'HTTP_IDEMPOTENCY_KEY' => getenv('INTEGRITY_TEST_IDEMPOTENCY'),
], content: $body);
$response = $kernel->handle($request);
$kernel->terminate($request, $response);

echo json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR),
], JSON_THROW_ON_ERROR);
