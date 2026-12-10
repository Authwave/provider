<?php
namespace Authwave\Test\Dns;

use Authwave\Dns\ProvisioningStatus;
use PHPUnit\Framework\TestCase;

class ProvisioningStatusTest extends TestCase {
	public function testPublicHostWithoutJobExplainsHowToStart():void {
		$status = (new ProvisioningStatus("/missing-provisioning-directory"))->forHost("login.example.com");
		self::assertTrue($status["visible"]);
		self::assertFalse($status["active"]);
		self::assertStringContainsString("Save this deployment", $status["message"]);
	}

	public function testLocalHostsDoNotRequestHttpsSetup():void {
		foreach(["localhost:9090", "127.0.0.1", "login.test"] as $host) {
			self::assertFalse((new ProvisioningStatus())->forHost($host)["visible"]);
		}
	}

	public function testQueueStatesAreSafeAndPollOnlyWhileActive():void {
		$directory = sys_get_temp_dir() . "/authwave-status-" . bin2hex(random_bytes(8));
		mkdir($directory);
		$path = $directory . "/" . hash("sha256", "login.example.com") . ".json";
		try {
			foreach(["pending", "working", "waiting_dns", "retrying", "ready", "failed"] as $state) {
				file_put_contents($path, json_encode(["hostname" => "login.example.com", "status" => $state,
					"error" => "private operational details"]));
				$status = (new ProvisioningStatus($directory))->forHost("LOGIN.example.com:443");
				self::assertTrue($status["visible"]);
				self::assertSame(!in_array($state, ["ready", "failed"]), $status["active"]);
				self::assertSame($state === "ready", $status["ready"]);
				self::assertStringNotContainsString("private", $status["message"]);
			}
			file_put_contents($path, "broken JSON");
			self::assertStringContainsString("not been queued", (new ProvisioningStatus($directory))->forHost("login.example.com")["message"]);
		}
		finally {
			unlink($path);
			rmdir($directory);
		}
	}
}
