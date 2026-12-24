<?php
if (!defined('FREEPBX_IS_AUTH')) { die('No direct script access allowed'); }
// No module-owned database or daemon state in the development scaffold.
\FreePBX::Orchestrator()->uninstall();
