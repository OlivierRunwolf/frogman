<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

/**
 * Defer any other Frogman tool to a later time.
 *
 * The point of this tool is that the failure happens in front of a human. The
 * inner tool is resolved against the registry and run through its own validate()
 * NOW, at schedule time, so a bad tool name or a bad param is rejected while
 * someone is still on the phone — not silently at 3pm with nobody watching.
 *
 * Privilege: scheduling is deferred, unattended execution, so the runner
 * (frogman:runjobs, a root cron) necessarily executes with local authority.
 * The escalation bound is applied HERE instead: admin-level tools can never be
 * queued, so the job runner can never be used to reach something the scheduler
 * couldn't already reach. See Console/RunJobs.class.php.
 */
class ScheduleTool extends AbstractTool {

	public function name() { return 'fm_schedule_tool'; }

	public function description() {
		return 'Schedule another Frogman tool to run later. Params: tool (required, the fm_* tool to run), params (optional object of that tool\'s parameters), and ONE of: at ("HH:MM" today or "YYYY-MM-DD HH:MM", PBX local time), in_minutes (integer), or run_at (unix epoch). The inner tool name and its parameters are validated immediately, so mistakes are caught now rather than at run time. Because nobody is present when it fires, the job is stored already confirmed — confirm:true on THIS call is your confirmation of the whole scheduled change. Admin-level tools cannot be scheduled. Use fm_list_scheduled_jobs to review and fm_cancel_scheduled_job to cancel.';
	}

	public function requiredPermission() { return null; }
	public function permissionLevel() { return self::PERM_WRITE; }

	/** Tools that must never run unattended regardless of level. */
	private static $neverSchedule = [
		'fm_schedule_tool',          // no recursive scheduling
		'fm_cancel_scheduled_job',
		'fm_run_due_jobs',
	];

	public function validate($params) {
		if (empty($params['tool'])) return 'Parameter "tool" is required (the fm_* tool to run later)';
		if (!preg_match('/^fm_[a-z0-9_]+$/', (string)$params['tool'])) return 'Parameter "tool" must be a valid fm_* tool name';
		if (isset($params['params']) && !is_array($params['params'])) return 'Parameter "params" must be an object';
		$given = 0;
		foreach (['at', 'in_minutes', 'run_at'] as $k) { if (isset($params[$k]) && $params[$k] !== '') $given++; }
		if ($given === 0) return 'Give one of "at" (HH:MM or YYYY-MM-DD HH:MM), "in_minutes", or "run_at" (epoch)';
		if ($given > 1) return 'Give only ONE of "at", "in_minutes" or "run_at"';
		if (isset($params['in_minutes']) && !preg_match('/^\d+$/', (string)$params['in_minutes'])) return 'Parameter "in_minutes" must be a non-negative integer';
		if (isset($params['run_at']) && !preg_match('/^\d{9,11}$/', (string)$params['run_at'])) return 'Parameter "run_at" must be a unix epoch timestamp';
		return true;
	}

	/**
	 * Resolve the requested time to an epoch in the PBX's own timezone.
	 * Returns [epoch, error]. A bare HH:MM that has already passed today is
	 * rejected rather than silently rolled to tomorrow — "add them at 9:00" said
	 * at 14:00 is far more likely a mistake than a request for tomorrow morning.
	 */
	private function resolveRunAt(array $params, $now) {
		if (isset($params['run_at'])) {
			return [(int)$params['run_at'], null];
		}
		if (isset($params['in_minutes'])) {
			return [$now + ((int)$params['in_minutes'] * 60), null];
		}
		$at = trim((string)$params['at']);
		// PBX-local, not ambient PHP-local — see AbstractTool::pbxTimeZone().
		$tz = $this->pbxTimeZone();
		$today = $this->formatPbxTime($now, 'Y-m-d');
		if (preg_match('/^\d{1,2}:\d{2}$/', $at)) {
			$d = \DateTime::createFromFormat('Y-m-d H:i', $today . ' ' . $at, $tz);
			if (!$d) return [null, "Could not read \"{$at}\" as a time"];
			$epoch = $d->getTimestamp();
			if ($epoch <= $now) {
				return [null, "\"{$at}\" already passed today (it is now " . $this->formatPbxTime($now, 'H:i T') . "). Give a later time, or a full \"YYYY-MM-DD HH:MM\" if you meant another day."];
			}
			return [$epoch, null];
		}
		if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{1,2}:\d{2}$/', $at)) {
			$d = \DateTime::createFromFormat('Y-m-d H:i', str_replace('T', ' ', $at), $tz);
			if (!$d) return [null, "Could not read \"{$at}\" as a date and time"];
			return [$d->getTimestamp(), null];
		}
		return [null, "Parameter \"at\" must be \"HH:MM\" or \"YYYY-MM-DD HH:MM\" (PBX local time), not \"{$at}\""];
	}

	public function execute($params, $context) {
		$confirm = !empty($params['confirm']) && $params['confirm'] === true;
		$toolName = (string)$params['tool'];
		$inner = isset($params['params']) && is_array($params['params']) ? $params['params'] : [];
		$now = time();

		if (in_array($toolName, self::$neverSchedule, true)) {
			return ['error' => "`{$toolName}` cannot be scheduled."];
		}

		// Resolve the inner tool against the live registry — a name the model
		// invented fails here, in front of the caller.
		$registry = $this->frogman->getToolList();
		$known = [];
		foreach ($registry as $t) { $known[$t['name']] = true; }
		if (!isset($known[$toolName])) {
			$san = $this->frogman->sanitizeForChat($toolName);
			return ['error' => "Unknown tool `{$san}`. Nothing was scheduled. Use fm_list_tools to see valid names."];
		}

		$toolObj = $this->frogman->getTool($toolName);
		if (empty($toolObj)) {
			return ['error' => "Tool `{$toolName}` could not be loaded. Nothing was scheduled."];
		}

		// Escalation bound: the runner executes with local authority, so anything
		// requiring admin is refused at schedule time.
		$level = method_exists($toolObj, 'permissionLevel') ? $toolObj->permissionLevel() : self::PERM_READ;
		if ($level === self::PERM_ADMIN) {
			return ['error' => "`{$toolName}` is an admin-level tool and cannot be scheduled to run unattended. Run it directly."];
		}

		// Validate the inner params exactly as the tool itself would.
		$innerCheck = $inner;
		$innerCheck['confirm'] = true;
		$vr = $toolObj->validate($innerCheck);
		if ($vr !== true) {
			return ['error' => "`{$toolName}` rejected these parameters: {$vr}. Nothing was scheduled."];
		}

		[$runAt, $timeErr] = $this->resolveRunAt($params, $now);
		if ($timeErr !== null) return ['error' => $timeErr];
		if ($runAt <= $now) {
			return ['error' => 'That time is in the past. Nothing was scheduled.'];
		}
		if ($runAt > $now + (365 * 86400)) {
			return ['error' => 'Refusing to schedule more than a year out.'];
		}

		$whenHuman = $this->formatPbxTime($runAt);
		$mins = max(1, (int)round(($runAt - $now) / 60));
		$isWrite = ($level === self::PERM_WRITE);

		if (!$confirm) {
			return [
				'dry_run' => true,
				'message' => "Would schedule `{$toolName}` for {$whenHuman} (in about {$mins} minute(s)).\n"
					. ($isWrite ? "It is a WRITE tool: it will make the change unattended, so confirming here confirms the change itself.\n" : '')
					. 'Reply yes to confirm.',
				'tool' => $toolName,
				'params' => $inner,
				'run_at' => $runAt,
				'run_at_human' => $whenHuman,
			];
		}

		// Store the inner params already confirmed — the human confirmation
		// happened here, at schedule time.
		$stored = $inner;
		$stored['confirm'] = true;

		$scheduledBy = '';
		if (!empty($context['sessionId'])) $scheduledBy = (string)$context['sessionId'];
		elseif (!empty($context['userId'])) $scheduledBy = (string)$context['userId'];
		$scheduledBy = substr($scheduledBy, 0, 80);

		$db = $this->freepbx->Database();
		$sth = $db->prepare(
			"INSERT INTO oc_jobs (tool, params, user_id, status, created_at, run_at, scheduled_by)
			 VALUES (?, ?, ?, 'queued', ?, ?, ?)"
		);
		$sth->execute([
			$toolName,
			json_encode($stored),
			!empty($context['userId']) && is_numeric($context['userId']) ? (int)$context['userId'] : null,
			$now,
			$runAt,
			$scheduledBy,
		]);
		$jobId = (int)$db->lastInsertId();

		$nameSan = $this->frogman->sanitizeForChat($toolName);
		return [
			'dry_run' => false,
			'message' => "✅ Scheduled `{$nameSan}` for {$whenHuman} (job #{$jobId}, in about {$mins} minute(s)). Cancel with fm_cancel_scheduled_job {\"id\":{$jobId}}.",
			'job_id' => $jobId,
			'tool' => $toolName,
			'run_at' => $runAt,
			'run_at_human' => $whenHuman,
			// The change itself hasn't happened yet, so nothing to reload now.
			// The runner reloads once after the batch it belongs to.
			'needs_reload' => false,
		];
	}
}
