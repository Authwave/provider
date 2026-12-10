<?php
namespace Authwave\Service;

use Closure;
use InvalidArgumentException;
use RuntimeException;

/** Standalone CLI utilities: no Composer dependencies or application credentials. */
class Runtime {
	private const PATHS = [
		"alias" => "/etc/nginx/authwave", "site" => "/etc/nginx/sites-enabled/authwave-provider",
		"socket" => "/etc/nginx/authwave-php.sock", "tls" => "/etc/nginx/authwave-tls",
		"nginxHelper" => "/usr/local/sbin/authwave-nginx",
		"provisionHelper" => "/usr/local/sbin/authwave-provision",
		"dnsHook" => "/usr/local/sbin/authwave-certbot", "libraries" => "/usr/local/lib/authwave/service",
		"certbotLive" => "/etc/letsencrypt/live",
		"certbotAccounts" => "/etc/letsencrypt/accounts/acme-v02.api.letsencrypt.org/directory",
		"renewHook" => "/etc/letsencrypt/renewal-hooks/deploy/authwave-nginx",
		"nginxLock" => "/run/lock/authwave-nginx.lock",
		"state" => "/var/lib/authwave/provisioning", "config" => "/etc/authwave/provisioning.json",
		"queueLock" => "/run/lock/authwave-provision-queue.lock",
		"workerLock" => "/run/lock/authwave-provision-worker.lock",
		"units" => "/etc/systemd/system", "zoneState" => "/var/lib/nsd",
		"zoneTemplate" => "/etc/nsd/zone.template", "sharedZone" => "/etc/nsd/shared.zone",
	];

	/** @param array<string,string> $paths */
	public function __construct(private array $paths = [], private ?Closure $execute = null) {
	}

	public function path(string $name):string {
		return $this->paths[$name] ?? self::PATHS[$name];
	}

	public static function root():void {
		if(!function_exists("posix_geteuid") || posix_geteuid() !== 0) {
			throw new RuntimeException("Run as root (PHP CLI with the POSIX extension is required).");
		}
	}

	public static function hostname(string $name, bool $public = true):string {
		if(strlen($name) > 253 || !str_contains($name, ".") || preg_match('/^[0-9.]+$/D', $name)
		|| $name !== strtolower($name)) {
			throw new InvalidArgumentException("Supply a lowercase hostname without a port or wildcard.");
		}
		foreach(explode(".", $name) as $label) {
			if(!preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label)) {
				throw new InvalidArgumentException("Invalid hostname.");
			}
		}
		if($public && (in_array($name, ["authwave.com", "ns1.authwave.com", "ns2.authwave.com"])
		|| preg_match('/\.(test|localhost|local|invalid|example)$/D', $name))) {
			throw new InvalidArgumentException("Refusing a local or reserved hostname.");
		}
		return $name;
	}

	/** @param list<string> $arguments @return array{code:int,output:string} */
	public function command(array $arguments, int $timeout = 30, bool $check = true):array {
		if($this->execute) {
			$result = ($this->execute)($arguments, $timeout);
		}
		else {
			$output = tmpfile();
			if($output === false) {
				throw new RuntimeException("Cannot allocate command output.");
			}
			try {
				// GNU timeout also terminates subprocesses, including Certbot's hook processes.
				$process = proc_open(["/usr/bin/timeout", "--kill-after=5s", (string)$timeout,
					...$arguments], [0 => ["file", "/dev/null", "r"], 1 => $output, 2 => $output],
					$pipes, null, ["PATH" => "/usr/sbin:/usr/bin:/sbin:/bin", "HOME" => "/root",
						"LANG" => "C.UTF-8"]);
				if(!is_resource($process)) {
					throw new RuntimeException("Cannot start command.");
				}
				$code = proc_close($process);
				rewind($output);
				$result = ["code" => $code, "output" => stream_get_contents($output)];
			}
			finally {
				fclose($output);
			}
		}
		if($check && $result["code"] !== 0) {
			throw new RuntimeException($arguments[0] . " failed: " . trim($result["output"]));
		}
		return $result;
	}

	public function read(string $path):string {
		$data = file_get_contents($path);
		if($data === false) {
			throw new RuntimeException("Cannot read $path");
		}
		return $data;
	}

	public function directory(string $path, int $mode = 0755):void {
		if(!is_dir($path) && !mkdir($path, $mode, true)) {
			throw new RuntimeException("Cannot create $path");
		}
	}

	public function atomic(string $path, string $data, int $mode = 0644):void {
		$temporary = tempnam(dirname($path), ".authwave-");
		if($temporary === false) {
			throw new RuntimeException("Cannot allocate temporary file.");
		}
		try {
			$stream = fopen($temporary, "wb");
			if($stream === false) {
				throw new RuntimeException("Cannot open temporary file.");
			}
			try {
				if(fwrite($stream, $data) !== strlen($data) || !fflush($stream) || !fsync($stream)) {
					throw new RuntimeException("Cannot write $path");
				}
			}
			finally {
				fclose($stream);
			}
			if(!chmod($temporary, $mode) || !rename($temporary, $path)) {
				throw new RuntimeException("Cannot publish $path");
			}
		}
		finally {
			if(file_exists($temporary)) {
				unlink($temporary);
			}
		}
	}

	public function locked(string $path, Closure $action, bool $nonblocking = false):mixed {
		$stream = fopen($path, "c");
		if($stream === false) {
			throw new RuntimeException("Cannot open lock $path");
		}
		try {
			if(!flock($stream, LOCK_EX | ($nonblocking ? LOCK_NB : 0))) {
				return null;
			}
			return $action();
		}
		finally {
			fclose($stream);
		}
	}

	public function checkLink(string $path, string $target):void {
		if((file_exists($path) || is_link($path)) && !(is_link($path) && readlink($path) === $target)) {
			throw new RuntimeException("$path already exists with a different target; inspect it first.");
		}
	}

	public function link(string $path, string $target):void {
		$this->checkLink($path, $target);
		if(!is_link($path) && !symlink($target, $path)) {
			throw new RuntimeException("Cannot link $path");
		}
	}

	public function installLibraries(string $repository):void {
		$this->directory($this->path("libraries"));
		foreach(["Runtime.php", "Nginx.php", "Provision.php", "Zone.php"] as $file) {
			$this->atomic($this->path("libraries") . "/$file", $this->read("$repository/service/php/$file"));
		}
	}

	/** @param list<string> $arguments @param list<string> $allowed @return array<string,string> */
	public static function options(array $arguments, array $allowed):array {
		$options = [];
		while($arguments) {
			$key = array_shift($arguments);
			if(!in_array($key, $allowed, true) || !$arguments || isset($options[$key])) {
				throw new InvalidArgumentException("Unexpected or incomplete option: $key");
			}
			$options[$key] = array_shift($arguments);
		}
		return $options;
	}
}
