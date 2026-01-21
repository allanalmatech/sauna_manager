<?php
function notify_role(mysqli $db, string $role, string $title, string $message, string $link = null): void {
    $st = $db->prepare("INSERT INTO notifications (role, title, message, link) VALUES (?, ?, ?, ?)");
    $st->bind_param("ssss", $role, $title, $message, $link);
    $st->execute();
    $st->close();
}

function notify_user(mysqli $db, int $user_id, string $title, string $message, string $link = null): void {
    $st = $db->prepare("INSERT INTO notifications (user_id, title, message, link) VALUES (?, ?, ?, ?)");
    $st->bind_param("isss", $user_id, $title, $message, $link);
    $st->execute();
    $st->close();
}
