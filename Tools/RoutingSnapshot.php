<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

/**
 * The whole inbound routing of the PBX in one read: DIDs, time conditions, IVRs with their keys, queues with
 * their members and failover, ring groups, follow-me and each extension's no-answer / busy destinations.
 * Lets a CRM work out which numbers, queues and phones make up a dealer's reception without one call per object.
 * Read-only (direct reads, as fm_trace_call_flow does: no BMO method returns IVR keys or queue failover in bulk).
 * A table that does not exist (module not installed) comes back as an empty list.
 */
class RoutingSnapshot extends AbstractTool {
	public function name() { return 'fm_routing_snapshot'; }
	public function description() { return 'Inbound routing in one read: DIDs, time conditions, IVRs + keys, queues + members + failover, ring groups, follow-me, extension no-answer/busy destinations. No params.'; }
	public function validate($params) { return true; }
	public function requiredPermission() { return null; }

	public function execute($params, $context) {
		$db = $this->freepbx->Database;

		$ivrs = [];
		foreach ($this->rows($db, "SELECT id, name, timeout_destination, invalid_destination FROM ivr_details") as $r) {
			$ivrs[(string)$r['id']] = ['id' => (string)$r['id'], 'name' => $r['name'], 'timeout' => $r['timeout_destination'] ?? '', 'invalid' => $r['invalid_destination'] ?? '', 'keys' => []];
		}
		foreach ($this->rows($db, "SELECT ivr_id, selection, dest FROM ivr_entries ORDER BY ivr_id, selection") as $r) {
			if (isset($ivrs[(string)$r['ivr_id']])) {
				$ivrs[(string)$r['ivr_id']]['keys'][] = ['key' => (string)$r['selection'], 'dest' => $r['dest'] ?? ''];
			}
		}

		$queues = [];
		foreach ($this->rows($db, "SELECT extension, descr, grppre, dest FROM queues_config") as $r) {
			$queues[(string)$r['extension']] = ['queue' => (string)$r['extension'], 'name' => $r['descr'], 'cidPrefix' => $r['grppre'] ?? '', 'failover' => $r['dest'] ?? '', 'members' => []];
		}
		foreach ($this->rows($db, "SELECT id, data FROM queues_details WHERE keyword = 'member' ORDER BY id, flags") as $r) {
			// "Local/101@from-queue/n,0" or "PJSIP/101,0"
			if (isset($queues[(string)$r['id']]) && preg_match('#^(?:Local|PJSIP|SIP|IAX2)/([0-9*\#]+)#', $r['data'] ?? '', $m)) {
				$queues[(string)$r['id']]['members'][] = $m[1];
			}
		}

		$split = function ($list) {
			return array_values(array_filter(array_map(function ($x) { return rtrim(trim($x), '#'); }, preg_split('/[-,\s]+/', (string)$list)), 'strlen'));
		};

		return [
			'dids' => array_map(function ($r) {
				return ['did' => $r['extension'] ?? '', 'cid' => $r['cidnum'] ?? '', 'description' => $r['description'] ?? '', 'dest' => $r['destination'] ?? ''];
			}, $this->rows($db, "SELECT extension, cidnum, description, destination FROM incoming")),
			'timeConditions' => array_map(function ($r) {
				return ['id' => (string)$r['timeconditions_id'], 'name' => $r['displayname'], 'open' => $r['truegoto'] ?? '', 'closed' => $r['falsegoto'] ?? ''];
			}, $this->rows($db, "SELECT timeconditions_id, displayname, truegoto, falsegoto FROM timeconditions")),
			'ivrs' => array_values($ivrs),
			'queues' => array_values($queues),
			'ringGroups' => array_map(function ($r) use ($split) {
				return ['group' => (string)$r['grpnum'], 'name' => $r['description'], 'members' => $split($r['grplist']), 'failover' => $r['postdest'] ?? ''];
			}, $this->rows($db, "SELECT grpnum, description, grplist, postdest FROM ringgroups")),
			'followMe' => array_map(function ($r) use ($split) {
				return ['ext' => (string)$r['grpnum'], 'members' => $split($r['grplist']), 'failover' => $r['postdest'] ?? ''];
			}, $this->rows($db, "SELECT grpnum, grplist, postdest FROM findmefollow")),
			'extensions' => array_map(function ($r) {
				return ['ext' => (string)$r['extension'], 'name' => $r['name'], 'noAnswer' => $r['noanswer_dest'] ?? '', 'busy' => $r['busy_dest'] ?? '', 'unavailable' => $r['chanunavail_dest'] ?? '', 'voicemail' => $r['voicemail'] ?? ''];
			}, $this->rows($db, "SELECT extension, name, noanswer_dest, busy_dest, chanunavail_dest, voicemail FROM users ORDER BY extension")),
		];
	}

	private function rows($db, $sql) {
		try {
			return $db->query($sql)->fetchAll(\PDO::FETCH_ASSOC) ?: [];
		} catch (\Exception $e) {
			return []; // module not installed on this PBX
		}
	}
}
