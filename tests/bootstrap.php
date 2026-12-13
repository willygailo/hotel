<?php
// Test bootstrap for Marvelous Hotel unit tests
require_once dirname(__DIR__) . '/backend/bootstrap.php';

$reportExportHelper = dirname(__DIR__) . '/backend/core/report-export.php';
if (file_exists($reportExportHelper)) {
    require_once $reportExportHelper;
}
