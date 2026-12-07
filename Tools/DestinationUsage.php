<?php
namespace FreePBX\modules\Frogman\Tools;
require_once __DIR__ . '/AbstractTool.php';

/**
 * Who sends calls to which destination, from FreePBX's own usage registry (the "Used as destination by" list of
 * the GUI): every module that has destinations reports them, commercial ones included. With a kind, only the
 * destinations of that module come back, keyed by their id: {"13": ["Inbound Route: 4505551234", ...]}.
 * Lets a CRM tell a time condition that receives calls from one nothing reaches. Read-only.
 * Not seen by the registry: references written by hand in extensions_custom.conf and phone BLF keys (*27x).
 */
class DestinationUsage extends AbstractTool {
	const KINDS = ['timeconditions', 'ext-queues', 'ivr', 'app-announcement', 'ext-group', 'app-daynight'];

	public function name() { return 'fm_destination_usage'; }
	public function description() { return 'Who uses each destination of a kind, from FreePBX\'s usage registry. Params: kind (timeconditions|ext-queues|ivr|app-announcement|ext-group|app-daynight, default timeconditions). Returns {usage: {id: [descriptions]}}.'; }

	public function validate($params) {
		$kind = $params['kind'] ?? 'timeconditions';
		if (!in_array($kind, self::KINDS, true)) {
			throw new \Exception('kind must be one of: ' . implode(', ', self::KINDS));
		}
		return true;
	}

	public function execute($params, $context) {
		$kind = $params['kind'] ?? 'timeconditions';
		$all = \FreePBX::Destinations()->getAllInUseDestinations(true);
		$usage = [];
		foreach ((array)$all as $module => $items) {
			foreach ((array)$items as $item) {
				$dest = (string)($item['dest'] ?? '');
				// timeconditions,13,1 / ext-queues,1900,1 / ivr-3,s,1 / app-announcement-4,s,1
				if (!preg_match('/^' . preg_quote($kind, '/') . '[,-]([^,]+),/', $dest, $m)) {
					continue;
				}
				$usage[$m[1]][] = (string)($item['description'] ?? $module);
			}
		}
		ksort($usage, SORT_NATURAL);
		return ['kind' => $kind, 'usage' => (object)$usage];
	}
}
