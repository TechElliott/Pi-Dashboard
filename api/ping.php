<?php
require_once __DIR__ . '/../config.php';
require_login(true); // allowed while a password change is pending
header('Content-Type: application/json');
echo json_encode(['ok' => true, 'timestamp' => time()]);
