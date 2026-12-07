<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

class DisableVoicemail extends AbstractTool {
	public function name() { return 'fm_disable_voicemail'; }
	public function description() { return 'Disable voicemail for an extension. Params: ext (required), keep_mailbox (optional bool, default false: the box is deleted). With keep_mailbox:true calls stop reaching the box but the box stays with its PIN, email and messages, so fm_enable_voicemail turns it back on as it was. Requires confirm:true.'; }
	public function validate($params) {
		if (empty($params['ext'])) return 'Parameter "ext" is required';
		return true;
	}
	public function requiredPermission() { return null; }
	public function permissionLevel() { return self::PERM_WRITE; }
	public function execute($params, $context) {
		$confirm = !empty($params['confirm']) && $params['confirm'] === true;
		$ext = $params['ext'];
		$keep = !empty($params['keep_mailbox']) && $params['keep_mailbox'] === true;
		if (!$confirm) {
			return ['dry_run' => true, 'message' => "Would disable voicemail on extension {$ext}" . ($keep ? " (mailbox kept, with its email)" : " and delete its mailbox") . ". Reply yes to confirm."];
		}
		// Point the extension away from voicemail first (users.voicemail + AstDB, what the dialplan
		// reads), then drop the box: delMailbox() alone left the dialplan sending calls to a missing box.
		$this->freepbx->Voicemail->updateMailBoxContext($ext, 'novm');
		if ($keep) {
			// The box stays in voicemail.conf (PIN, email, messages): only the extension no longer points at it.
			return ['dry_run' => false, 'message' => "Voicemail disabled on extension {$ext}; mailbox kept", 'mailbox_kept' => true, 'needs_reload' => true];
		}
		$this->freepbx->Voicemail->delMailbox($ext);
		return ['dry_run' => false, 'message' => "Voicemail disabled on extension {$ext}", 'mailbox_kept' => false, 'needs_reload' => true];
	}
}
