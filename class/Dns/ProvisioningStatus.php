<?php
namespace Authwave\Dns;

readonly class ProvisioningStatus {
	public function __construct(private string $directory = "/var/lib/authwave/provisioning") {
	}

	/** @return array{message:string, visible:bool, active:bool, ready:bool} */
	public function forHost(string $host):array {
		$hostname = (new Hostname())->publicName($host);
		if($hostname === null) {
			return ["message" => "", "visible" => false, "active" => false, "ready" => false];
		}
		$path = $this->directory . "/" . hash("sha256", $hostname) . ".json";
		$job = is_readable($path) ? json_decode(file_get_contents($path), true) : null;
		$status = is_array($job) && ($job["hostname"] ?? null) === $hostname
			? $job["status"] ?? "missing" : "missing";
		if(!is_string($status)) {
			$status = "missing";
		}
		$messages = [
			"pending" => "HTTPS setup queued.",
			"working" => "Setting up HTTPS...",
			"waiting_dns" => "Waiting for DNS delegation. Setup will retry automatically.",
			"retrying" => "HTTPS setup will retry automatically.",
			"ready" => "HTTPS ready.",
			"failed" => "HTTPS setup failed. Save this deployment to retry.",
			"removed" => "HTTPS is disabled.",
		];
		$message = $messages[$status]
			?? "HTTPS setup has not been queued. Save this deployment to start.";
		return [
			"message" => $message,
			"visible" => true,
			"active" => in_array($status, ["pending", "working", "waiting_dns", "retrying"], true),
			"ready" => $status === "ready",
		];
	}
}
