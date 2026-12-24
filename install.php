<?php
if (!defined('FREEPBX_IS_AUTH')) { die('No direct script access allowed'); }
// Idempotent no-op lifecycle: no tables, services or dialplan changes.
\FreePBX::Orchestrator()->install();
