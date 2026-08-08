<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

class CancelScheduledJob extends AbstractTool {

	public function name() { return 'fm_cancel_scheduled_job'; }

	public function description() {
		return 'Cancel a scheduled Frogman job that has not run yet. Params: id (required, the job id from fm_list_scheduled_jobs). Requires confirm:true. Only queued jobs can be cancelled — one that already ran cannot be undone from here.';
	}

	public function requiredPermission() { return null; }
	public function permissionLevel() { return self::PERM_WRITE; }

	public function validate($params) {
		if (empty($params['id'])) return 'Parameter "id" is required';
		if (!preg_match('/^\d+$/', (string)$params['id'])) return 'Parameter "id" must be numeric';
		return true;
	}

	public function execute($params, $context) {
		$confirm = !empty($params['confirm']) && $params['confirm'] === true;
		$id = (int)$params['id'];
		$db = $this->freepbx->Database();

		$sth = $db->prepare("SELECT * FROM oc_jobs WHERE id = ?");
		$sth->execute([$id]);
		$job = $sth->fetch(\PDO::FETCH_ASSOC);
		if (empty($job)) return ['error' => "No scheduled job #{$id}."];

		if ($job['status'] !== 'queued') {
			return ['error' => "Job #{$id} is `{$job['status']}`, not queued — nothing to cancel."
				. ($job['status'] === 'done' ? ' It already ran; undo it with the matching tool if needed.' : '')];
		}

		$toolSan = $this->frogman->sanitizeForChat((string)$job['tool']);
		$whenHuman = !empty($job['run_at']) ? $this->formatPbxTime((int)$job['run_at']) : 'unscheduled';

		if (!$confirm) {
			return [
				'dry_run' => true,
				'message' => "Would cancel job #{$id}: `{$toolSan}` scheduled for {$whenHuman}. Reply yes to confirm.",
				'job' => ['id' => $id, 'tool' => $job['tool'], 'run_at_human' => $whenHuman],
			];
		}

		// Guard the race with the runner: only cancel if it is still queued.
		$upd = $db->prepare("UPDATE oc_jobs SET status = 'cancelled', completed_at = ? WHERE id = ? AND status = 'queued'");
		$upd->execute([time(), $id]);
		if ($upd->rowCount() === 0) {
			return ['error' => "Job #{$id} started running before it could be cancelled."];
		}

		return [
			'dry_run' => false,
			'message' => "✅ Cancelled job #{$id} (`{$toolSan}`, was due {$whenHuman}).",
			'job_id' => $id,
		];
	}
}
