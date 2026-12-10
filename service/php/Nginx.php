<?php
namespace Authwave\Service;

use RuntimeException;
use Throwable;

class Nginx {
	public function __construct(private Runtime $runtime) {
	}

	public function reload():void {
		$this->runtime->command(["/usr/sbin/nginx", "-t"]);
		$this->runtime->command(["/usr/bin/systemctl", "reload", "nginx"]);
	}

	public function install(string $repository, string $socket, string $group):void {
		$r = $this->runtime;
		if(!is_file("$repository/service/nginx/provider.conf")) {
			throw new RuntimeException("Run install using bin/authwave-nginx from the checkout.");
		}
		if(!str_starts_with($socket, "/") || !file_exists($socket) || filetype($socket) !== "socket") {
			throw new RuntimeException("Supply the absolute path of a running PHP-FPM Unix socket.");
		}
		$worker = posix_getgrnam($group);
		if($worker === false) {
			throw new RuntimeException("Unknown nginx worker group: $group");
		}
		$links = [$r->path("alias") => $repository,
			$r->path("site") => $r->path("alias") . "/service/nginx/provider.conf",
			$r->path("socket") => $socket, $r->path("renewHook") => $r->path("nginxHelper")];
		// Logos are stored outside www. Publish only the upload directory, using
		// a relative link that also works for the separately configured admin host.
		$r->directory("$repository/data/upload");
		$r->directory("$repository/www/data");
		$uploadLink = "$repository/www/data/upload";
		if(!is_link($uploadLink)
		|| realpath($uploadLink) !== realpath("$repository/data/upload")) {
			$links[$uploadLink] = "../../data/upload";
		}
		foreach($links as $path => $target) {
			$r->checkLink($path, $target);
		}
		$r->directory($r->path("tls"), 0750);
		chown($r->path("tls"), 0);
		chgrp($r->path("tls"), $worker["gid"]);
		chmod($r->path("tls"), 0750);
		$r->directory("$repository/service/nginx/hosts");
		$r->directory(dirname($r->path("renewHook")));
		$created = [];
		try {
			foreach($links as $path => $target) {
				if(!is_link($path)) {
					$r->link($path, $target);
					$created []= $path;
				}
			}
			$this->reload();
			$r->installLibraries($repository);
			$r->atomic($r->path("nginxHelper"), $r->read("$repository/bin/authwave-nginx"), 0755);
		}
		catch(Throwable $error) {
			foreach(array_reverse($created) as $path) {
				unlink($path);
			}
			throw $error;
		}
		echo "Installed repository and PHP socket symlinks; nginx reloaded.\n";
	}

	public function entry(string $name):string {
		$directory = $this->runtime->path("alias") . "/service/nginx/hosts";
		if(!is_dir($directory) || !is_dir($this->runtime->path("tls"))) {
			throw new RuntimeException("Install the nginx service first.");
		}
		$file = strlen($name) <= 240 ? $name
			: substr($name, 0, 200) . "-" . substr(hash("sha256", $name), 0, 16);
		return "$directory/$file.conf";
	}

	public function publish(string $name, string $lineage):void {
		Runtime::hostname($name, false);
		$r = $this->runtime;
		$mapping = $this->entry($name);
		$certificate = $r->read("$lineage/fullchain.pem");
		$key = $r->read("$lineage/privkey.pem");
		$group = filegroup($r->path("tls"));
		$generation = $r->path("tls") . "/" . substr($name, 0, 200) . "-" . bin2hex(random_bytes(8));
		if(!mkdir($generation, 0750)) {
			throw new RuntimeException("Cannot create TLS snapshot.");
		}
		$old = is_file($mapping) ? $r->read($mapping) : null;
		try {
			chown($generation, 0);
			chgrp($generation, $group);
			chmod($generation, 0750);
			$r->atomic("$generation/fullchain.pem", $certificate, 0640);
			$r->atomic("$generation/privkey.pem", $key, 0640);
			foreach(["fullchain.pem", "privkey.pem"] as $file) {
				chown("$generation/$file", 0);
				chgrp("$generation/$file", $group);
			}
			$match = $r->command(["/usr/bin/openssl", "x509", "-in", "$generation/fullchain.pem",
				"-noout", "-checkhost", $name]);
			if(!str_contains($match["output"], "does match certificate")) {
				throw new RuntimeException("Certificate does not cover the requested hostname.");
			}
			$r->command(["/usr/bin/openssl", "x509", "-in", "$generation/fullchain.pem",
				"-noout", "-checkend", "0"]);
			$public = $r->command(["/usr/bin/openssl", "x509", "-in", "$generation/fullchain.pem",
				"-pubkey", "-noout"]);
			$actual = $r->command(["/usr/bin/openssl", "pkey", "-in", "$generation/privkey.pem", "-pubout"]);
			if($public["output"] !== $actual["output"]) {
				throw new RuntimeException("Certificate and private key do not match.");
			}
			$r->atomic($mapping, "$name " . basename($generation) . ";\n");
			$this->reload();
		}
		catch(Throwable $error) {
			if($old === null) {
				if(is_file($mapping)) {
					unlink($mapping);
				}
			}
			else {
				$r->atomic($mapping, $old);
			}
			foreach(glob("$generation/*") as $file) {
				unlink($file);
			}
			rmdir($generation);
			throw $error;
		}
		// Retain old generations while workers from previous configurations drain.
		echo "Published certificate and enabled $name.\n";
	}

	public function disable(string $name):void {
		Runtime::hostname($name, false);
		$file = $this->entry($name);
		if(!is_file($file)) {
			return;
		}
		$old = $this->runtime->read($file);
		unlink($file);
		try {
			$this->reload();
		}
		catch(Throwable $error) {
			$this->runtime->atomic($file, $old);
			throw $error;
		}
		echo "Disabled $name; certificate generations retained for existing workers.\n";
	}

	/** @param list<string> $arguments */
	public function main(array $arguments, string $repository):void {
		$r = $this->runtime;
		$action = array_shift($arguments) ?? (getenv("RENEWED_LINEAGE") ? "deploy" : "help");
		$r->locked($r->path("nginxLock"), function()use($action, $arguments, $repository, $r):void {
			if($action === "install") {
				$options = Runtime::options($arguments, ["--php-socket", "--worker-group"]);
				$this->install($repository, $options["--php-socket"] ?? "",
					$options["--worker-group"] ?? "www-data");
			}
			elseif($action === "enable") {
				$name = Runtime::hostname(array_shift($arguments) ?? "", false);
				$options = Runtime::options($arguments, ["--lineage"]);
				$lineage = $options["--lineage"] ?? $r->path("certbotLive") . "/$name";
				if(!str_starts_with($lineage, "/") || dirname($lineage) !== $r->path("certbotLive")) {
					throw new RuntimeException("The lineage must be directly under /etc/letsencrypt/live.");
				}
				$this->publish($name, $lineage);
			}
			elseif($action === "disable" && count($arguments) === 1) {
				$this->disable($arguments[0]);
			}
			elseif($action === "deploy" && !$arguments) {
				$lineage = getenv("RENEWED_LINEAGE") ?: "";
				$domains = preg_split('/\s+/', trim(getenv("RENEWED_DOMAINS") ?: ""),
					flags: PREG_SPLIT_NO_EMPTY);
				if(!str_starts_with($lineage, "/") || !$domains) {
					throw new RuntimeException("Missing Certbot deploy environment.");
				}
				foreach($domains as $name) {
					if(str_starts_with($name, "*.")) {
						continue;
					}
					Runtime::hostname($name, false);
					if(is_file($this->entry($name))) {
						$this->publish($name, $lineage);
					}
				}
			}
			else {
				throw new RuntimeException("Usage: authwave-nginx install --php-socket PATH "
					. "[--worker-group GROUP] | enable HOST [--lineage PATH] | disable HOST | deploy");
			}
		});
	}
}
