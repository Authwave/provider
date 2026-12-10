<?php
namespace Authwave\Service;

use RuntimeException;

class Zone {
	private const TOKEN = '/^[A-Za-z0-9_-]{43}$/D';
	private const SERIAL = '/^    (\d+) 3600 600 1209600 300 \)$/m';
	private const CHALLENGE = '/^_acme-challenge 60 IN TXT "([A-Za-z0-9_-]{43})"$/m';

	public function __construct(private Runtime $runtime) {
	}

	public function control(array $arguments, bool $check = true):array {
		return $this->runtime->command(["/usr/sbin/nsd-control", ...$arguments], 10, $check);
	}

	private function registered(string $name):void {
		$result = $this->control(["zonestatus", $name], false);
		if($result["code"] !== 0 || !preg_match('/pattern:\s*authwave\s*$/m', $result["output"])) {
			throw new RuntimeException("DNS-01 requires an existing zone using the authwave pattern.");
		}
	}

	public function zonePath(string $name):string {
		return $this->runtime->path("zoneState") . "/zones/$name.zone";
	}

	private function render(string $name, int $serial, array $tokens):string {
		$text = str_replace(["{hostname}", "{serial}"], [$name, (string)$serial],
			$this->runtime->read($this->runtime->path("zoneTemplate")));
		sort($tokens);
		foreach(array_unique($tokens) as $token) {
			$text .= "_acme-challenge 60 IN TXT \"$token\"\n";
		}
		return $text;
	}

	public function writeZone(string $name, ?array $tokens = null,
		bool $reload = false, bool $refresh = false):void {
		$r = $this->runtime;
		$path = $this->zonePath($name);
		$r->directory(dirname($path));
		$old = is_file($path) ? $r->read($path) : null;
		if($old !== null && $tokens === null && !$refresh) {
			return;
		}
		$previous = [];
		if($old !== null && !preg_match(self::SERIAL, $old, $previous)) {
			throw new RuntimeException("Unrecognised managed zone file: $name");
		}
		$serial = max((int)gmdate("Ymd00"), isset($previous[1]) ? (int)$previous[1] + 1 : 2026112502);
		if($serial > 4294967295) {
			throw new RuntimeException("SOA serial exhausted.");
		}
		if($tokens === null) {
			preg_match_all(self::CHALLENGE, $old ?? "", $matches);
			$tokens = $matches[1];
		}
		$temporary = tempnam(dirname($path), ".authwave-zone-");
		try {
			$r->atomic($temporary, $this->render($name, $serial, $tokens));
			$r->command(["/usr/sbin/nsd-checkzone", $name, $temporary], 10);
			if(!rename($temporary, $path)) {
				throw new RuntimeException("Cannot publish zone file.");
			}
			if($reload) {
				$this->control(["reload", $name]);
			}
		}
		finally {
			if(is_file($temporary)) {
				unlink($temporary);
			}
		}
	}

	public function prepare():void {
		$temporary = tempnam(sys_get_temp_dir(), "authwave-validate-");
		try {
			$this->runtime->atomic($temporary, $this->render("validation.example.com", 2026112502, []));
			$this->runtime->command(["/usr/sbin/nsd-checkzone", "validation.example.com", $temporary], 10);
		}
		finally {
			if(is_file($temporary)) {
				unlink($temporary);
			}
		}
		$listing = $this->runtime->path("zoneState") . "/zone.list";
		if(!is_file($listing)) {
			return;
		}
		foreach(explode("\n", $this->runtime->read($listing)) as $line) {
			if(preg_match('/^add\s+(\S+)\s+authwave\s*$/D', $line, $match)) {
				$this->writeZone(Runtime::hostname(rtrim($match[1], ".")), refresh: true);
			}
		}
	}

	public function challenge(string $action, string $name, string $token):void {
		if(!preg_match(self::TOKEN, $token)) {
			throw new RuntimeException("Invalid DNS-01 validation value.");
		}
		$this->registered($name);
		$path = $this->zonePath($name);
		if(!is_file($path)) {
			throw new RuntimeException("Missing zone file; provision the domain first.");
		}
		preg_match_all(self::CHALLENGE, $this->runtime->read($path), $matches);
		$tokens = array_fill_keys($matches[1], true);
		if($action === "acme-add") {
			$tokens[$token] = true;
		}
		else {
			unset($tokens[$token]);
		}
		$this->writeZone($name, array_keys($tokens), true);
	}

	/** Return only exact-owner records of the requested type; reject DNS failures and referrals. */
	public function query(string $server, string $name, string $type,
		bool $authoritative = false):array {
		$args = ["/usr/bin/dig", "+tcp", "+time=3", "+tries=1", "@$server", $name, $type,
			"+noall", "+answer", "+comments", $authoritative ? "+norecurse" : "+recurse"];
		$result = $this->runtime->command($args, 5, false);
		if($result["code"] !== 0 || !str_contains($result["output"], "status: NOERROR")
		|| ($authoritative && !preg_match('/flags:[^;]*\baa\b/', $result["output"]))) {
			return [];
		}
		$values = [];
		foreach(explode("\n", $result["output"]) as $line) {
			if(!preg_match('/^(\S+)\s+\d+\s+IN\s+(\S+)\s+(.+)$/D', trim($line), $record)) {
				continue;
			}
			if(strtolower(rtrim($record[1], ".")) !== strtolower(rtrim($name, "."))
			|| $record[2] !== $type) {
				continue;
			}
			if($type === "TXT") {
				preg_match_all('/"([^"]*)"/', $record[3], $parts);
				$values []= implode("", $parts[1]);
			}
			else {
				$values []= strtolower(rtrim($record[3], "."));
			}
		}
		return array_values(array_unique($values));
	}

	public function checkDelegation(string $name):bool {
		$this->registered($name);
		$records = $this->runtime->read($this->runtime->path("sharedZone"));
		if(!preg_match('/^@\s+IN\s+A\s+(\S+)/m', $records, $address)
		|| !preg_match('/^authwave-confirmation\s+IN\s+TXT\s+"([^"]+)"/m', $records, $marker)) {
			throw new RuntimeException("Missing provider address or confirmation marker in shared zone.");
		}
		foreach(["1.1.1.1", "8.8.8.8"] as $server) {
			$ns = $this->query($server, $name, "NS");
			if(array_diff(["ns1.authwave.com", "ns2.authwave.com"], $ns)
			|| $this->query($server, $name, "A") !== [$address[1]]
			|| !in_array($marker[1], $this->query($server, "authwave-confirmation.$name", "TXT"), true)) {
				return false;
			}
		}
		return true;
	}

	public function waitDns(string $name, string $token, int $timeout = 600):void {
		if(!preg_match(self::TOKEN, $token)) {
			throw new RuntimeException("Invalid DNS-01 validation value.");
		}
		$deadline = hrtime(true) / 1e9 + $timeout;
		while(hrtime(true) / 1e9 < $deadline) {
			$pending = [];
			foreach(["ns1.authwave.com", "ns2.authwave.com", "1.1.1.1", "8.8.8.8"] as $server) {
				$records = $this->query($server, "_acme-challenge.$name", "TXT",
					str_starts_with($server, "ns"));
				if(!in_array($token, $records, true)) {
					$pending []= $server;
				}
			}
			if(!$pending) {
				return;
			}
			fwrite(STDERR, "Waiting for DNS-01 at " . implode(", ", $pending) . "\n");
			sleep(5);
		}
		throw new RuntimeException("Timed out waiting for public DNS-01 propagation.");
	}

	public function main(array $arguments):int {
		$action = array_shift($arguments);
		if($action === "prepare" && !$arguments) {
			$lock = $this->runtime->path("zoneState") . "/authwave.lock";
			$this->runtime->locked($lock, fn() => $this->prepare());
			return 0;
		}
		$name = Runtime::hostname(array_shift($arguments) ?? "");
		if($action === "check-delegation" && !$arguments) {
			return $this->checkDelegation($name) ? 0 : 3;
		}
		if($action === "acme-wait" && count($arguments) === 1) {
			$this->waitDns($name, $arguments[0]);
			return 0;
		}
		$lock = $this->runtime->path("zoneState") . "/authwave.lock";
		$this->runtime->locked($lock, function()use($action, $name, $arguments):void {
			if($action === "addzone" && !$arguments) {
				$status = $this->control(["zonestatus", $name], false);
				if($status["code"] === 0) {
					$this->registered($name);
				}
				$this->writeZone($name);
				echo $this->control(["addzone", $name, "authwave"])["output"];
			}
			elseif($action === "delzone" && !$arguments) {
				$result = $this->control(["delzone", $name], false);
				if($result["code"] !== 0 && trim($result["output"]) !== "warning zone $name not present") {
					throw new RuntimeException($result["output"]);
				}
				if(is_file($this->zonePath($name))) {
					unlink($this->zonePath($name));
				}
				echo $result["output"];
			}
			elseif(in_array($action, ["acme-add", "acme-remove"], true) && count($arguments) === 1) {
				$this->challenge($action, $name, $arguments[0]);
			}
			else {
				throw new RuntimeException("Unknown operation or incorrect arguments.");
			}
		});
		return 0;
	}
}
