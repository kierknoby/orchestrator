<?php
if (!defined('FREEPBX_IS_AUTH')) {
    http_response_code(403);
    exit('No direct script access allowed');
}
$engine = \FreePBX::Orchestrator()->engine();
require __DIR__ . '/views/workbench.php';
