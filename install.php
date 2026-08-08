<?php
if (!defined('FREEPBX_IS_AUTH')) { die('No direct script access allowed'); }
// Schema is defined in module.xml <database> blocks.
// This file is reserved for feature codes, kvstore defaults, or data migrations.
// Migrations are written to be idempotent so install.php is safe to re-run.
//
// IMPORTANT: do NOT assign to `$db` in this file. FreePBX's install runner
// `require`s install.php from inside _runscripts() in modulefunctions.class.php,
// and a bare `$db = ...` assignment leaks into the parent scope. The parent
// then re-fetches `global $db` and finds the BMO Database object instead of
// the legacy DB class — BMO's escapeSimple returns PDO::quote() (already
// quoted), and modulefunctions wraps the result in quotes again. Result:
// `UPDATE modules SET version=''1.6.1'' WHERE modulename=''frogman''`,
// SQL syntax error, install fails partway. Use a local-named variable.

$frogmanDb = FreePBX::Database();

// GHSA-9xf5-9ghq-p6cw — hash existing plaintext API tokens in oc_api_tokens.
// Stored format: `sha256$<64-hex-hash>` (71 chars). The prefix makes the migration
// idempotent (re-running skips already-prefixed rows) and self-describing, so
// auth code can tell at a glance whether a row has been hashed.
//
// The ALTER is defensive: module.xml declares VARCHAR(80) but Doctrine's reconciler
// can miss column-width bumps on some FreePBX versions, and an unwidened column
// would silently truncate the stored hash. Idempotent MODIFY is cheap insurance.
try {
	$frogmanDb->query("ALTER TABLE oc_api_tokens MODIFY COLUMN token VARCHAR(80) NOT NULL DEFAULT ''");
	$frogmanDb->query("UPDATE oc_api_tokens SET token = CONCAT('sha256\$', SHA2(token, 256)) WHERE token != '' AND token NOT LIKE 'sha256\$%'");
	if (function_exists('out')) {
		out(_("Frogman: ensured all API tokens are stored hashed (GHSA-9xf5-9ghq-p6cw)."));
	}
} catch (\Throwable $e) {
	if (function_exists('out')) {
		out(_("Frogman: token hash migration failed — ") . $e->getMessage());
	}
	throw $e;
}

// GHSA-3p65-2prr-cfvf — scrub plaintext sensitive values from historical
// oc_audit_log entries. New writes go through Frogman::redactSensitive() in the
// audit methods; this one-shot scan covers anything written before the upgrade.
// Idempotent — values already redacted to [REDACTED] stay that way.
$frogmanSensitiveKeys = ['password', 'secret', 'token', 'vmpwd', 'umpassword', 'umpwd', 'api_key', 'apikey'];

$redactArray = function($data) use (&$redactArray, $frogmanSensitiveKeys) {
	if (!is_array($data)) return $data;
	$redactSet = array_flip($frogmanSensitiveKeys);
	foreach ($data as $key => $value) {
		if (is_string($key) && isset($redactSet[strtolower($key)])) {
			$data[$key] = '[REDACTED]';
		} elseif (is_array($value)) {
			$data[$key] = $redactArray($value);
		}
	}
	return $data;
};

try {
	$offset = 0;
	$batchSize = 500;
	$scrubbed = 0;
	while (true) {
		$rows = $frogmanDb->query("SELECT id, params, detail FROM oc_audit_log ORDER BY id LIMIT {$batchSize} OFFSET {$offset}")->fetchAll(\PDO::FETCH_ASSOC);
		if (empty($rows)) break;
		foreach ($rows as $row) {
			$updates = [];
			$binds = [];
			foreach (['params', 'detail'] as $col) {
				if (empty($row[$col])) continue;
				$decoded = json_decode($row[$col], true);
				if (!is_array($decoded)) continue;
				$redacted = $redactArray($decoded);
				$reencoded = json_encode($redacted);
				if ($reencoded !== $row[$col]) {
					$updates[] = "{$col} = ?";
					$binds[] = $reencoded;
				}
			}
			if (!empty($updates)) {
				$binds[] = $row['id'];
				$sth = $frogmanDb->prepare("UPDATE oc_audit_log SET " . implode(', ', $updates) . " WHERE id = ?");
				$sth->execute($binds);
				$scrubbed++;
			}
		}
		$offset += $batchSize;
	}
	if (function_exists('out')) {
		out(sprintf(_("Frogman: redacted sensitive values from %d historical audit log entries (GHSA-3p65-2prr-cfvf)."), $scrubbed));
	}
} catch (\Throwable $e) {
	if (function_exists('out')) {
		out(_("Frogman: audit log redaction migration failed — ") . $e->getMessage());
	}
	throw $e;
}

// v1.6.7 — capture chat-origin natural language in oc_audit_log so an audit
// row reconstructs the full chain: what the user said → what an upstream
// natural-language layer made of it → which tool ran. Both columns NULL for
// non-chat invocations (HTTP API, GraphQL, CLI, MCP); only the chat entry
// point populates them. Idempotent — column-exists guard means re-running
// install.php is safe. See module.xml for the corresponding Doctrine
// declaration; this ALTER is the fast path so Doctrine reconciler drift
// across FreePBX versions doesn't leave the columns missing in practice.
try {
	$cols = $frogmanDb->query("SHOW COLUMNS FROM oc_audit_log")->fetchAll(\PDO::FETCH_COLUMN);
	if (!in_array('chat_input', $cols, true)) {
		$frogmanDb->query("ALTER TABLE oc_audit_log ADD COLUMN chat_input TEXT NULL AFTER intent");
	}
	if (!in_array('interpreted_as', $cols, true)) {
		$frogmanDb->query("ALTER TABLE oc_audit_log ADD COLUMN interpreted_as TEXT NULL AFTER chat_input");
	}
	if (function_exists('out')) {
		out(_("Frogman: ensured oc_audit_log has chat_input + interpreted_as columns (v1.6.7)."));
	}
} catch (\Throwable $e) {
	if (function_exists('out')) {
		out(_("Frogman: chat_input migration failed — ") . $e->getMessage());
	}
	throw $e;
}

// Tokens sidebar / posture audit support — record when each token was last used
// for auth. Powers the Tokens panel in views/main.php (stale-badge + last-used
// column) and any future fm_audit_token_posture. Idempotent SHOW COLUMNS guard
// mirrors the chat_input pattern above. 0 means "never used since the column
// existed" — same convention as created_at (stored as Unix timestamp).
try {
	$tokenCols = $frogmanDb->query("SHOW COLUMNS FROM oc_api_tokens")->fetchAll(\PDO::FETCH_COLUMN);
	if (!in_array('last_used_at', $tokenCols, true)) {
		$frogmanDb->query("ALTER TABLE oc_api_tokens ADD COLUMN last_used_at INT UNSIGNED NOT NULL DEFAULT 0 AFTER created_at");
	}
	if (function_exists('out')) {
		out(_("Frogman: ensured oc_api_tokens has last_used_at column."));
	}
} catch (\Throwable $e) {
	if (function_exists('out')) {
		out(_("Frogman: last_used_at migration failed — ") . $e->getMessage());
	}
	throw $e;
}

// Scheduled-job support (fm_schedule_tool / frogman:runjobs). oc_jobs shipped as
// an unused async-job scaffold with no notion of *when* to run; run_at plus the
// scheduler's identity make it a deferred-execution queue. Same idempotent
// SHOW COLUMNS guard as the migrations above, for the same reason: Doctrine's
// reconciler doesn't reliably add columns to an already-created table.
try {
	$jobCols = $frogmanDb->query("SHOW COLUMNS FROM oc_jobs")->fetchAll(\PDO::FETCH_COLUMN);
	if (!in_array('run_at', $jobCols, true)) {
		$frogmanDb->query("ALTER TABLE oc_jobs ADD COLUMN run_at INT UNSIGNED NOT NULL DEFAULT 0 AFTER completed_at");
	}
	if (!in_array('scheduled_by', $jobCols, true)) {
		$frogmanDb->query("ALTER TABLE oc_jobs ADD COLUMN scheduled_by VARCHAR(80) NOT NULL DEFAULT '' AFTER run_at");
	}
	// The runner's hot query is (status, run_at); without this it table-scans
	// oc_jobs every minute forever.
	$jobIdx = $frogmanDb->query("SHOW INDEX FROM oc_jobs")->fetchAll(\PDO::FETCH_ASSOC);
	$haveDue = false;
	foreach ($jobIdx as $ix) { if (($ix['Key_name'] ?? '') === 'idx_oc_jobs_due') { $haveDue = true; break; } }
	if (!$haveDue) {
		$frogmanDb->query("ALTER TABLE oc_jobs ADD INDEX idx_oc_jobs_due (status, run_at)");
	}
	if (function_exists('out')) {
		out(_("Frogman: ensured oc_jobs has run_at, scheduled_by and the due-job index."));
	}
} catch (\Throwable $e) {
	if (function_exists('out')) {
		out(_("Frogman: oc_jobs schedule migration failed — ") . $e->getMessage());
	}
	throw $e;
}

// Cron entry that fires due jobs. Every minute is the resolution the scheduling
// tools promise ("at 15:30" should not land at 15:34). removeAll first so a
// re-run of install.php replaces the line instead of stacking duplicates.
try {
	// NB: Cron BMO's add() refuses a fully-wildcard schedule ("Can't add * * * * *
	// programatically. Add it as a line.") — every-minute entries have to go
	// through addLine() with the raw crontab line.
	$frogmanCronCmd = '[ -x /usr/sbin/fwconsole ] && /usr/sbin/fwconsole frogman:runjobs --quiet > /dev/null 2>&1';
	$frogmanCronLine = '* * * * * ' . $frogmanCronCmd;
	$frogmanCron = FreePBX::create()->Cron;
	$frogmanCron->removeAll('frogman:runjobs');
	$frogmanCron->addLine($frogmanCronLine);
	if (function_exists('out')) {
		out(_("Frogman: installed the scheduled-job cron (every minute)."));
	}
} catch (\Throwable $e) {
	// A missing cron only means scheduled jobs sit queued — the rest of the
	// module is fine, so warn rather than abort the install.
	if (function_exists('out')) {
		out(_("Frogman: WARNING could not install the scheduled-job cron — ") . $e->getMessage());
	}
}
