<?php
// pos/cash_drawer_lib.php
declare(strict_types=1);

/**
 * Opens cash drawer via ESC/POS pulse command.
 * Drawer must be connected to receipt printer (RJ11).
 *
 * @throws RuntimeException
 */
function open_cash_drawer(string $printerPath, int $pin = 0): void
{
    // pin 0 = most common (drawer kick on pin2)
    // pin 1 = alternative (drawer kick on pin5)
    $cmd = ($pin === 1)
        ? "\x1B\x70\x01\x19\xFA"
        : "\x1B\x70\x00\x19\xFA";

    $fh = @fopen($printerPath, 'wb');
    if (!$fh) {
        throw new RuntimeException('Cannot connect to printer path: ' . $printerPath);
    }

    fwrite($fh, $cmd);
    fclose($fh);
}
