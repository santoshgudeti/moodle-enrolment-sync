<?php

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);

if ($uri === '/api/health') {
    echo json_encode(['status' => 'ok', 'service' => 'enrolment-sync']);
    exit(0);
}

http_response_code(404);
echo json_encode(['error' => 'not_found', 'message' => 'Endpoint not implemented yet.']);
