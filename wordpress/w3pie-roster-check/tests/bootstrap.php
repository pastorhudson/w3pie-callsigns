<?php
/**
 * Loads the plugin's classes with small WordPress stand-ins, so the tests
 * need nothing beyond PHP itself.
 */

define( 'ABSPATH', __DIR__ . '/' );
define( 'MINUTE_IN_SECONDS', 60 );

require __DIR__ . '/wp-stubs.php';
require __DIR__ . '/fixtures.php';
$dir = dirname( __DIR__ );
require $dir . '/includes/class-roster-table.php';
require $dir . '/includes/class-results.php';
require $dir . '/includes/class-report-page.php';
require $dir . '/includes/class-updater.php';
require $dir . '/includes/pdf/class-pdf-document.php';
require $dir . '/includes/class-roster-print.php';
