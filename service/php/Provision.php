<?php
namespace Authwave\Service;

use RuntimeException;
use Throwable;

class Provision {
	public const MAX_FAILURES = 8;

	public function __construct(private Runtime $runtime) {
	}

	public function jobPath(string $name):string {
		return $this->runtime->path("state") . "/" . hash("sha256", $name) . ".json";
	}

	public function read(string $name):?array {
		$path = $this->jobPath($name);
		return is_file($path)
			? json_decode($this->runtime->read($path), true, flags: JSON_THROW_ON_ERROR) : null;
	}

	private function write(array $job):void {
		$job["updatedAt"] = time();
		$this->runtime->atomic($this->jobPath($job["hostname"]), json_encode($job, JSON_THROW_ON_ERROR));
	}

	public function enqueue(string $name, string $desired = "present", bool $force = false):void {
		Runtime::hostname($name);
		$r = $this->runtime;
		if(!is_file($r->path("config")) || !is_dir($r->path("state"))) {
			throw new RuntimeException("Install the provisioning worker first.");
		}
		$r->locked($r->path("queueLock"), function()use($name, $desired, $force):void {
			$current = $this->read($name);
			if(!$force && $current && $current["desired"] === $desired
			&& !in_array($current["status"], ["failed", "removed"])) {
				return;
			}
			$this->write(["hostname" => $name, "desired" => $desired,
				"revision" => bin2hex(random_bytes(16)), "status" => "pending",
				"failures" => 0, "nextAttempt" => 0]);
		});
		echo "Queued HTTPS " . ($desired === "present" ? "setup" : "removal") . " for $name\n";
	}

	public function update(array &$job, array $values):bool {
		$lock = $this->runtime->path("queueLock");
		return $this->runtime->locked($lock, function()use(&$job, $values):bool {
			$current = $this->read($job["hostname"]);
			if(!$current || $current["revision"] !== $job["revision"]) {
				return false;
			}
			$job = array_replace($current, $values);
			$this->write($job);
			return true;
		});
	}

	private function current(array $job):bool {
		return $this->runtime->locked($this->runtime->path("queueLock"), function()use($job):bool {
			$current = $this->read($job["hostname"]);
			return $current && $current["revision"] === $job["revision"];
		});
	}

	private function dns(string $action, string $name, bool $check = true):array {
		return $this->runtime->command(["/usr/bin/docker", "--host", "unix:///var/run/docker.sock",
			"exec", "authwave-dns-nsd-1", "/usr/local/bin/authwave-zone", $action, $name], check: $check);
	}

	public static function certificateName(string $name):string {
		return "authwave-" . hash("sha256", $name);
	}

	protected function issue(string $name, string $email, ?string $account = null):void {
		$arguments = ["/usr/bin/certbot", "certonly", "--manual",
			"--preferred-challenges", "dns",
			"--manual-auth-hook", "/usr/local/sbin/authwave-certbot auth",
			"--manual-cleanup-hook", "/usr/local/sbin/authwave-certbot cleanup",
			"--non-interactive", "--agree-tos", "--email", $email, "--keep-until-expiring",
			"--cert-name", self::certificateName($name), "-d", $name];
		if($account !== null) {
			array_push($arguments, "--account", $account);
		}
		$this->runtime->command($arguments, 1200);
	}

	protected function verifyHttps(string $name):void {
		// curl verifies the system CA chain and hostname; retry for asynchronous nginx reloads.
		for($attempt = 0; $attempt < 6; $attempt++) {
			$result = $this->runtime->command(["/usr/bin/curl", "--silent", "--show-error",
				"--max-time", "10", "--output", "/dev/null", "--write-out", "%{http_code}",
				"https://$name/"], 15, false);
			if($result["code"] === 0 && preg_match('/^[234][0-9]{2}$/D', $result["output"])) {
				return;
			}
			if($attempt < 5) {
				sleep(2);
			}
		}
		throw new RuntimeException("HTTPS readiness check failed: " . trim($result["output"]));
	}

	public function process(array $job, string $email, ?string $account = null):void {
		$name = Runtime::hostname($job["hostname"]);
		if(!$this->update($job, ["status" => "working"])) {
			return;
		}
		try {
			if($job["desired"] === "absent") {
				$this->runtime->command(["/usr/local/sbin/authwave-nginx", "disable", $name]);
				if($this->current($job)) {
					$this->dns("delzone", $name);
					$this->update($job, ["status" => "removed", "failures" => 0]);
				}
				return;
			}
			$this->dns("addzone", $name);
			if(!$this->current($job)) {
				return;
			}
			$delegation = $this->dns("check-delegation", $name, false);
			if($delegation["code"] === 3) {
				$this->update($job, ["status" => "waiting_dns", "nextAttempt" => time() + 300]);
				return;
			}
			if($delegation["code"] !== 0) {
				throw new RuntimeException($delegation["output"]);
			}
			if(!$this->current($job)) {
				return;
			}
			$this->issue($name, $email, $account);
			if(!$this->current($job)) {
				return;
			}
			$lineage = $this->runtime->path("certbotLive") . "/" . self::certificateName($name);
			$this->runtime->command(["/usr/local/sbin/authwave-nginx", "enable", $name,
				"--lineage", $lineage]);
			$this->verifyHttps($name);
			if(!$this->update($job, ["status" => "ready", "failures" => 0, "nextAttempt" => 0])) {
				$latest = $this->read($name);
				if($latest && $latest["desired"] === "absent") {
					$this->runtime->command(["/usr/local/sbin/authwave-nginx", "disable", $name]);
				}
			}
		}
		catch(Throwable $error) {
			$failures = $job["failures"] + 1;
			fwrite(STDERR, "$name: " . $error->getMessage() . "\n");
			$this->update($job, ["status" => $failures >= self::MAX_FAILURES ? "failed" : "retrying",
				"failures" => $failures, "nextAttempt" => time() + min(3600, 60 * 2 ** ($failures - 1))]);
		}
	}

	public function run():void {
		$r = $this->runtime;
		$config = json_decode($r->read($r->path("config")), true, flags: JSON_THROW_ON_ERROR);
		$r->locked($r->path("workerLock"), function()use($config, $r):void {
			$due = [];
			foreach(glob($r->path("state") . "/*.json") as $file) {
				$job = json_decode($r->read($file), true, flags: JSON_THROW_ON_ERROR);
				if(!in_array($job["status"], ["ready", "removed", "failed"]) && $job["nextAttempt"] <= time()) {
					$due []= $job;
				}
			}
			usort($due, fn(array $a, array $b):int => $a["nextAttempt"] <=> $b["nextAttempt"]);
			foreach(array_slice($due, 0, 10) as $job) {
				$this->process($job, $config["email"], $config["account"] ?? null);
			}
		}, true);
	}

	public function selectAccount(?string $account):?string {
		if($account !== null) {
			if(!preg_match('/^[a-f0-9]{32}$/D', $account)) {
				throw new RuntimeException("Supply the full 32-character Certbot account ID.");
			}
			return $account;
		}
		$accounts = glob($this->runtime->path("certbotAccounts") . "/*", GLOB_ONLYDIR);
		$accounts = array_filter($accounts, fn(string $path):bool => is_file("$path/regr.json"));
		if(count($accounts) > 1) {
			throw new RuntimeException("Multiple Certbot accounts found. Rerun install with --account "
				. "and a full account ID: " . implode(", ", array_map("basename", $accounts)));
		}
		return $accounts ? basename(reset($accounts)) : null;
	}

	public function install(string $repository, string $email, ?string $account = null):void {
		$r = $this->runtime;
		if(!filter_var($email, FILTER_VALIDATE_EMAIL)) {
			throw new RuntimeException("Supply the ACME contact email.");
		}
		$previous = is_file($r->path("config"))
			? json_decode($r->read($r->path("config")), true, flags: JSON_THROW_ON_ERROR) : [];
		$account = $this->selectAccount($account ?? $previous["account"] ?? null);
		if(realpath($r->path("alias")) !== realpath($repository)
		|| !is_dir("$repository/service/provisioning")) {
			throw new RuntimeException("Run install from the checkout after installing shared nginx.");
		}
		$executables = ["/usr/bin/certbot", "/usr/bin/docker", "/usr/bin/curl", $r->path("nginxHelper")];
		foreach($executables as $executable) {
			if(!is_executable($executable)) {
				throw new RuntimeException("Missing prerequisite: $executable");
			}
		}
		$links = [];
		foreach(["service", "timer"] as $suffix) {
			$path = $r->path("units") . "/authwave-provision.$suffix";
			$target = $r->path("alias") . "/service/provisioning/authwave-provision.$suffix";
			$r->checkLink($path, $target);
			$links[$path] = $target;
		}
		$r->directory($r->path("state"));
		chmod(dirname($r->path("state")), 0755);
		chmod($r->path("state"), 0755);
		chown($r->path("state"), 0);
		chgrp($r->path("state"), 0);
		$r->directory(dirname($r->path("config")));
		$config = ["email" => $email];
		if($account !== null) {
			$config["account"] = $account;
		}
		$r->atomic($r->path("config"), json_encode($config, JSON_THROW_ON_ERROR), 0600);
		$r->installLibraries($repository);
		$helpers = ["provisionHelper" => "authwave-provision", "dnsHook" => "authwave-certbot",
			"nginxHelper" => "authwave-nginx"];
		foreach($helpers as $key => $file) {
			$r->atomic($r->path($key), $r->read("$repository/bin/$file"), 0755);
		}
		foreach($links as $path => $target) {
			$r->link($path, $target);
		}
		$r->command(["/usr/bin/systemctl", "daemon-reload"]);
		$r->command(["/usr/bin/systemctl", "enable", "--now", "authwave-provision.timer",
			"certbot.timer"]);
		echo "Installed automatic provisioning and renewal timers.\n";
	}

	/** @param list<string> $arguments */
	public function main(array $arguments, string $repository):void {
		$action = array_shift($arguments);
		if($action === "install") {
			$options = Runtime::options($arguments, ["--email", "--account"]);
			$this->install($repository, $options["--email"] ?? "", $options["--account"] ?? null);
		}
		elseif($action === "run" && !$arguments) {
			$this->run();
		}
		elseif($action === "health" && !$arguments) {
			if(!is_dir($this->runtime->path("state")) || !is_file($this->runtime->path("config"))) {
				throw new RuntimeException("Provisioning worker is not configured.");
			}
			$this->runtime->command(["/usr/bin/systemctl", "is-active", "--quiet",
				"authwave-provision.timer"]);
			echo "running\n";
		}
		elseif(in_array($action, ["enqueue", "cancel", "retry"], true) && count($arguments) === 1) {
			$this->enqueue($arguments[0], $action === "cancel" ? "absent" : "present", $action === "retry");
		}
		else {
			throw new RuntimeException("Usage: authwave-provision install --email EMAIL [--account ID] "
				. "| enqueue HOST | cancel HOST | retry HOST | run | health");
		}
	}
}
