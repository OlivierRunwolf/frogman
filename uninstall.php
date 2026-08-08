<?php
if (!defined('FREEPBX_IS_AUTH')) { die('No direct script access allowed'); }
// Schema teardown is handled by the framework based on module.xml <database> blocks.

// Drop the scheduled-job cron so an uninstalled module stops waking every minute.
try {
	FreePBX::create()->Cron->removeAll('frogman:runjobs');
} catch (\Throwable $e) {
	// Nothing to clean up if cron is unavailable.
}
