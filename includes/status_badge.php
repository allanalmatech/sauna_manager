<?php
function status_badge(string $status): string {
    $s = strtolower(trim($status));

    // bootstrap 5 badges
    $map = [
        'approved' => 'text-bg-success',   // green
        'pending'  => 'text-bg-warning',   // orange
        'rejected' => 'text-bg-danger',    // red
        'locked'   => 'text-bg-dark',      // black
    ];

    $cls = $map[$s] ?? 'text-bg-secondary';
    $label = strtoupper($s ?: 'unknown');

    return '<span class="badge ' . $cls . '">' . htmlspecialchars($label) . '</span>';
}
