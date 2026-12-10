<?php
namespace Authwave\Test\Service;

use Authwave\Service\{Runtime, Provision};
use Closure;
use PHPUnit\Framework\TestCase;
use RuntimeException;

require_once dirname(__DIR__, 3) . "/service/php/Runtime.php";
require_once dirname(__DIR__, 3) . "/service/php/Provision.php";

class ProvisionTest extends TestCase {
	private string $directory;
	private Runtime $runtime;
	private Provision $worker;
	private array $commands;
	private ?Closure $onCommand;
	private string $host = "login.example.com";

	protected function setUp():void {
		$this->directory = sys_get_temp_dir() . "/authwave-worker-" . bin2hex(random_bytes(8));
		mkdir($this->directory);
		mkdir($this->directory . "/queue");
		file_put_contents($this->directory . "/config.json", '{"email":"certbot@example.com"}');
		$this->commands = [];
		$this->onCommand = null;
		$this->runtime = new Runtime($this->paths(), function(array $arguments):array {
			$this->commands []= $arguments;
			if($this->onCommand) return ($this->onCommand)($arguments);
			return ["code" => 0, "output" => $arguments[0] === "/usr/bin/curl" ? "200" : ""];
		});
		$this->worker = new Provision($this->runtime);
		ob_start();
	}

	private function paths():array {
		return ["state" => "$this->directory/queue", "config" => "$this->directory/config.json",
			"queueLock" => "$this->directory/queue.lock", "workerLock" => "$this->directory/worker.lock",
			"certbotAccounts" => "$this->directory/accounts"];
	}

	protected function tearDown():void {
		ob_end_clean();
		foreach(glob($this->directory . "/queue/*") as $file) unlink($file);
		rmdir($this->directory . "/queue");
		foreach(glob($this->directory . "/*") as $file) unlink($file);
		rmdir($this->directory);
	}

	public function testSaveQueuesImmediatelyAndWorkerActivatesHttps():void {
		$this->worker->enqueue($this->host);
		self::assertSame([], $this->commands);
		self::assertSame("pending", $this->worker->read($this->host)["status"]);
		$this->worker->run();
		self::assertSame("ready", $this->worker->read($this->host)["status"]);
		self::assertSame(["addzone", $this->host], array_slice($this->commands[0], -2));
		self::assertSame(["check-delegation", $this->host], array_slice($this->commands[1], -2));
		self::assertContains("--keep-until-expiring", $this->commands[2]);
		self::assertNotContains("--force-renewal", $this->commands[2]);
		self::assertContains(Provision::certificateName($this->host), $this->commands[2]);
		self::assertSame(["/usr/local/sbin/authwave-nginx", "enable", $this->host], array_slice($this->commands[3], 0, 3));
		self::assertSame("/usr/bin/curl", $this->commands[4][0]);
	}

	public function testDnsPropagationWaitDoesNotRequestCertificatesOrExhaustRetries():void {
		$this->worker->enqueue($this->host);
		$this->onCommand = fn(array $arguments):array => ["code" => in_array("check-delegation", $arguments) ? 3 : 0, "output" => ""];
		$this->worker->run();
		$job = $this->worker->read($this->host);
		self::assertSame("waiting_dns", $job["status"]);
		self::assertSame(0, $job["failures"]);
		self::assertCount(2, $this->commands);
		$this->worker->run();
		self::assertCount(2, $this->commands);
	}

	public function testConfiguredCertbotAccountIsPassedToNoninteractiveIssuance():void {
		$account = str_repeat("a", 32);
		file_put_contents($this->directory . "/config.json", json_encode([
			"email" => "certbot@example.com", "account" => $account]));
		$this->worker->enqueue($this->host);
		$this->worker->run();
		$arguments = $this->commands[2];
		$index = array_search("--account", $arguments, true);
		self::assertNotFalse($index);
		self::assertSame($account, $arguments[$index + 1]);
		self::assertSame("ready", $this->worker->read($this->host)["status"]);
	}

	public function testInstallerRequiresExplicitSelectionForMultipleAccounts():void {
		$directory = $this->directory . "/accounts";
		$first = str_repeat("a", 32);
		$second = str_repeat("b", 32);
		mkdir($directory);
		try {
			self::assertNull($this->worker->selectAccount(null));
			mkdir("$directory/$first");
			file_put_contents("$directory/$first/regr.json", "{}");
			self::assertSame($first, $this->worker->selectAccount(null));
			mkdir("$directory/$second");
			file_put_contents("$directory/$second/regr.json", "{}");
			self::assertSame($second, $this->worker->selectAccount($second));
			try {
				$this->worker->selectAccount(null);
				self::fail("Ambiguous account selection was accepted.");
			}
			catch(RuntimeException $error) {
				self::assertStringContainsString("--account", $error->getMessage());
			}
			try {
				$this->worker->selectAccount("4c0e");
				self::fail("An abbreviated account ID was accepted.");
			}
			catch(RuntimeException $error) {
				self::assertStringContainsString("full 32-character", $error->getMessage());
			}
		}
		finally {
			foreach([$first, $second] as $account) {
				if(is_file("$directory/$account/regr.json")) unlink("$directory/$account/regr.json");
				if(is_dir("$directory/$account")) rmdir("$directory/$account");
			}
			rmdir($directory);
		}
	}

	public function testFailuresBackOffAndSavingFailedDeploymentRetries():void {
		$this->worker->enqueue($this->host);
		$this->onCommand = fn(array $args):array => ["code" => $args[0] === "/usr/bin/certbot" ? 1 : 0, "output" => "ACME unavailable"];
		$this->worker->run();
		$job = $this->worker->read($this->host);
		self::assertSame("retrying", $job["status"]);
		self::assertSame(1, $job["failures"]);
		self::assertGreaterThanOrEqual(time() + 59, $job["nextAttempt"]);
		$this->worker->update($job, ["failures" => Provision::MAX_FAILURES - 1, "nextAttempt" => 0]);
		$this->worker->run();
		self::assertSame("failed", $this->worker->read($this->host)["status"]);
		$this->worker->enqueue($this->host);
		$this->onCommand = null;
		$this->worker->run();
		self::assertSame("ready", $this->worker->read($this->host)["status"]);
	}

	public function testRepeatedSavesAndReadyHostsDoNotDuplicateWork():void {
		$this->worker->enqueue($this->host);
		$revision = $this->worker->read($this->host)["revision"];
		$this->worker->enqueue($this->host);
		self::assertSame($revision, $this->worker->read($this->host)["revision"]);
		$this->worker->run();
		$count = count($this->commands);
		$this->worker->enqueue($this->host);
		$this->worker->run();
		self::assertCount($count, $this->commands);
		$this->worker->enqueue($this->host, force: true);
		self::assertNotSame($revision, $this->worker->read($this->host)["revision"]);
	}

	public function testDeletionDisablesNginxAndRemovesDns():void {
		$this->worker->enqueue($this->host);
		$this->worker->enqueue($this->host, "absent");
		$this->worker->run();
		self::assertSame("removed", $this->worker->read($this->host)["status"]);
		self::assertSame(["/usr/local/sbin/authwave-nginx", "disable", $this->host], $this->commands[0]);
		self::assertSame(["delzone", $this->host], array_slice($this->commands[1], -2));
	}

	public function testDeletionDuringIssuanceCannotActivateStaleHost():void {
		$this->worker->enqueue($this->host);
		$this->onCommand = function(array $args):array {
			if($args[0] === "/usr/bin/certbot") $this->worker->enqueue($this->host, "absent");
			return ["code" => 0, "output" => ""];
		};
		$this->worker->run();
		self::assertCount(3, $this->commands);
		$this->onCommand = null;
		$this->worker->run();
		self::assertSame("removed", $this->worker->read($this->host)["status"]);
	}

	public function testDeletionDuringReadinessCheckDisablesStaleHost():void {
		$this->worker->enqueue($this->host);
		$this->onCommand = function(array $args):array {
			if($args[0] === "/usr/bin/curl") $this->worker->enqueue($this->host, "absent");
			return ["code" => 0, "output" => "200"];
		};
		$this->worker->run();
		self::assertSame(["/usr/local/sbin/authwave-nginx", "disable", $this->host], end($this->commands));
	}

	public function testRestartRecoversExistingJsonJobsIncludingInProgressWork():void {
		$this->worker->enqueue($this->host);
		$job = $this->worker->read($this->host);
		$this->worker->update($job, ["status" => "working"]);
		$restarted = new Provision($this->runtime);
		$restarted->run();
		self::assertSame("ready", $restarted->read($this->host)["status"]);
	}

	public function testConcurrentSavesPublishOneCompleteJob():void {
		$source = dirname(__DIR__, 3) . "/service/php";
		$script = "$this->directory/enqueue.php";
		file_put_contents($script, '<?php require ' . var_export("$source/Runtime.php", true)
			. '; require ' . var_export("$source/Provision.php", true)
			. '; (new \\Authwave\\Service\\Provision(new \\Authwave\\Service\\Runtime('
			. var_export($this->paths(), true) . ')))->enqueue("login.example.com");');
		$processes = [];
		for($i = 0; $i < 5; $i++) {
			$processes []= proc_open([PHP_BINARY, $script], [0 => ["file", "/dev/null", "r"],
				1 => ["file", "/dev/null", "w"], 2 => ["file", "/dev/null", "w"]], $pipes);
		}
		foreach($processes as $process) self::assertSame(0, proc_close($process));
		self::assertCount(1, glob($this->directory . "/queue/*.json"));
		self::assertSame("pending", $this->worker->read($this->host)["status"]);
		self::assertSame(0644, fileperms($this->worker->jobPath($this->host)) & 0777);
	}

	public function testInvalidHostsCannotCreateJobs():void {
		foreach(["../etc/passwd", "ns1.authwave.com", "localhost", "login.test", "a.com:443"] as $host) {
			try { $this->worker->enqueue($host); self::fail("Invalid hostname accepted"); }
			catch(\InvalidArgumentException) {}
		}
		self::assertSame([], glob($this->directory . "/queue/*.json"));
	}

	public function testRuntimeCapturesLargeOutputAndTimesOutCommands():void {
		$runtime = new Runtime();
		$result = $runtime->command([PHP_BINARY, "-r", 'echo str_repeat("x", 100000);']);
		self::assertSame(100000, strlen($result["output"]));
		$this->expectException(RuntimeException::class);
		$runtime->command([PHP_BINARY, "-r", 'sleep(3);'], 1);
	}
}
