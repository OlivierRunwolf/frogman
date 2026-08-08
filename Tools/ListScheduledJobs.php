<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

class ListScheduledJobs extends AbstractTool {

	public function name() { return 'fm_list_scheduled_jobs'; }

	public function description() {
		return 'List scheduled Frogman jobs. Params: status (optional — queued|running|done|failed|cancelled, default queued), limit (optional, default 20, max 100). Shows what is still pending and what recently ran, including the failure reason for anything that did not succeed.';
	}

	public function requiredPermission() { return null; }
	public function permissionLevel() { return self::PERM_READ; }

	private static $valid = ['queued', 'running', 'done', 'failed', 'cancelled'];

	public function validate($params) {
		if (isset($params['status']) && $params['status'] !== 'all' && !in_array($params['status'], self::$valid, true)) {
			return 'Parameter "status" must be one of: all|' . implode('|', self::$valid);
		}
		if (isset($params['limit']) && (!preg_match('/^\d+$/', (string)$params['limit']) || (int)$params['limit'] > 100)) {
			return 'Parameter "limit" must be an integer up to 100';
		}
		return true;
	}

	public function execute($params, $context) {
		$status = $params['status'] ?? 'queued';
		$limit = isset($params['limit']) ? (int)$params['limit'] : 20;
		if ($limit < 1) $limit = 20;

		$db = $this->freepbx->Database();
		if ($status === 'all') {
			$sth = $db->prepare("SELECT * FROM oc_jobs ORDER BY run_at ASC, id ASC LIMIT {$limit}");
			$sth->execute();
		} else {
			$sth = $db->prepare("SELECT * FROM oc_jobs WHERE status = ? ORDER BY run_at ASC, id ASC LIMIT {$limit}");
			$sth->execute([$status]);
		}
		$rows = $sth->fetchAll(\PDO::FETCH_ASSOC);

		$now = time();
		$jobs = [];
		foreach ($rows as $r) {
			$runAt = (int)($r['run_at'] ?? 0);
			$job = [
				'id' => (int)$r['id'],
				'tool' => $r['tool'],
				'params' => json_decode((string)$r['params'], true),
				'status' => $r['status'],
				'run_at' => $runAt,
				'run_at_human' => $runAt ? $this->formatPbxTime($runAt) : '',
				'scheduled_by' => $r['scheduled_by'] ?? '',
			];
			if ($r['status'] === 'queued' && $runAt) {
				$delta = $runAt - $now;
				$job['due_in_minutes'] = (int)round($delta / 60);
				if ($delta < 0) $job['note'] = 'overdue — the job runner may not be installed or running';
			}
			if (!empty($r['result'])) {
				$decoded = json_decode((string)$r['result'], true);
				$job['result'] = $decoded === null ? $r['result'] : $decoded;
			}
			if (!empty($r['completed_at'])) $job['completed_at_human'] = $this->formatPbxTime((int)$r['completed_at']);
			$jobs[] = $job;
		}

		return [
			'count' => count($jobs),
			'status_filter' => $status,
			'server_time' => $this->formatPbxTime($now),
			'jobs' => $jobs,
		];
	}
}
