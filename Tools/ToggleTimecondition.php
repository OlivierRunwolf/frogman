<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

class ToggleTimecondition extends AbstractTool {
	public function name() { return 'fm_toggle_time_condition'; }
	public function description() { return 'Toggle a time condition override. Params: id (required), state (optional: 0=normal, 1=override-match until the next scheduled change, 2=override-nomatch until the next scheduled change, 3=override-match until reset, 4=override-nomatch until reset). Requires confirm:true.'; }

	// Timeconditions::setState() takes the AstDB value the dialplan reads (TC/<id>), not a number:
	// an int falls through to its default branch and nothing is written, so the BLF said "closed"
	// while calls kept following the schedule. Temporary overrides end at the next transition;
	// sticky ones hold until reset to normal.
	const STATES = [0 => '', 1 => 'true', 2 => 'false', 3 => 'true_sticky', 4 => 'false_sticky'];
	const STATE_NAMES = [
		'' => 'normal',
		'true' => 'override (matched) until the next scheduled change',
		'false' => 'override (unmatched) until the next scheduled change',
		'true_sticky' => 'override (matched) until reset',
		'false_sticky' => 'override (unmatched) until reset',
	];
	public function validate($params) {
		if (empty($params['id'])) return 'Parameter "id" is required';
		if (!preg_match('/^\d+$/', (string)$params['id'])) return 'Parameter "id" must be numeric';
		// state is optional. When set, must be one of: 0 (normal), 1 (override-match),
		// 2 (override-nomatch). Validate the raw value before the (int) cast in execute()
		// — otherwise "99" or "abc" silently cast to 99/0 and reach setState() unfiltered.
		if (isset($params['state']) && !in_array((string)$params['state'], ['0','1','2','3','4'], true)) {
			return 'Parameter "state" must be 0 (normal), 1/2 (override-match/nomatch until the next change) or 3/4 (until reset)';
		}
		return true;
	}
	public function requiredPermission() { return null; }
	public function permissionLevel() { return self::PERM_WRITE; }
	public function execute($params, $context) {
		$id = $params['id'];
		$confirm = !empty($params['confirm']) && $params['confirm'] === true;
		$tc = $this->freepbx->Timeconditions->getTimeCondition($id);
		// getTimeCondition() returns a non-empty array even when no row matches
		// (default-shaped record with empty values), so empty($tc) misses the
		// missing-row case. Check for a populated identity field instead.
		if (empty($tc['displayname']) && empty($tc['timeconditions_id'])) {
			throw new \Exception("Time condition {$id} not found");
		}
		$current = (string)$this->freepbx->Timeconditions->getState($id);
		$current = array_key_exists($current, self::STATE_NAMES) ? $current : '';
		$new = isset($params['state'])
			? self::STATES[(int)$params['state']]
			: ($current === '' ? 'true' : '');
		if (!$confirm) {
			return [
				'dry_run' => true,
				'message' => "Would change \"{$tc['displayname']}\" from " . self::STATE_NAMES[$current] . " to " . self::STATE_NAMES[$new] . ". Reply yes to confirm.",
			];
		}
		$this->freepbx->Timeconditions->setState($id, $new);
		// Read it back: the dialplan routes on this AstDB key, so it is the only proof the override is live.
		$applied = (string)$this->freepbx->Timeconditions->getState($id);
		if ($applied !== $new) {
			throw new \Exception("Time condition {$id}: override not applied (TC/{$id} reads \"{$applied}\", expected \"{$new}\")");
		}
		return ['dry_run' => false, 'message' => "Time condition \"{$tc['displayname']}\" set to " . self::STATE_NAMES[$new] . ".", 'state' => $new, 'needs_reload' => false];
	}
}
