<?php
declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Writer\PngWriter;

$text = trim($_GET['text'] ?? '');
if ($text === '') {
    http_response_code(400);
    exit('Missing text');
}

$result = Builder::create()
    ->writer(new PngWriter())
    ->data($text)
    ->size(220)
    ->margin(10)
    ->build();

header('Content-Type: ' . $result->getMimeType());
echo $result->getString();
