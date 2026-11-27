<?php
namespace Authwave\Test\Integration\Admin\Dashboard;

use Authwave\Admin\Dashboard\DashboardRepository;
use Authwave\Model\{Application, ApplicationDeployment, User};
use DateTimeImmutable;
use GT\Database\Connection\Settings;
use GT\Database\Database;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ActiveUserHistoryTest extends TestCase {
	private Database $database;
	private DateTimeImmutable $now;
	private User $actor;

	protected function setUp():void {
		$this->database = new Database(new Settings("query", "sqlite", ":memory:"));
		foreach(explode(";", file_get_contents("test/behat/database/schema/001-schema.sql")) as $sql) {
			if(trim($sql) !== "") $this->database->executeSql($sql);
		}
		$this->now = new DateTimeImmutable("2026-11-27 12:00:00 UTC");
		$this->database->executeSql("insert into Application(id,name) values ('app','App'),('other','Other')");
		$this->database->executeSql("insert into ApplicationDeployment(id,applicationId,title,secret,providerHost,clientHost,clientLoginPath) values ('dev','app','Development','s','dev.test','https://client.test','/'),('private','other','Private','s','private.test','https://private.test','/')");
		$this->database->executeSql("insert into UserAdmin values ('owner','app')");
		foreach(["alice", "bob", "carol", "peak1", "peak2", "peak3", "peak4", "peak5"] as $id) {
			$this->database->executeSql("insert into User(id,applicationDeploymentId,email) values (?,'dev',?)", [$id, "$id@example.test"]);
		}
		$this->database->executeSql("insert into User(id,applicationDeploymentId,email) values ('hidden','private','hidden@example.test')");
		$this->actor = new User("owner", new ApplicationDeployment("private", new Application("other", "Other", null),
			"Private", "s", "https://private.test", "/"), "owner@example.test");
	}

	private function session(string $id, string $user, string $start, string $end,
		?string $ended = null, ?string $lastActivity = null, ?int $idle = null, bool $managed = false):void {
		$this->database->executeSql("insert into UserSession(id,userId,createdAt,expiresAt,endedAt,lastActivityAt,idleTimeoutMinutes,managed) values (?,?,?,?,?,?,?,?)", [
			$id, $user, $start, $end, $ended, $lastActivity, $idle, (int)$managed,
		]);
	}

	private function fixtures():void {
		$this->session("alice-current", "alice", "2026-11-27 11:00:00", "2026-11-27 13:00:00");
		$this->session("alice-duplicate", "alice", "2026-11-27 11:30:00", "2026-11-27 14:00:00");
		$this->session("bob-ended", "bob", "2026-11-27 11:30:00", "2026-11-27 14:00:00", "2026-11-27 12:00:00");
		$this->session("carol-idle", "carol", "2026-11-27 11:45:00", "2026-11-27 14:00:00", null, "2026-11-27 11:49:00", 10, true);
		$this->session("carol-current", "carol", "2026-11-27 11:58:00", "2026-11-27 14:00:00", null, "2026-11-27 12:00:00", 30, true);
		$this->session("previous", "alice", "2026-11-26 11:00:00", "2026-11-26 13:00:00");
		foreach(["alice", "bob", "carol"] as $user) {
			$this->session("earlier-$user", $user, "2026-11-25 11:00:00", "2026-11-25 13:00:00");
		}
		foreach(range(1, 5) as $number) {
			$this->session("peak-$number", "peak$number", "2026-11-17 11:00:00", "2026-11-17 13:00:00");
		}
		$this->session("private", "hidden", "2026-11-27 11:00:00", "2026-11-27 14:00:00");
		$this->session("future", "bob", "2026-11-27 13:00:00", "2026-11-27 14:00:00");
	}

	public function testCountsDistinctUsersAndComparesMatchingPeriodEndpointsWithRecordedPeak():void {
		$this->fixtures();
		$sut = new DashboardRepository($this->database->queryCollection("dashboard"));
		$history = $sut->activeUsers($this->actor, "app", "24h", now: $this->now);
		self::assertSame(2, $history->current);
		self::assertSame(5, $history->peak);
		self::assertSame([2, 1, 3], array_column($history->series, "count"));
		self::assertCount(25, $history->labels);
		self::assertSame(1, $history->series[0]["values"][0]);
		self::assertSame(2, $history->series[0]["values"][24]);
		self::assertSame("2026-11-27T12:00:00+00:00", $history->series[0]["to"]);
		self::assertSame("2026-11-26T12:00:00+00:00", $history->series[1]["to"]);
		self::assertSame("2026-11-25T12:00:00+00:00", $history->series[2]["to"]);
		self::assertStringNotContainsString("@example.test", json_encode($history));
	}

	public function testExpiredIdleSessionsMissingActivityAndEndBoundariesAreExcluded():void {
		$this->session("idle", "alice", "2026-11-27 11:00:00", "2026-11-28 12:00:00", null, "2026-11-27 11:30:00", 30, true);
		$this->session("missing", "bob", "2026-11-27 11:00:00", "2026-11-28 12:00:00", null, null, 30, true);
		$this->session("expires", "carol", "2026-11-27 11:00:00", "2026-11-27 12:00:00");
		$history = (new DashboardRepository($this->database->queryCollection("dashboard")))
			->activeUsers($this->actor, "app", "24h", now: $this->now);
		self::assertSame(0, $history->current);
		self::assertSame(2, $history->peak);
		self::assertSame(0, $history->series[0]["values"][24]);
	}

	public function testMultipleIntervalsForOneUserDoNotCreateFalseOverlap():void {
		$this->session("first", "alice", "2026-11-27 09:00:00", "2026-11-27 10:00:00");
		$this->session("second", "alice", "2026-11-27 11:00:00", "2026-11-27 13:00:00");
		$history = (new DashboardRepository($this->database->queryCollection("dashboard")))
			->activeUsers($this->actor, "app", "24h", now: $this->now);
		self::assertSame(1, $history->peak);
		self::assertSame(0, $history->series[0]["values"][22]);
		self::assertSame(1, $history->current);
	}

	public function testScopeEmptyHistoryAndAlternativeRanges():void {
		$this->fixtures();
		$sut = new DashboardRepository($this->database->queryCollection("dashboard"));
		$private = $sut->activeUsers($this->actor, "other", now: $this->now);
		self::assertSame(0, $private->current);
		self::assertSame(0, $private->peak);
		foreach(["7d" => 169, "30d" => 181] as $period => $points) {
			$history = $sut->activeUsers($this->actor, "app", $period, $this->now);
			self::assertCount($points, $history->labels);
			self::assertCount($points, $history->series[2]["values"]);
			self::assertSame(2, $history->current);
		}
	}

	public function testTimezoneConversionKeepsQueryAndSeriesInUtc():void {
		$this->fixtures();
		$history = (new DashboardRepository($this->database->queryCollection("dashboard")))
			->activeUsers($this->actor, "app", "24h", now: new DateTimeImmutable("2026-11-27 13:00:00+01:00"));
		self::assertSame(2, $history->current);
		self::assertSame("12:00", $history->labels[24]);
	}

	public function testDefaultIsThreeConsecutiveSevenDayPeriods():void {
		$history = (new DashboardRepository($this->database->queryCollection("dashboard")))
			->activeUsers($this->actor, "app", now: $this->now);
		self::assertSame("7d", $history->period);
		self::assertCount(169, $history->labels);
		self::assertSame("2026-11-20T12:00:00+00:00", $history->series[0]["from"]);
		self::assertSame("2026-11-20T12:00:00+00:00", $history->series[1]["to"]);
		self::assertSame("2026-11-13T12:00:00+00:00", $history->series[2]["to"]);
	}

	public function testInvalidPeriodIsRejected():void {
		$this->expectException(InvalidArgumentException::class);
		(new DashboardRepository($this->database->queryCollection("dashboard")))
			->activeUsers($this->actor, "app", "invalid", $this->now);
	}
}
