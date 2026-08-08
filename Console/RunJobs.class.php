<?php
namespace FreePBX\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Execute Frogman jobs that have come due. Driven by cron (see install.php).
 *
 * This is deliberately a Console command and NOT a tool: it runs from cron with
 * local authority and must not be reachable from the agent tool surface. The
 * privilege bound lives at schedule time — fm_schedule_tool refuses to queue
 * admin-level tools — so this runner can never reach something the scheduler
 * could not already reach.
 */
class RunJobs extends Command {

	protected function configure() {
		$this->setName('frogman:runjobs')
			->setDescription('Run Frogman jobs that are due (cron entry point)')
			->addOption('dry-run', null, InputOption::VALUE_NONE, 'Show what would run without running it')
			->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Max jobs to run this pass', 25);
	}

	protected function execute(InputInterface $input, OutputInterface $output): int {
		$freepbx = \FreePBX::Create();
		$frogman = $freepbx->Frogman;
		$db = $freepbx->Database();

		$dryRun = (bool)$input->getOption('dry-run');
		$limit = max(1, (int)$input->getOption('limit'));
		$now = time();

		$sth = $db->prepare(
			"SELECT * FROM oc_jobs WHERE status = 'queued' AND run_at > 0 AND run_at <= ?
			 ORDER BY run_at ASC, id ASC LIMIT {$limit}"
		);
		$sth->execute([$now]);
		$due = $sth->fetchAll(\PDO::FETCH_ASSOC);

		if (empty($due)) {
			if ($output->isVerbose()) $output->writeln('No jobs due.');
			return 0;
		}

		$ran = 0; $failed = 0; $needsReload = false;

		foreach ($due as $job) {
			$id = (int)$job['id'];
			$tool = (string)$job['tool'];
			$params = json_decode((string)$job['params'], true);
			if (!is_array($params)) $params = [];

			if ($dryRun) {
				$output->writeln(sprintf('would run #%d %s %s', $id, $tool, json_encode($params)));
				continue;
			}

			// Claim the job before running it. The WHERE status='queued' makes the
			// claim atomic, so an overlapping cron pass can't double-execute it.
			$claim = $db->prepare("UPDATE oc_jobs SET status = 'running', started_at = ? WHERE id = ? AND status = 'queued'");
			$claim->execute([time(), $id]);
			if ($claim->rowCount() === 0) {
				if ($output->isVerbose()) $output->writeln("#{$id} claimed by another pass, skipping");
				continue;
			}

			try {
				// runTool records its own audit intent/outcome rows, so scheduled
				// executions land in the same audit trail as interactive ones.
				$result = $frogman->runTool($tool, $params, null, 'frogman-jobrunner');
				$ok = is_array($result) && ($result['status'] ?? '') === 'success'
					&& empty($result['data']['error']);

				if ($ok && !empty($result['data']['needs_reload'])) $needsReload = true;

				$fin = $db->prepare("UPDATE oc_jobs SET status = ?, result = ?, completed_at = ? WHERE id = ?");
				$fin->execute([$ok ? 'done' : 'failed', json_encode($result), time(), $id]);

				$ok ? $ran++ : $failed++;
				$output->writeln(sprintf('#%d %s -> %s', $id, $tool, $ok ? 'done' : 'FAILED'));
				if (!$ok) {
					$msg = $result['message'] ?? ($result['data']['error'] ?? 'unknown error');
					$output->writeln('   ' . (is_string($msg) ? $msg : json_encode($msg)));
				}
			} catch (\Throwable $e) {
				$failed++;
				$fin = $db->prepare("UPDATE oc_jobs SET status = 'failed', result = ?, completed_at = ? WHERE id = ?");
				$fin->execute([json_encode(['exception' => $e->getMessage()]), time(), $id]);
				$output->writeln(sprintf('#%d %s -> FAILED (%s)', $id, $tool, $e->getMessage()));
			}
		}

		// One reload for the whole batch rather than per job. fm_reload declines
		// while calls are up; when that happens the change is already written to
		// the DB and just isn't live yet, so say so instead of failing silently.
		if ($needsReload && !$dryRun) {
			$reload = $frogman->runTool('fm_reload', ['confirm' => true], null, 'frogman-jobrunner');
			$applied = is_array($reload) && ($reload['status'] ?? '') === 'success'
				&& empty($reload['data']['dry_run']);
			if ($applied) {
				$output->writeln('reload: applied');
			} else {
				$why = $reload['data']['message'] ?? ($reload['message'] ?? 'reload declined');
				$output->writeln('reload: NOT applied — ' . (is_string($why) ? $why : json_encode($why)));
				$output->writeln('   change is saved but not live yet; it applies on the next reload');
			}
		}

		if ($output->isVerbose() || $failed > 0) {
			$output->writeln(sprintf('%d ran, %d failed', $ran, $failed));
		}
		return $failed > 0 ? 1 : 0;
	}
}
