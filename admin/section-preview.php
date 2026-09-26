<?php
declare(strict_types=1);
require __DIR__ . '/../includes/bootstrap.php';
require_login();

use Engine\SectionRegistry;

// Preview thumbnail of a section variant for the "Add section" dialog (sections/ is not web-accessible).
// GET type, variant

$file = SectionRegistry::instance()->previewFile(query('type'), query('variant'));
if ($file === null) {
    http_response_code(404);
    exit;
}
header('Content-Type: image/png');
header('Content-Length: ' . filesize($file));
header('Cache-Control: private, max-age=3600');
readfile($file);
