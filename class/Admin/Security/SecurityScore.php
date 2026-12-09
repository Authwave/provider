<?php
namespace Authwave\Admin\Security;

use Authwave\Admin\User\ActiveSession;
use Authwave\Model\{ApplicationDeployment, ApplicationSessionPolicy};

readonly class SecurityScore {
	public string $grade;
	/** @var list<SecurityCheck> */
	public array $checks;

	/** @param list<ActiveSession> $sessions */
	public function __construct(?ApplicationSessionPolicy $policy, ?ApplicationDeployment $production,
		array $sessions, string $settingsUrl) {
		$checks = [];

		if($policy === null || !$policy->hasLimits()) {
			$checks []= new SecurityCheck(
				"Set a session lifetime or idle timeout to improve security. Zero disables a limit.",
				0, "#sessions");
		}
		else {
			$maximum = $policy->maximumLifetimeMinutes === 0 ? "no maximum lifetime"
				: "a maximum lifetime of {$policy->maximumLifetimeMinutes} minutes";
			$idle = $policy->idleTimeoutMinutes === 0 ? "no idle timeout"
				: "an idle timeout of {$policy->idleTimeoutMinutes} minutes";
			$checks []= new SecurityCheck("Managed sessions have $maximum and $idle.", 1, "#sessions");
		}

		if($production !== null
		&& $production->id !== $production->application->productionApplicationDeploymentId) {
			$production = null;
		}

		if($production === null) {
			$checks []= new SecurityCheck(
				"Mark a deployment as production to assess its domain.", 0, $settingsUrl);
		}
		else {
			$checks []= new SecurityCheck($production->domainVerified
				? "The production deployment's domain is verified."
				: "Verify the production deployment's domain to raise the grade.",
				$production->domainVerified ? 1 : 0, $settingsUrl);
			$https = strtolower($production->getClientReturnUri()->getScheme()) !== "http";
			$checks []= new SecurityCheck($https
				? "A production client is created, using HTTPS."
				: "The production client URL does not use HTTPS.", $https ? 1 : -1, $settingsUrl);
		}

		$clientCount = count(array_filter($sessions,
			fn(ActiveSession $entry) => $entry->session->clientEnforced));
		if($clientCount > 0) {
			$checks []= new SecurityCheck(
				"Client-enforced sessions track idle activity locally and cannot be revoked immediately.",
				0, "#sessions");
		}

		$legacyCount = count(array_filter($sessions,
			fn(ActiveSession $entry) => !$entry->session->managed));

		if($legacyCount > 0) {
			$label = $legacyCount === 1
				? "1 active older-client session cannot"
				: "$legacyCount active older-client sessions cannot";
			$checks []= new SecurityCheck("$label be revoked remotely.", -1, "#sessions");
		}
		else {
			$checks []= new SecurityCheck($sessions === []
				? "No active sessions to assess."
				: "Provider-validated sessions support remote revocation.", 0, "#sessions");
		}

		$position = 3 + array_sum(array_map(fn(SecurityCheck $check) => $check->adjustment, $checks));
		$this->grade = ["F", "E", "D", "C", "B", "A"][max(0, min(5, $position))];
		$this->checks = $checks;
	}
}
