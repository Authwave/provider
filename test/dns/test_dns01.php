<?php
use Authwave\Service\{Runtime, Zone};
use Authwave\Service\Test\Test;

require dirname(__DIR__) . "/ServiceTestSupport.php";
require dirname(__DIR__, 2) . "/service/php/Runtime.php";
require dirname(__DIR__, 2) . "/service/php/Zone.php";

$runtime = new Runtime();
$zone = new Zone($runtime);
$runtime->directory("/var/lib/nsd");
file_put_contents("/var/lib/nsd/zone.list", "# NSD zone list\n# name pattern\nadd migrated.example.com authwave\ndel removed.example.com authwave\n");
$process = null;
$start = function()use(&$process, $runtime):void {
	$process = proc_open(["/usr/local/bin/authwave-nsd-entrypoint"], [0 => ["file", "/dev/null", "r"],
		1 => ["file", "/var/lib/nsd/test.log", "a"], 2 => ["file", "/var/lib/nsd/test.log", "a"]], $pipes);
	for($attempt = 0; $attempt < 100; $attempt++) {
		if($runtime->command(["/usr/sbin/nsd-control", "status"], 2, false)["code"] === 0) return;
		if(!proc_get_status($process)["running"]) throw new RuntimeException(file_get_contents("/var/lib/nsd/test.log"));
		usleep(50000);
	}
	throw new RuntimeException("NSD did not start.");
};
$stop = function()use(&$process):void { if(is_resource($process)) { proc_terminate($process); proc_close($process); $process = null; } };
register_shutdown_function($stop);
$start();
$run = fn(array $args, bool $check = true):array => $runtime->command(["/usr/local/bin/authwave-zone", ...$args], check: $check);
$values = fn(string $name, string $type):array => $zone->query("127.0.0.1", $name, $type, true);
$await = function(string $name, string $type, array $expected)use($values):void {
	sort($expected);
	for($attempt = 0; $attempt < 100; $attempt++) {
		$actual = $values($name, $type); sort($actual);
		if($actual === $expected) return;
		usleep(50000);
	}
	Test::same($expected, $actual);
};

Test::run("existing registrations migrate with shared records", function()use($await):void {
	$await("migrated.example.com", "A", ["67.207.70.225"]);
	$await("authwave-confirmation.migrated.example.com", "TXT", ["dev-2611"]);
	Test::check(!is_file("/var/lib/nsd/zones/removed.example.com.zone"));
});

Test::run("concurrent challenges preserve tokens and isolate domains", function()use($run, $await, $values):void {
	$name = "parallel.example.com";
	$run(["addzone", $name]);
	$await($name, "A", ["67.207.70.225"]);
	$tokens = array_map(fn(string $letter):string => str_repeat($letter, 43), str_split("abcde"));
	$processes = [];
	foreach($tokens as $token) $processes []= proc_open(["/usr/local/bin/authwave-zone", "acme-add", $name, $token],
		[0 => ["file", "/dev/null", "r"], 1 => ["file", "/dev/null", "w"], 2 => ["file", "/dev/null", "w"]], $pipes);
	foreach($processes as $process) Test::same(0, proc_close($process));
	$await("_acme-challenge.$name", "TXT", $tokens);
	Test::same([], $values("_acme-challenge.migrated.example.com", "TXT"));
	$run(["acme-add", $name, $tokens[0]]);
	$run(["acme-remove", $name, $tokens[0]]);
	$run(["acme-remove", $name, $tokens[0]]);
	$await("_acme-challenge.$name", "TXT", array_slice($tokens, 1));
	foreach(array_slice($tokens, 1) as $token) $run(["acme-remove", $name, $token]);
	$await("_acme-challenge.$name", "TXT", []);
	$run(["delzone", $name]); $run(["delzone", $name]);
	Test::check(!is_file("/var/lib/nsd/zones/$name.zone"));
});

Test::run("invalid hosts, tokens and unregistered challenges are rejected", function()use($run):void {
	foreach(["../escape.com", "ns1.authwave.com", "foo.test", "foo..com", "foo.com."] as $name) {
		Test::check($run(["addzone", $name], false)["code"] !== 0);
	}
	Test::check($run(["acme-add", "absent.example.com", str_repeat("a", 43)], false)["code"] !== 0);
	Test::check($run(["acme-add", "migrated.example.com", '"' . "\n@ IN TXT bad"], false)["code"] !== 0);
});

Test::run("invalid zones cannot replace a valid zone file", function()use($zone):void {
	$path = $zone->zonePath("migrated.example.com");
	$before = file_get_contents($path);
	file_put_contents("/tmp/invalid.template", "invalid zone data\n");
	$invalid = new Zone(new Runtime(["zoneTemplate" => "/tmp/invalid.template"]));
	Test::throws(fn() => $invalid->writeZone("migrated.example.com", [str_repeat("a", 43)], true));
	Test::same($before, file_get_contents($path));
});

Test::run("foreign patterns cannot be adopted", function():void {
	$r = new Runtime(execute: fn():array => ["code" => 0, "output" => "pattern: foreign\n"]);
	$foreign = new Zone($r);
	Test::throws(fn() => $foreign->main(["addzone", "foreign.example.com"]));
	Test::throws(fn() => $foreign->main(["acme-add", "foreign.example.com", str_repeat("a", 43)]));
});

Test::run("delegation checks require both nameservers, address and marker", function():void {
	$missing = false;
	$r = new Runtime(execute: function(array $args)use(&$missing):array {
		if($args[0] === "/usr/sbin/nsd-control") return ["code" => 0, "output" => "pattern: authwave\n"];
		$name = $args[5]; $type = $args[6];
		$data = match($type) { "NS" => $missing ? ["ns1.authwave.com."] : ["ns1.authwave.com.", "ns2.authwave.com."],
			"A" => ["67.207.70.225"], "TXT" => ['"dev-2611"'] };
		$output = ";; status: NOERROR\n;; flags: qr aa;\n";
		foreach($data as $value) $output .= "$name. 300 IN $type $value\n";
		return ["code" => 0, "output" => $output];
	});
	$checker = new Zone($r);
	Test::check($checker->checkDelegation("migrated.example.com"));
	$missing = true;
	Test::same(3, $checker->main(["check-delegation", "migrated.example.com"]));
});

Test::run("TXT propagation requires exact owner and authoritative flag", function():void {
	$token = str_repeat("a", 43);
	$queries = 0;
	$r = new Runtime(execute: function(array $args)use($token, &$queries):array {
		$queries++;
		return ["code" => 0, "output" => ";; status: NOERROR\n;; flags: qr aa;\n_acme-challenge.migrated.example.com. 60 IN TXT \"$token\"\n"];
	});
	$checker = new Zone($r);
	$checker->waitDns("migrated.example.com", $token, 1);
	Test::same(4, $queries);
	Test::same([], $checker->query("127.0.0.1", "other.example.com", "TXT", true));
	Test::throws(fn() => $checker->waitDns("migrated.example.com", $token, 0));
	$referral = new Zone(new Runtime(execute: fn():array => ["code" => 0,
		"output" => ";; status: NOERROR\n;; flags: qr;\n_acme-challenge.migrated.example.com. 60 IN TXT \"$token\"\n"]));
	Test::same([], $referral->query("ns1.authwave.com", "_acme-challenge.migrated.example.com", "TXT", true));
});

Test::run("restart preserves zone registrations and active challenge values", function()use($run, $await, $start, $stop):void {
	$name = "restart.example.com";
	$run(["addzone", $name]); $await($name, "A", ["67.207.70.225"]);
	$run(["acme-add", $name, str_repeat("z", 43)]);
	$await("_acme-challenge.$name", "TXT", [str_repeat("z", 43)]);
	$stop(); $start();
	$await($name, "A", ["67.207.70.225"]);
	$await("_acme-challenge.$name", "TXT", [str_repeat("z", 43)]);
});

Test::run("shell Certbot hook normalises wildcard and cleans up after timeout", function()use($runtime):void {
	$directory = "/tmp/authwave-hook-test"; mkdir($directory);
	$fake = "$directory/docker";
	file_put_contents($fake, "#!/bin/sh\nprintf '%s\\n' \"\$*\" >> '$directory/calls'\ncase \"\$*\" in *acme-wait*) exit 1;; esac\n");
	chmod($fake, 0755);
	file_put_contents("$directory/hook", str_replace("/usr/bin/docker", $fake, file_get_contents("/repo/bin/authwave-certbot")));
	$result = $runtime->command(["/usr/bin/env", "CERTBOT_IDENTIFIER=*.migrated.example.com",
		"CERTBOT_VALIDATION=" . str_repeat("a", 43), "/bin/bash", "$directory/hook", "auth"], check: false);
	Test::check($result["code"] !== 0);
	$calls = file_get_contents("$directory/calls");
	Test::check(str_contains($calls, "acme-add migrated.example.com"));
	Test::check(str_contains($calls, "acme-wait migrated.example.com"));
	Test::check(str_contains($calls, "acme-remove migrated.example.com"));
	Test::check(!str_contains($calls, "*.migrated"));
});

$stop();
Test::finish();
