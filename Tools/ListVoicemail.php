<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

class ListVoicemail extends AbstractTool {
	public function name() { return 'fm_list_voicemail'; }
	public function description() { return 'List all voicemail boxes. Optional: type ("settings" to show global voicemail settings instead).'; }
	public function validate($params) { return true; }
	public function requiredPermission() { return null; }
	public function execute($params, $context) {
		$vms = $this->freepbx->Voicemail->getVoicemail();

		// Return global settings if requested
		if (!empty($params['type']) && strtolower($params['type']) === 'settings') {
			$settings = $vms['general'] ?? [];
			return ['count' => count($settings), 'settings' => $settings];
		}

		// A box can outlive its extension's voicemail (fm_disable_voicemail keep_mailbox): "enabled" says
		// whether the extension still sends calls to it (users.voicemail is not "novm").
		$pointed = [];
		try {
			$sth = $this->freepbx->Database->query("SELECT extension, voicemail FROM users");
			foreach ($sth->fetchAll(\PDO::FETCH_ASSOC) as $u) $pointed[(string)$u['extension']] = $u['voicemail'] !== 'novm';
		} catch (\Exception $e) {
			$pointed = null;
		}

		$result = [];
		// Skip 'general' and 'zonemessages' — those are settings, not mailboxes
		$skipContexts = ['general', 'zonemessages'];
		if (!empty($vms)) {
			foreach ($vms as $vmcontext => $boxes) {
				if (in_array($vmcontext, $skipContexts)) continue;
				if (!is_array($boxes)) continue;
				foreach ($boxes as $ext => $box) {
					if (!is_array($box) || !isset($box['name'])) continue;
					$result[] = [
						'extension' => $ext,
						'name' => $box['name'] ?? '',
						'email' => $box['email'] ?? '',
						'context' => $vmcontext,
						'enabled' => $pointed === null ? true : ($pointed[(string)$ext] ?? false),
					];
				}
			}
		}
		return ['count' => count($result), 'voicemails' => $result];
	}
}
