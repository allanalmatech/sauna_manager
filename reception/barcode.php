<?php
// reception/barcode.php
declare(strict_types=1);

$text = trim((string)($_GET['text'] ?? ''));
if ($text === '') { http_response_code(400); exit('Missing text'); }

$libBase = __DIR__ . '/../vendor/picqer/php-barcode-generator/src/';
spl_autoload_register(function ($class) use ($libBase) {
    $prefix = 'Picqer\\Barcode\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) return;
    $relative = substr($class, strlen($prefix));
    $file = $libBase . str_replace('\\', DIRECTORY_SEPARATOR, $relative) . '.php';
    if (is_file($file)) require_once $file;
});

use Picqer\Barcode\BarcodeGeneratorPNG;

$generator = new BarcodeGeneratorPNG();

/**
 * Tuning:
 * - widthFactor: 3 = thicker bars (easier scanning)
 * - height: 45 = smaller height on paper
 */
$widthFactor = 3;
$height = 45;

$raw = $generator->getBarcode($text, $generator::TYPE_CODE_128, $widthFactor, $height);

/* Add quiet zone (white padding) to improve scanning */
$src = imagecreatefromstring($raw);
$sw = imagesx($src);
$sh = imagesy($src);

$padX = 20;
$padY = 10;

$dst = imagecreatetruecolor($sw + ($padX * 2), $sh + ($padY * 2));
$white = imagecolorallocate($dst, 255, 255, 255);
imagefill($dst, 0, 0, $white);

imagecopy($dst, $src, $padX, $padY, 0, 0, $sw, $sh);

header('Content-Type: image/png');
imagepng($dst);

imagedestroy($src);
imagedestroy($dst);
