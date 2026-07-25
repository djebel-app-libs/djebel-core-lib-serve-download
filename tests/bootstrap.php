<?php
/**
 * Test bootstrap: auto-locates djebel-app by CLIMBING parent dirs (no hard-coded
 * depths — survives dev checkout, submodule, staging), reuses the CORE's own test
 * bootstrap (headless — every core lib loads, nothing serves), then loads this lib.
 * Test files load nothing; they expect the bootstrap done for them.
 */

$dj_app_bootstrap = '';
$climb_dir = __DIR__;
$prev_dir = '';

while ($climb_dir != $prev_dir) {
    // djebel-app always sits at github/djebel-app or djebel-app under some ancestor.
    $candidates = [
        $climb_dir . '/github/djebel-app/tests/bootstrap.php',
        $climb_dir . '/djebel-app/tests/bootstrap.php',
    ];

    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            $dj_app_bootstrap = $candidate;
            break;
        }
    }

    if (!empty($dj_app_bootstrap)) {
        break;
    }

    $prev_dir = $climb_dir;
    $climb_dir = dirname($climb_dir);
}

if (empty($dj_app_bootstrap)) {
    die("Lib test bootstrap: can't locate djebel-app's test bootstrap by climbing from " . __DIR__ . "\n");
}

require_once $dj_app_bootstrap;
require_once dirname(__DIR__) . '/lib.php';
