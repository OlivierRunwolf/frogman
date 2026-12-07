<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

class SetCallWaiting extends AbstractTool {
	public function name() { return 'fm_set_call_waiting'; }
	public function description() { return 'Enable or disable call waiting on an extension. Params: ext (required), state (required: on/off). Requires confirm:true.'; }
	public function validate($params) {
		if (empty($params['ext'])) return 'Parameter "ext" is required';
		if (empty($params['state']) || !in_array(strtolower($params['state']), ['on', 'off', 'enabled', 'disabled'])) {
			return 'Parameter "state" must be on or off';
		}
		return true;
	}
	public function permissionLevel() { return self::PERM_WRITE; }
	public function execute($params, $context) {
		$ext = $params['ext'];
		$on = in_array(strtolower($params['state']), ['on', 'enabled']);
		$state = $on ? 'enabled' : 'disabled';
		$confirm = !empty($params['confirm']) && $params['confirm'] === true;
		if (!$confirm) return ['dry_run' => true, 'message' => "Would set call waiting to `{$state}` on extension {$ext}."];
		// The dialplan treats ANY value in CW/<ext> as "on" (EXTHASCW != ""): *70 writes ENABLED and *71
		// deletes the key. Writing "disabled" left call waiting on. An empty state deletes the key.
		$this->freepbx->Callwaiting->setStatusByExtension($ext, $on ? 'ENABLED' : '');
		$actual = $this->freepbx->astman ? $this->freepbx->astman->database_get('CW', $ext) : null;
		$present = !in_array($actual, [null, false, ''], true); // database_get() answers false for a missing key
		if ($this->freepbx->astman && $present !== $on) {
			throw new \Exception("Call waiting on {$ext} did not change (CW/{$ext} is \"{$actual}\")");
		}
		// AstDB only: the dialplan reads it on every call, nothing to reload.
		return ['dry_run' => false, 'message' => "Call waiting set to `{$state}` on extension {$ext}.", 'needs_reload' => false];
	}
}
