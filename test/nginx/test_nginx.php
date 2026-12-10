<?php
use Authwave\Service\{Runtime, Nginx, Provision};
use Authwave\Service\Test\Test;

require dirname(__DIR__) . "/ServiceTestSupport.php";
foreach(["Runtime", "Nginx", "Provision"] as $class) require dirname(__DIR__, 2) . "/service/php/$class.php";
$native = new Runtime();
$repository = "/opt/provider checkout " . bin2hex(random_bytes(6));
function copyTree(string $source, string $destination):void {
	mkdir($destination, 0755, true);
	foreach(scandir($source) as $name) {
		if(in_array($name, [".", ".."])) continue;
		if(is_dir("$source/$name")) copyTree("$source/$name", "$destination/$name");
		else copy("$source/$name", "$destination/$name");
	}
}
copyTree("/repo/service/nginx", "$repository/service/nginx");
copyTree("/repo/service/php", "$repository/service/php");
copyTree("/repo/service/provisioning", "$repository/service/provisioning");
mkdir("$repository/bin"); mkdir("$repository/www");
foreach(["authwave-nginx", "authwave-provision", "authwave-certbot", "authwave-dns"] as $file) {
	copy("/repo/bin/$file", "$repository/bin/$file"); chmod("$repository/bin/$file", 0755);
}
file_put_contents("$repository/www/asset.txt", "static asset");
file_put_contents("$repository/www/exposed.php", "private PHP source");
$configuration = file_get_contents("/etc/nginx/nginx.conf");
file_put_contents("/etc/nginx/nginx.conf", str_replace("worker_processes auto;", "worker_processes 1;", $configuration));
$socket = "/run/authwave-test.sock";
$fastcgi = proc_open([PHP_BINARY, "/repo/test/nginx/fastcgi.php", $socket],
	[0 => ["file", "/dev/null", "r"], 1 => ["file", "$repository/fastcgi.log", "a"], 2 => ["file", "$repository/fastcgi.log", "a"]], $pipes);
for($attempt = 0; $attempt < 100 && !file_exists($socket); $attempt++) usleep(20000);
$running = false;
$runtime = new Runtime(execute: function(array $args, int $timeout)use($native, &$running):array {
	if($args[0] === "/usr/bin/systemctl") {
		if(($args[1] ?? "") === "reload" && $running) {
			$pid = trim(file_get_contents("/run/nginx.pid"));
			$children = "/proc/$pid/task/$pid/children";
			$old = preg_split('/\s+/', trim(file_get_contents($children)));
			$native->command(["/usr/sbin/nginx", "-s", "reload"]);
			for($i = 0; $i < 200; $i++) {
				$current = preg_split('/\s+/', trim(file_get_contents($children)));
				if($current && !array_intersect($current, $old)) break;
				usleep(10000);
			}
		}
		return ["code" => 0, "output" => ""];
	}
	return $native->command($args, $timeout, false);
});
$nginx = new Nginx($runtime);
$nginx->install($repository, $socket, "www-data");
$process = proc_open(["/usr/sbin/nginx", "-g", "daemon off;"],
	[0 => ["file", "/dev/null", "r"], 1 => ["file", "$repository/nginx.log", "a"], 2 => ["file", "$repository/nginx.log", "a"]], $pipes);
$running = true;
register_shutdown_function(function()use(&$process, &$fastcgi):void {
	foreach([$process, $fastcgi] as $child) if(is_resource($child)) { proc_terminate($child); proc_close($child); }
	$process = $fastcgi = null;
});
for($i = 0; $i < 100 && !is_file("/run/nginx.pid"); $i++) usleep(20000);
$certificate = function(string $name, ?string $identity = null)use($native):string {
	$directory = "/etc/letsencrypt/live/$name";
	$native->directory($directory);
	$native->command(["/usr/bin/openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes",
		"-days", "2", "-subj", "/CN=" . ($identity ?? $name), "-addext", "subjectAltName=DNS:" . ($identity ?? $name),
		"-keyout", "$directory/privkey.pem", "-out", "$directory/fullchain.pem"]);
	return $directory;
};
$first = "login.one.example.com"; $second = "login.two.example.com";
foreach([$first, $second] as $name) $nginx->publish($name, $certificate($name));
$request = function(string $name, string $path = "/", ?string $host = null, bool $https = true)use($native):array {
	$port = $https ? 443 : 80;
	$args = ["/usr/bin/curl", "--silent", "--max-time", "5", "--include", "--resolve", "$name:$port:127.0.0.1"];
	if($https) array_push($args, "--cacert", "/etc/letsencrypt/live/$name/fullchain.pem");
	if($host) array_push($args, "--header", "Host: $host");
	$args []= ($https ? "https" : "http") . "://$name$path";
	return $native->command($args, 10, false);
};

Test::run("checkout-independent symlinks and static-file protections", function()use($repository, $socket, $request, $first):void {
	Test::same($repository, realpath("/etc/nginx/authwave"));
	Test::same($socket, realpath("/etc/nginx/authwave-php.sock"));
	Test::same("$repository/service/nginx/provider.conf", realpath("/etc/nginx/sites-enabled/authwave-provider"));
	Test::check(str_contains($request($first, "/asset.txt")["output"], "static asset"));
	Test::check(str_contains($request($first, "/exposed.php")["output"], "404"));
});

Test::run("saved PNG logos remain accessible from the public upload URL", function()use($repository, $request, $first, $nginx, $socket):void {
	$directory = "$repository/data/upload/logo-test";
	mkdir($directory);
	$png = base64_decode("iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aX1kAAAAASUVORK5CYII=");
	file_put_contents("$directory/logo.version.png", $png);
	Test::same("../../data/upload", readlink("$repository/www/data/upload"));
	Test::same(realpath("$repository/data/upload"), realpath("$repository/www/data/upload"));
	Test::check(!is_link("$repository/www/data"));
	foreach(range(1, 2) as $attempt) {
		$result = $request($first, "/data/upload/logo-test/logo.version.png");
		Test::same(0, $result["code"]);
		Test::check(str_contains($result["output"], "200 OK"));
		Test::check(str_contains($result["output"], "Content-Type: image/png"));
		Test::same($png, explode("\r\n\r\n", $result["output"], 2)[1]);
	}
	// Existing build-generated absolute links are valid and must be retained.
	unlink("$repository/www/data/upload");
	symlink("$repository/data/upload", "$repository/www/data/upload");
	$nginx->install($repository, $socket, "www-data");
	Test::same("$repository/data/upload", readlink("$repository/www/data/upload"));
});

Test::run("separate SNI certificates preserve PHP hostname and complete URI", function()use($request, $first, $second):void {
	foreach([$first, $second] as $name) {
		$result = $request($name, "/login/?a=one%20two&b=3");
		Test::same(0, $result["code"]);
		Test::check(str_contains($result["output"], "200 OK"));
		$json = json_decode(explode("\r\n\r\n", $result["output"], 2)[1], true, flags: JSON_THROW_ON_ERROR);
		Test::same($name, $json["SERVER_NAME"]);
		Test::same("/login/?a=one%20two&b=3", $json["REQUEST_URI"]);
		Test::same("/etc/nginx/authwave/vendor/phpgt/webengine/go.php", $json["SCRIPT_FILENAME"]);
		Test::check(str_contains($request($name)["output"], "200 OK"));
	}
});

Test::run("unknown SNI fails and mismatched HTTP Host is rejected", function()use($native, $request, $first, $second):void {
	$result = $native->command(["/usr/bin/curl", "--silent", "--insecure", "--resolve", "unknown.example.com:443:127.0.0.1",
		"https://unknown.example.com/"], check: false);
	Test::same(35, $result["code"]);
	Test::check(str_contains($request($first, host: $second)["output"], "421"));
});

Test::run("HTTP redirects preserve URL and unknown hosts do not redirect", function()use($request, $first):void {
	Test::check(str_contains($request($first, "/login/?a=1", https: false)["output"], "Location: https://$first/login/?a=1"));
	Test::same(52, $request("unknown.example.com", https: false)["code"]);
});

Test::run("existing explicit sites keep precedence", function()use($nginx, $request):void {
	$file = "/etc/nginx/conf.d/other-site.conf";
	file_put_contents($file, 'server { listen 80; server_name unrelated.example.com; return 200 "another site"; }');
	try { $nginx->reload(); Test::check(str_contains($request("unrelated.example.com", https: false)["output"], "another site")); }
	finally { unlink($file); $nginx->reload(); }
});

Test::run("wrong identity and mismatched private keys preserve the active mapping", function()use($nginx, $certificate, $first):void {
	$before = file_get_contents($nginx->entry($first));
	$wrong = $certificate("wrong.example.com");
	Test::throws(fn() => $nginx->publish($first, $wrong));
	Test::same($before, file_get_contents($nginx->entry($first)));
	$key = file_get_contents("/etc/letsencrypt/live/$first/privkey.pem");
	file_put_contents("/etc/letsencrypt/live/$first/privkey.pem", file_get_contents("$wrong/privkey.pem"));
	try { Test::throws(fn() => $nginx->publish($first, "/etc/letsencrypt/live/$first")); }
	finally { file_put_contents("/etc/letsencrypt/live/$first/privkey.pem", $key); }
	Test::same($before, file_get_contents($nginx->entry($first)));
});

Test::run("nginx validation failure restores the previous mapping", function()use($nginx, $repository, $first, $request):void {
	$before = file_get_contents($nginx->entry($first));
	$file = "$repository/service/nginx/conf.d/invalid.conf";
	file_put_contents($file, "unknown_directive;\n");
	try { Test::throws(fn() => $nginx->publish($first, "/etc/letsencrypt/live/$first")); }
	finally { unlink($file); }
	Test::same($before, file_get_contents($nginx->entry($first)));
	Test::check(str_contains($request($first, "/asset.txt")["output"], "static asset"));
});

Test::run("renewal publishes fresh certificate and disabling removes host", function()use($nginx, $certificate, $request):void {
	$name = "renew.example.com";
	$lineage = $certificate($name);
	$mask = umask(0077);
	try { $nginx->publish($name, $lineage); }
	finally { umask($mask); }
	$old = file_get_contents($nginx->entry($name));
	$certificate($name);
	putenv("RENEWED_LINEAGE=/etc/letsencrypt/live/$name"); putenv("RENEWED_DOMAINS=$name unrelated.example.com");
	try { $nginx->main([], "/unused"); }
	finally { putenv("RENEWED_LINEAGE"); putenv("RENEWED_DOMAINS"); }
	Test::check($old !== file_get_contents($nginx->entry($name)));
	Test::same(0, $request($name)["code"]);
	$nginx->disable($name);
	Test::same(52, $request($name, https: false)["code"]);
});

Test::run("installer is idempotent and preserves conflicting operator files", function()use($nginx, $repository, $socket, $runtime):void {
	$nginx->install($repository, $socket, "www-data");
	$file = "$repository/operator.conf"; file_put_contents($file, "operator configuration");
	$conflict = new Nginx(new Runtime(["site" => $file]));
	Test::throws(fn() => $conflict->install($repository, $socket, "www-data"));
	Test::same("operator configuration", file_get_contents($file));
	$name = implode(".", [str_repeat("a", 63), str_repeat("a", 63), str_repeat("a", 63), str_repeat("b", 60)]);
	Test::check(strlen(basename($nginx->entry(Runtime::hostname($name)))) <= 255);
});

Test::run("failed installation removes newly created symlinks", function()use($repository, $socket):void {
	$directory = "/tmp/failed-install"; mkdir($directory);
	$paths = ["alias" => "$directory/alias", "site" => "$directory/site", "socket" => "$directory/socket", "renewHook" => "$directory/renew"];
	$broken = new Nginx(new Runtime($paths, fn() => ["code" => 1, "output" => "invalid nginx configuration"]));
	Test::throws(fn() => $broken->install($repository, $socket, "www-data"));
	Test::same([], glob("$directory/*"));
});

Test::run("PHP installer and save helper queue worker through real HTTPS activation", function()use($repository, $runtime, $native, $certificate, $nginx, $request):void {
	// systemd, Docker and ACME are not run in this container. Only their external
	// boundaries are stubbed; queue scripts, certificate validation and nginx are real.
	foreach(["/usr/bin/docker", "/usr/bin/certbot", "/usr/bin/systemctl"] as $file) {
		file_put_contents($file, "#!/bin/sh\nexit 0\n"); chmod($file, 0755);
	}
	$worker = new Provision($runtime);
	$worker->install($repository, "certbot@example.com", str_repeat("a", 32));
	$worker->install($repository, "certbot@example.com");
	$config = json_decode(file_get_contents("/etc/authwave/provisioning.json"), true);
	Test::same(str_repeat("a", 32), $config["account"]);
	Test::same(0600, fileperms("/etc/authwave/provisioning.json") & 0777);
	Test::check(str_starts_with(file_get_contents("/usr/local/sbin/authwave-provision"), "#!/usr/bin/php"));
	$name = "queued.example.com";
	Test::same("running", trim($native->command(["$repository/bin/authwave-dns", "status"])["output"]));
	$native->command(["$repository/bin/authwave-dns", "addzone", $name]);
	Test::same("pending", $worker->read($name)["status"]);
	$simulate = new Runtime(execute: function(array $args, int $timeout)use($runtime, $native, $certificate, $nginx, $name):array {
		if($args[0] === "/usr/bin/certbot") {
			$source = $certificate($name);
			$destination = "/etc/letsencrypt/live/" . Provision::certificateName($name);
			$native->directory($destination);
			foreach(["fullchain.pem", "privkey.pem"] as $file) copy("$source/$file", "$destination/$file");
			return ["code" => 0, "output" => ""];
		}
		if($args[0] === "/usr/local/sbin/authwave-nginx") {
			if($args[1] === "enable") $nginx->publish($args[2], $args[4]);
			else $nginx->disable($args[2]);
			return ["code" => 0, "output" => ""];
		}
		if($args[0] === "/usr/bin/curl") {
			// Trust only this test's self-signed CA, while still exercising TLS and HTTP.
			array_push($args, "--cacert", "/etc/letsencrypt/live/$name/fullchain.pem", "--resolve", "$name:443:127.0.0.1");
		}
		return $runtime->command($args, $timeout, false);
	});
	$worker = new Provision($simulate);
	$worker->run();
	Test::same("ready", $worker->read($name)["status"]);
	Test::same(0, $request($name)["code"]);
	$native->command(["$repository/bin/authwave-dns", "delzone", $name]);
	$worker->run();
	Test::same("removed", $worker->read($name)["status"]);
	Test::same(52, $request($name, https: false)["code"]);
	$denied = $native->command(["/usr/sbin/runuser", "-u", "www-data", "--", "/usr/local/sbin/authwave-provision", "enqueue", "unauthorised.example.com"], check: false);
	Test::check($denied["code"] !== 0);
	Test::same(null, $worker->read("unauthorised.example.com"));
	$unit = "/etc/systemd/system/authwave-provision.timer";
	unlink($unit); file_put_contents($unit, "operator configuration");
	Test::throws(fn() => $worker->install($repository, "other@example.com"));
	Test::same("operator configuration", file_get_contents($unit));
});

Test::finish();
