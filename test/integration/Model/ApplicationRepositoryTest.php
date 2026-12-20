<?php

namespace Authwave\Test\Integration\Model;

use Authwave\Model\ApplicationRepository;
use Authwave\Security\Audit;
use GT\Database\Query\QueryCollection;
use GT\Database\Result\Row;
use PDO;
use PHPUnit\Framework\TestCase;
use Authwave\Admin\Application\ApplicationName;
use GT\Database\Database;
use Authwave\Model\Application;
use Authwave\Model\ApplicationDeployment;
use Authwave\Model\User;
use GT\Database\Connection\Settings;
use Authwave\Admin\Application\DeploymentData;
use GT\Http\ResponseStatusException\ClientError\HttpNotFound;

class ApplicationRepositoryTest extends TestCase {
	#[\PHPUnit\Framework\Attributes\DataProvider("data_colours")]
	public function testGetDeploymentById_migrationAndDeploymentQueriesLoadColour(?string $lightColours, ?string $darkColours):void {
		$root = dirname(__DIR__, 3);
		$pdo = new PDO("sqlite::memory:");
		$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
		$pdo->exec("create table Application (id text primary key, name text, emailSendFrom text, emailSettings text, productionApplicationDeploymentId text)");
		$pdo->exec("create table ApplicationDeployment (id text, applicationId text, title text, secret text, providerHost text, clientHost text, clientLoginPath text, domainVerified integer not null default 0, clientConnected integer not null default 0, userLoggedIn integer not null default 0, emailPrefix text, emailFromName text, emailReplyTo text)");
		$pdo->exec("insert into Application values ('app', 'Application', 'test@example.test', null, 'deployment')");
		$pdo->exec(file_get_contents("$root/query/_migration/014-application-theme.sql"));
		foreach(["light" => $lightColours, "dark" => $darkColours] as $scheme => $colours) {
			if($colours !== null) {
				$pdo->prepare("insert into ApplicationTheme values ('app', ?, ?)")->execute([$scheme, $colours]);
			}
		}
		$pdo->exec("insert into Application values ('other', 'Other app', 'other@example.test', null, null)");
		$pdo->exec("insert into ApplicationTheme values ('other', 'dark', '{\"primary\":\"#ffffff\"}')");
		$pdo->exec("insert into ApplicationDeployment (id, applicationId, title, secret, providerHost, clientHost, clientLoginPath) values ('deployment', 'app', 'Application', 'secret', 'provider.example.test', 'client.example.test', '/login')");

		$applicationQueries = $this->createStub(QueryCollection::class);
		$deploymentQueries = $this->createStub(QueryCollection::class);

		foreach(["application" => $applicationQueries, "application_deployment" => $deploymentQueries] as $folder => $queries) {
			$queries->method("fetch")->willReturnCallback(function(string $query, string $value)use($pdo, $root, $folder):?Row {
				$statement = $pdo->prepare(file_get_contents("$root/query/$folder/$query.sql"));
				$statement->execute([$value]);
				$row = $statement->fetch(PDO::FETCH_ASSOC);

				return $row === false ? null : new Row($row);
			});
		}

		$deploymentQueries->method("fetchString")->willReturnCallback(function(string $query, string $value)use($pdo, $root):?string {
			$statement = $pdo->prepare(file_get_contents("$root/query/application_deployment/$query.sql"));
			$statement->execute([$value]);
			$result = $statement->fetchColumn();

			return $result === false ? null : $result;
		});

		$database = $this->createStub(\GT\Database\Database::class);
		$database->method("queryCollection")->willReturnMap([
			["application", $applicationQueries],
			["application_deployment", $deploymentQueries],
		]);
		$repository = new ApplicationRepository($database,
			$this->createStub(Audit::class), new \Authwave\Security\DomainVerification());
		self::assertSame("provider.example.test", $repository->getDeploymentById("deployment")->providerHost);
		self::assertSame("provider.example.test", $repository->getDeploymentByProviderHost("provider.example.test")->providerHost);
		self::assertSame("provider.example.test", $repository->getDeploymentByClientHost("client.example.test")->providerHost);
		foreach([
			$repository->getById("app"),
			$repository->getDeploymentById("deployment")->application,
			$repository->getDeploymentByProviderHost("provider.example.test")->application,
			$repository->getDeploymentByClientHost("client.example.test")->application,
		] as $application) {
			$actual = [];
			foreach($application->themes as $theme) {
				$actual[$theme->colourScheme] = $theme->colours;
			}
			$expected = [];
			foreach(["light" => $lightColours, "dark" => $darkColours] as $scheme => $colours) {
				if($colours !== null) {
					$expected[$scheme] = json_decode($colours, true);
				}
			}
			self::assertSame($expected, $actual);
		}
	}

	public static function data_colours():array {
		return [
			[null, null],
			['{"primary":"#123456"}', null],
			[null, '{"primary":"#abcdef"}'],
			['{"primary":"#123456","panelBackground":"#fff"}', '{"primary":"#abcdef","panelBackground":"#222"}'],
			['{}', '{}'],
		];
	}

	private function repository(Database $database):ApplicationRepository {
		return new ApplicationRepository($database,
			new \Authwave\Security\Audit($database->queryCollection("audit")), new \Authwave\Security\DomainVerification());
	}

	private function database():Database {
		$database = new Database(new Settings("query", "sqlite", ":memory:"));
		$database->executeSql("create table Application (id text primary key, name text not null, productionApplicationDeploymentId text)");
		$database->executeSql("create table ApplicationDeployment (id text primary key, applicationId text, clientHost text, providerHost text)");
		$database->executeSql("create table UserAdmin (userId text, applicationId text, primary key(userId, applicationId))");
		$database->executeSql("create table Audit (id text primary key, action text, detail text, userId text, anonUserId text, createdAt text)");
		return $database;
	}

	private function user(string $identifier = "admin"):User {
		return new User($identifier, new ApplicationDeployment("provider",
			new Application("provider", "Provider", "sender@example.test"),
			"Provider", "secret", "app.test", "/"), "admin@example.test");
	}

	public function testCreate_createsAnApplicationAndItsAdminAssignmentAndCanReadItBack():void {
		$database = $this->database();
		$store = $this->repository($database);
		$created = $store->create($this->user(), new ApplicationName("My first application"));
		self::assertNotEmpty($created->identifier);
		self::assertLessThanOrEqual(64, strlen($created->identifier));
		self::assertSame("My first application", $created->name);
		$loaded = $store->allFor($this->user());
		self::assertCount(1, $loaded);
		self::assertEquals($created, $loaded[0]);
		self::assertSame([], $store->allFor($this->user("another-admin")));
		$row = $database->executeSql("select * from Audit")->fetch();
		self::assertSame("APPLICATION_CREATED", $row->getString("action"));
		self::assertSame("admin", $row->getString("userId"));
		$detail = json_decode($row->getString("detail"), flags: JSON_THROW_ON_ERROR);
		self::assertFalse(property_exists($detail, "from"));
		self::assertSame($created->identifier, $detail->to->applicationId);
		self::assertSame("My first application", $detail->to->name);
	}

	public function testCreate_assignmentFailureRollsBackTheApplicationInsert():void {
		$database = $this->database();
		$database->executeSql("create trigger refuse_assignment before insert on UserAdmin begin select raise(abort, 'assignment failed'); end");
		$store = $this->repository($database);
		try {
			$store->create($this->user(), new ApplicationName("Must not remain orphaned"));
			self::fail("Expected assignment failure.");
		}
		catch(\Throwable $error) {
			self::assertStringContainsString("assignment failed", $error->getMessage());
		}
		self::assertSame(0, (int)$database->executeSql("select count(*) from Application")->fetch()->get("count(*)"));
	}

	public function testCreate_namesAreSqlParametersAndDuplicateNamesDoNotOverwriteApplications():void {
		$database = $this->database();
		$store = $this->repository($database);
		$name = new ApplicationName("'; drop table Application; --");
		$first = $store->create($this->user(), $name);
		$second = $store->create($this->user(), $name);
		self::assertNotSame($first->identifier, $second->identifier);
		self::assertCount(2, $store->allFor($this->user()));
	}

	public function testCreate_missingAdministratorIdentityCannotInsertAnApplication():void {
		$database = $this->database();
		try {
			($this->repository($database))->create($this->user(" "), new ApplicationName("My app"));
			self::fail("An administrator identity is required.");
		}
		catch(\InvalidArgumentException $error) {
			self::assertSame("An administrator identity is required.", $error->getMessage());
		}
		self::assertSame(0, $database->executeSql("select count(*) as total from Application")->fetch()->getInt("total"));
	}

	public function testCreate_auditFailureRollsBackApplicationAndAssignment():void {
		$database = $this->database();
		$database->executeSql("create trigger refuse_audit before insert on Audit begin select raise(abort, 'audit failed'); end");
		try {
			($this->repository($database))->create($this->user(), new ApplicationName("Must roll back"));
			self::fail("An unaudited application must never be committed.");
		}
		catch(\Throwable $error) {
			self::assertStringContainsString("audit failed", $error->getMessage());
		}
		foreach(["Application", "UserAdmin", "Audit"] as $table) {
			self::assertSame(0, $database->executeSql("select count(*) as total from $table")->fetch()->getInt("total"));
		}
	}

	public function testAllFor_listOnlyUsesTheSelectedProductionDeployment():void {
		$database = $this->database();
		$store = $this->repository($database);
		$application = $store->create($this->user(), new ApplicationName("My website"));
		foreach(["development", "production"] as $deployment) {
			$database->executeSql("insert into ApplicationDeployment values (?, ?, ?, ?)",
				[$deployment, $application->identifier, "https://$deployment.example.test", "login-$deployment.example.test"]);
		}
		$row = $store->allFor($this->user())[0];
		self::assertSame("-", $row->client);
		self::assertSame("-", $row->loginHost);
		$database->executeSql("update Application set productionApplicationDeploymentId = ? where id = ?",
			["production", $application->identifier]);
		$rows = $store->allFor($this->user());
		self::assertCount(1, $rows);
		self::assertSame("https://production.example.test", $rows[0]->client);
		self::assertSame("login-production.example.test", $rows[0]->loginHost);
		$database->executeSql("update Application set productionApplicationDeploymentId = 'development'");
		self::assertSame("https://development.example.test", $store->allFor($this->user())[0]->client);
		$database->executeSql("update Application set productionApplicationDeploymentId = null");
		self::assertSame("-", $store->allFor($this->user())[0]->client);
	}

	public function testAllFor_danglingAndForeignProductionReferencesDoNotExposeDeploymentHosts():void {
		$database = $this->database();
		$store = $this->repository($database);
		$application = $store->create($this->user(), new ApplicationName("My website"));
		$database->executeSql("insert into ApplicationDeployment values ('foreign', 'other-app', 'https://private.test', 'private-login.test')");
		foreach(["foreign", "missing"] as $identifier) {
			$database->executeSql("update Application set productionApplicationDeploymentId = ? where id = ?", [$identifier, $application->identifier]);
			$row = $store->allFor($this->user())[0];
			self::assertSame("-", $row->client);
			self::assertSame("-", $row->loginHost);
		}
	}

	public function testAllFor_missingHostValuesInOlderDeploymentsUseHyphens():void {
		$database = $this->database();
		$store = $this->repository($database);
		$application = $store->create($this->user(), new ApplicationName("My website"));
		$database->executeSql("insert into ApplicationDeployment values ('old', ?, '', null)", [$application->identifier]);
		$database->executeSql("update Application set productionApplicationDeploymentId = 'old'");
		$row = $store->allFor($this->user())[0];
		self::assertSame("-", $row->client);
		self::assertSame("-", $row->loginHost);
	}

	private Database $database;

	private ApplicationRepository $store;

	private User $actor;

	protected function setUp():void {
		$this->database = new Database(new Settings("query", "sqlite", ":memory:"));
		$this->database->executeSql("pragma foreign_keys = on");
		foreach(explode(";", file_get_contents("test/behat/database/schema/001-schema.sql")) as $sql) {
			if(trim($sql) !== "") $this->database->executeSql($sql);
		}
		$this->database->executeSql("insert into Application (id,name) values ('mine','My app'), ('foreign','Other app')");
		$this->database->executeSql("insert into UserAdmin values ('owner','mine'), ('other','foreign')");
		$this->store = new ApplicationRepository($this->database,
			new Audit($this->database->queryCollection("audit")), new \Authwave\Security\DomainVerification());
		$this->actor = new User("owner", new ApplicationDeployment("provider",
			new Application("provider", "Provider", "sender@example.test"), "Provider", "secret", "app.test", "/"), "owner@example.test");
	}

	public function testSaveBranding_preservesOtherColoursAndScopesReset():void {
		$this->database->executeSql("insert into ApplicationTheme values ('mine','dark',?)", [json_encode(["pageBackground" => "#111111"])]);
		$this->database->executeSql("insert into ApplicationTheme values ('foreign','light',?)", [json_encode(["primary" => "#ffffff"])]);
		$this->store->saveBranding($this->actor, "mine", "#1570EF", "Custom", ".auth-heading { color: red; }");
		$themes = $this->store->get($this->actor, "mine")->getThemes();
		self::assertCount(2, $themes);
		self::assertSame("#1570EF", $themes[0]->colours["primary"]);
		self::assertSame("Custom", $themes[0]->colours["uiTheme"]);
		self::assertSame(\Authwave\Model\ApplicationTheme::contrastingText("#1570EF"),
			$themes[0]->colours["buttonPrimaryText"]);
		self::assertSame("#111111", $themes[1]->colours["pageBackground"]);
		$this->store->saveBranding($this->actor, "mine", null);
		self::assertSame([], $this->store->get($this->actor, "mine")->getThemes());
		self::assertSame("#ffffff", $this->store->getById("foreign")->getThemes()[0]->colours["primary"]);
	}

	public function testSaveBranding_noColourUsesThemeDefaultsWithoutResettingThemeOrCss():void {
		$this->store->saveBranding($this->actor, "mine", "#1570EF");
		$css = ".auth-heading { letter-spacing: 1px; }";
		$this->store->saveBranding($this->actor, "mine", "", "GitHub", $css);
		$themes = $this->store->get($this->actor, "mine")->getThemes();
		self::assertCount(2, $themes);
		foreach($themes as $theme) {
			self::assertSame("GitHub", $theme->colours["uiTheme"]);
			self::assertSame($css, $theme->colours["cssOverrides"]);
			self::assertArrayNotHasKey("primary", $theme->colours);
			self::assertArrayNotHasKey("buttonPrimaryText", $theme->colours);
			self::assertSame("", $theme->toCss());
		}
	}

	public function testSaveBranding_rejectsAnotherAdministratorsApplication():void {
		$this->expectException(HttpNotFound::class);
		$this->store->saveBranding($this->actor, "foreign", "#1570EF");
	}

	public function testSaveBranding_rejectsHtmlInCss():void {
		$this->expectException(\InvalidArgumentException::class);
		$this->store->saveBranding($this->actor, "mine", "#1570EF", "Custom", "</style><script>alert(1)</script>");
	}

	public function testHasCustomisationUsesOwnedSavedBrandingAndReset():void {
		self::assertFalse($this->store->hasCustomisation($this->actor));
		$this->database->executeSql("insert into ApplicationTheme values ('foreign','light',?)",
			[json_encode(["primary" => "#ffffff"])]);
		self::assertFalse($this->store->hasCustomisation($this->actor));
		$this->store->saveBranding($this->actor, "mine", "#1570EF");
		self::assertTrue($this->store->hasCustomisation($this->actor));
		$this->store->saveBranding($this->actor, "mine", null);
		self::assertFalse($this->store->hasCustomisation($this->actor));
	}

	public function testHasCustomisationDetectsALogoWithoutThemeSettings():void {
		$id = "branding-test-" . bin2hex(random_bytes(8));
		$this->database->executeSql("insert into Application(id,name) values (?, 'Logo test')", [$id]);
		$this->database->executeSql("insert into UserAdmin values ('owner',?)", [$id]);
		$directory = "data/upload/$id";
		mkdir($directory, 0775, true);
		try {
			file_put_contents("$directory/logo_dark.png", "logo fixture");
			self::assertTrue($this->store->hasCustomisation($this->actor));
			unlink("$directory/logo_dark.png");
			self::assertFalse($this->store->hasCustomisation($this->actor));
		}
		finally {
			if(is_file("$directory/logo_dark.png")) unlink("$directory/logo_dark.png");
			rmdir($directory);
		}
	}

	public function testProductionSetupUsesOwnedSelectionAndClearsWhenUnassigned():void {
		$this->database->executeSql("insert into ApplicationDeployment(id,applicationId,title,secret,providerHost,clientHost,clientLoginPath) values ('my-production','mine','Development','secret','localhost:9090','https://client.test','/'), ('other-production','foreign','Production','secret','login.test','https://other.test','/')");
		$this->database->executeSql("update Application set productionApplicationDeploymentId='other-production' where id='foreign'");
		self::assertFalse($this->store->hasProductionDeployment($this->actor));
		$this->database->executeSql("update Application set productionApplicationDeploymentId='my-production' where id='mine'");
		self::assertTrue($this->store->hasProductionDeployment($this->actor));
		$this->database->executeSql("update Application set productionApplicationDeploymentId=null where id='mine'");
		self::assertFalse($this->store->hasProductionDeployment($this->actor));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider("dnsFailureSaves")]
	public function testDnsPermissionFailureDoesNotLoseTheCommittedDeployment(bool $existing):void {
		$before = $existing ? $this->store->saveDeployment($this->actor, "mine", null,
			$this->data("Before", "login.example.com")) : null;
		$nsd = new \Authwave\Dns\Nsd("/nsd", fn(array $command):array
			=> [1, "sudo: a password is required"]);
		$store = new ApplicationRepository($this->database,
			new Audit($this->database->queryCollection("audit")), new \Authwave\Security\DomainVerification(), $nsd);
		try {
			$store->saveDeployment($this->actor, "mine", $before?->id,
				$this->data("Saved", "login.example.com"));
			self::fail("The DNS provisioning failure must remain visible to the caller.");
		}
		catch(\Authwave\Dns\DeploymentProvisioningFailed $error) {
			$saved = $error->deployment;
			self::assertSame("Saved", $store->getDeploymentById($saved->id)->title);
			self::assertStringContainsString("sudo: a password is required", $error->getMessage());
			if($before) self::assertSame($before->id, $saved->id);
			self::assertCount(1, $store->deployments($this->actor, "mine"));
		}
	}

	public static function dnsFailureSaves():iterable {
		yield "creating" => [false];
		yield "editing" => [true];
	}

	public function testDnsCommandsRunInlineAndPreserveSharedHostnames():void {
		$commands = [];
		$nsd = new \Authwave\Dns\Nsd("/nsd", function(array $command)use(&$commands):array {
			$commands []= $command;
			return in_array("status", $command) ? [0, "container-id"] : [0, "ok"];
		});
		$store = new ApplicationRepository($this->database,
			new Audit($this->database->queryCollection("audit")),
			new \Authwave\Security\DomainVerification(), $nsd);
		$first = $store->saveDeployment($this->actor, "mine", null,
			new DeploymentData("First", "LOGIN.example.com:443", "https://client.test", "/"));
		self::assertSame(["addzone", "login.example.com"], array_slice(end($commands), -2));
		$second = $store->saveDeployment($this->actor, "mine", null,
			new DeploymentData("Second", "login.example.com", "https://client.test", "/"));
		$count = count($commands);
		$store->deleteDeployment($this->actor, "mine", $first->id);
		self::assertCount($count, $commands);
		$store->saveDeployment($this->actor, "mine", $second->id,
			new DeploymentData("Second", "other.example.com", "https://client.test", "/"));
		self::assertSame(["delzone", "login.example.com"], array_slice(end($commands), -2));
		$store->deleteDeployment($this->actor, "mine", $second->id);
		self::assertSame(["delzone", "other.example.com"], array_slice(end($commands), -2));
	}

	public function testSaveSessionPolicy_shortensExistingSessionsWithoutExtendingThemAndAuditsChanges():void {
		$this->database->executeSql("insert into ApplicationDeployment(id,applicationId,title,secret,providerHost,clientHost,clientLoginPath) values ('session-deployment','mine','Production','private-secret','login.test','https://client.test','/')");
		$this->database->executeSql("insert into User(id,applicationDeploymentId,email) values ('session-user','session-deployment','user@example.test')");
		$start = gmdate("Y-m-d H:i:s", time() - 60);
		$expiry = gmdate("Y-m-d H:i:s", time() + 3600);
		$this->database->executeSql("insert into UserSession(id,userId,createdAt,expiresAt,lastActivityAt,idleTimeoutMinutes,managed) values ('session','session-user',?,?,?,30,1)", [$start, $expiry, $start]);
		$sut = $this->store;
		$sut->saveSessionPolicy($this->actor, new \Authwave\Model\ApplicationSessionPolicy("mine", 10, 5));
		$shortened = $this->database->executeSql("select expiresAt,idleTimeoutMinutes from UserSession where id='session'")->fetch();

		self::assertSame(gmdate("Y-m-d H:i:s", strtotime($start) + 600), $shortened->getString("expiresAt"));
		self::assertSame(5, $shortened->getInt("idleTimeoutMinutes"));
		$sut->saveSessionPolicy($this->actor, new \Authwave\Model\ApplicationSessionPolicy("mine", 120, 60));
		$unchanged = $this->database->executeSql("select expiresAt,idleTimeoutMinutes from UserSession where id='session'")->fetch();
		self::assertSame($shortened->getString("expiresAt"), $unchanged->getString("expiresAt"));
		self::assertSame(5, $unchanged->getInt("idleTimeoutMinutes"));
		self::assertSame(120, $sut->sessionPolicy($this->actor, "mine")->maximumLifetimeMinutes);
		$rows = $this->database->executeSql("select detail from Audit where action='SESSION_POLICY_UPDATED'");
		self::assertCount(2, iterator_to_array($rows));
	}

	public function testSaveSessionPolicy_auditFailureRollsBackThePolicy():void {
		$audit = $this->createMock(Audit::class);
		$audit->expects(self::once())->method("recordChange")->willThrowException(new \RuntimeException("audit failed"));
		$sut = new ApplicationRepository($this->database, $audit, new \Authwave\Security\DomainVerification());

		try {
			$sut->saveSessionPolicy($this->actor, new \Authwave\Model\ApplicationSessionPolicy("mine", 10, 5));
			self::fail("Expected audit failure.");
		}
		catch(\RuntimeException $error) {
			self::assertSame("audit failed", $error->getMessage());
		}

		self::assertNull($sut->getSessionPolicyByApplicationId("mine"));
	}

	public function testSaveSessionPolicy_rejectsAnApplicationOwnedByAnotherAdministrator():void {
		$sut = $this->store;
		$this->expectException(HttpNotFound::class);
		$sut->saveSessionPolicy($this->actor, new \Authwave\Model\ApplicationSessionPolicy("foreign", 10, 5));
	}

	private function data(string $name = "Development", string $host = "login.example.test"):DeploymentData {
		return new DeploymentData($name, $host, "https://www.example.test", "/login/");
	}

	#[\PHPUnit\Framework\Attributes\DataProvider("domainChanges")]
	public function testSaveDeployment_onlyHostnameChangesClearVerification(string $host, bool $verified):void {
		$sut = $this->store;
		$deployment = $sut->saveDeployment($this->actor, "mine", null, $this->data());
		$this->database->executeSql("update ApplicationDeployment set domainVerified = 1 where id = ?", [$deployment->id]);

		$saved = $sut->saveDeployment($this->actor, "mine", $deployment->id,
			new DeploymentData("Development", $host, "https://www.example.test", "/login/"));

		self::assertSame($verified, $saved->domainVerified);
		self::assertSame($verified, $sut->getDeploymentById($deployment->id)->domainVerified);
		$audit = $this->database->executeSql("select detail from Audit where action = 'DEPLOYMENT_UPDATED'")->fetch();
		$detail = json_decode($audit->getString("detail"));
		if(!$verified) {
			self::assertTrue($detail->from->domainVerified);
			self::assertFalse($detail->to->domainVerified);
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider("inheritedVerification")]
	public function testNewDeploymentReusesAnOwnedVerifiedHostname(string $sourceHost,
		bool $sourceVerified, bool $owned, string $newHost, bool $expected):void {
		$this->database->executeSql("insert into ApplicationDeployment(id,applicationId,title,secret,providerHost,clientHost,clientLoginPath,domainVerified) values ('source',?,'Source','secret',?,'https://client.test','/',?)",
			[$owned ? "mine" : "foreign", $sourceHost, (int)$sourceVerified]);
		$created = $this->store->saveDeployment($this->actor, "mine", null,
			$this->data("New deployment", $newHost));
		self::assertSame($expected, $created->domainVerified);
		self::assertSame($expected, $this->store->getDeploymentById($created->id)->domainVerified);
		$events = iterator_to_array($this->database->executeSql("select detail from Audit where action='DOMAIN_VERIFIED'"));
		self::assertCount($expected ? 1 : 0, $events);
		if($expected) {
			self::assertSame("already_verified_host", json_decode($events[0]->getString("detail"))->reason);
		}
	}

	public static function inheritedVerification():iterable {
		yield "same hostname" => ["login.example.test", true, true, "login.example.test", true];
		yield "case and port" => ["login.example.test:443", true, true, "LOGIN.EXAMPLE.TEST:8443", true];
		yield "unverified source" => ["login.example.test", false, true, "login.example.test", false];
		yield "another administrator" => ["login.example.test", true, false, "login.example.test", false];
		yield "different hostname" => ["login.example.test", true, true, "other.example.test", false];
		yield "subdomain" => ["login.example.test", true, true, "sub.login.example.test", false];
		yield "local host" => ["localhost:9090", true, true, "localhost:8080", false];
	}

	public static function domainChanges():iterable {
		yield ["different.example.test", false];
		yield ["login.example.test", true];
		yield ["LOGIN.EXAMPLE.TEST:8080", true];
	}

	public function testHasVerifiedDomain_onlyAssignedVerifiedPublicDeploymentsCount():void {
		$sut = $this->store;
		self::assertFalse($sut->hasVerifiedDomain($this->actor));
		$deployment = $sut->saveDeployment($this->actor, "mine", null, $this->data());
		self::assertFalse($sut->hasVerifiedDomain($this->actor));
		$this->database->executeSql("update ApplicationDeployment set domainVerified = 1 where id = ?", [$deployment->id]);
		self::assertTrue($sut->hasVerifiedDomain($this->actor));
		$this->database->executeSql("delete from UserAdmin where userId = 'owner'");
		self::assertFalse($sut->hasVerifiedDomain($this->actor));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider("localDomains")]
	public function testHasVerifiedDomain_localDeploymentsNeverCount(string $host, bool $verified):void {
		$sut = $this->store;
		$deployment = $sut->saveDeployment($this->actor, "mine", null,
			new DeploymentData("Development", $host, "http://localhost:3000", "/login/"));
		$this->database->executeSql("update ApplicationDeployment set domainVerified = ? where id = ?",
			[(int)$verified, $deployment->id]);

		self::assertFalse($sut->hasVerifiedDomain($this->actor));
		self::assertFalse($sut->verifyDeployment($this->actor, "mine", $deployment->id));
	}

	public static function localDomains():iterable {
		yield ["localhost:8080", false];
		yield ["localhost:8080", true];
		yield ["127.0.0.127:9090", false];
		yield ["127.0.0.127:9090", true];
	}

	private function verificationDns(bool $matches):\Authwave\Security\DomainVerification {
		return new \Authwave\Security\DomainVerification(lookup: function(string $host, int $type)use($matches):array {
			if($type === DNS_NS) {
				return [["type" => "NS", "target" => "ns1.authwave.com"],
					["type" => "NS", "target" => "ns2.authwave.com"]];
			}

			return $matches ? [["type" => "TXT", "txt" => "dev-2611"]] : [];
		});
	}

	#[\PHPUnit\Framework\Attributes\DataProvider("verificationResults")]
	public function testVerifyDeployment_persistsAndAuditsOnlyMatchingDns(bool $matches):void {
		$deployment = $this->store->saveDeployment($this->actor, "mine", null, $this->data(host: "login.example.invalid"));
		$sut = new ApplicationRepository($this->database, new Audit($this->database->queryCollection("audit")),
			$this->verificationDns($matches));

		self::assertSame($matches, $sut->verifyDeployment($this->actor, "mine", $deployment->id));

		self::assertSame($matches, $sut->getDeploymentById($deployment->id)->domainVerified);
		$action = $matches ? "DOMAIN_VERIFIED" : "DOMAIN_VERIFICATION_CHECKED";
		$row = $this->database->executeSql("select userId, detail from Audit where action = ?", [$action])->fetch();
		self::assertSame("owner", $row->getString("userId"));
		$detail = json_decode($row->getString("detail"));
		self::assertSame($deployment->id, $detail->deploymentId);
		if($matches) {
			self::assertFalse($detail->from->domainVerified);
			self::assertTrue($detail->to->domainVerified);
		}
	}

	public static function verificationResults():iterable {
		yield [true];
		yield [false];
	}

	public function testVerifyDeployment_auditFailureRollsBackVerification():void {
		$deployment = $this->store->saveDeployment($this->actor, "mine", null, $this->data(host: "login.example.invalid"));
		$audit = $this->createStub(Audit::class);
		$audit->method("recordChange")->willThrowException(new \RuntimeException("Audit failed"));
		$sut = new ApplicationRepository($this->database, $audit, $this->verificationDns(true));

		try {
			$sut->verifyDeployment($this->actor, "mine", $deployment->id);
			self::fail("Expected audit failure");
		}
		catch(\RuntimeException) {
			self::assertFalse($sut->getDeploymentById($deployment->id)->domainVerified);
		}
	}

	public function testVerifyDeployment_hostChangedDuringLookupIsNotVerified():void {
		$deployment = $this->store->saveDeployment($this->actor, "mine", null, $this->data(host: "login.example.invalid"));
		$dns = new \Authwave\Security\DomainVerification(lookup: function(string $host, int $type)use($deployment):array {
			$this->database->executeSql("update ApplicationDeployment set providerHost = 'changed.example.test' where id = ?", [$deployment->id]);
			return $type === DNS_NS
				? [["type" => "NS", "target" => "ns1.authwave.com"], ["type" => "NS", "target" => "ns2.authwave.com"]]
				: [["type" => "TXT", "txt" => "dev-2611"]];
		});
		$sut = new ApplicationRepository($this->database, new Audit($this->database->queryCollection("audit")), $dns);

		self::assertFalse($sut->verifyDeployment($this->actor, "mine", $deployment->id));
		self::assertFalse($sut->getDeploymentById($deployment->id)->domainVerified);
	}

	public function testVerifyDeployment_foreignDeploymentDoesNotPerformDnsLookup():void {
		$this->store->saveDeployment($this->actor, "mine", null, $this->data(host: "login.example.invalid"));
		$dns = new \Authwave\Security\DomainVerification(lookup: function():never {
			self::fail("Unassigned deployments must not trigger DNS lookups.");
		});
		$sut = new ApplicationRepository($this->database, $this->createStub(Audit::class), $dns);

		$this->expectException(\InvalidArgumentException::class);
		$sut->verifyDeployment($this->actor, "mine", "foreign");
	}

	public function testDeployments_returnsEntitiesWithPersistedColumnValues():void {
		$this->database->executeSql("update Application set emailSendFrom = 'sender@example.test' where id = 'mine'");
		$sut = $this->store;
		$saved = $sut->saveDeployment($this->actor, "mine", null, $this->data());

		$deployments = $sut->deployments($this->actor, "mine");

		self::assertCount(1, $deployments);
		self::assertInstanceOf(ApplicationDeployment::class, $deployments[0]);
		self::assertSame($saved->id, $deployments[0]->id);
		self::assertSame("Development", $deployments[0]->title);
		self::assertSame("login.example.test", $deployments[0]->providerHost);
		self::assertSame("https://www.example.test", $deployments[0]->clientHost);
		self::assertSame("/login/", $deployments[0]->clientLoginPath);
		self::assertSame("sender@example.test", $deployments[0]->application->emailSendFrom);
	}

	public function testDeleteDeployment_deletionIsScopedAndAuditedWithoutExposingKeys():void {
		$deleted = $this->store->saveDeployment($this->actor, "mine", null, $this->data());
		$remaining = $this->store->saveDeployment($this->actor, "mine", null, $this->data("Staging"));
		$this->store->deleteDeployment($this->actor, "mine", $deleted->id);
		self::assertSame([$remaining->id], array_map(fn($item) => $item->id,
			$this->store->deployments($this->actor, "mine")));
		$row = $this->database->executeSql("select * from Audit where action = 'DEPLOYMENT_DELETED'")->fetch();
		self::assertSame("owner", $row->getString("userId"));
		$detail = json_decode($row->getString("detail"));
		self::assertSame($deleted->id, $detail->from->id);
		self::assertFalse(property_exists($detail, "to"));
		self::assertSame("mine", $detail->applicationId);
		self::assertStringNotContainsString($deleted->secret, $row->getString("detail"));
		self::assertStringNotContainsString($deleted->id . "_" . $deleted->secret, $row->getString("detail"));
	}

	public function testDeleteDeployment_deletingProductionClearsAndAuditsTheSelection():void {
		$deployment = $this->store->saveDeployment($this->actor, "mine", null, $this->data());
		$this->store->save($this->actor, "mine", new ApplicationName("My app"), $deployment->id);
		$this->store->deleteDeployment($this->actor, "mine", $deployment->id);
		self::assertSame([], $this->store->deployments($this->actor, "mine"));
		self::assertNull($this->store->get($this->actor, "mine")->productionApplicationDeploymentId);
		$rows = $this->database->executeSql("select detail from Audit where action = 'APPLICATION_UPDATED'");
		$cleared = false;
		foreach($rows as $row) {
			$detail = json_decode($row->getString("detail"));
			if($detail->from->productionApplicationDeploymentId === $deployment->id
			&& $detail->to->productionApplicationDeploymentId === null) $cleared = true;
		}
		self::assertTrue($cleared, "Production selection removal must have its own audit record.");
	}

	public function testDeleteDeployment_missingForeignAndBlankDeletionIdentifiersCannotDeleteAnything():void {
		$deployment = $this->store->saveDeployment($this->actor, "mine", null, $this->data());
		$this->database->executeSql("insert into ApplicationDeployment (id, applicationId, title, secret, providerHost, clientHost, clientLoginPath) values ('foreign-deployment','foreign','Foreign','secret','host.test','https://app.test','/')");
		foreach(["", " ", "0", "missing", "foreign-deployment"] as $identifier) {
			try {
				$this->store->deleteDeployment($this->actor, "mine", $identifier);
				self::fail("Invalid deployment must not be deleted");
			}
			catch(\InvalidArgumentException) {}
		}
		try {
			$this->store->deleteDeployment($this->actor, "foreign", "foreign-deployment");
			self::fail("Unowned application must not be changed");
		}
		catch(HttpNotFound) {}
		self::assertSame($deployment->id, $this->store->deployments($this->actor, "mine")[0]->id);
		self::assertSame(0, $this->database->executeSql("select count(*) as total from Audit where action = 'DEPLOYMENT_DELETED'")->fetch()->getInt("total"));
	}

	public function testDeleteDeployment_usersAndEmailHistoryPreventDeletionIncludingAtDatabaseLevel():void {
		foreach(["User", "Email"] as $dependent) {
			$deployment = $this->store->saveDeployment($this->actor, "mine", null, $this->data());
			if($dependent === "User") {
				$this->database->executeSql("insert into User (id, applicationDeploymentId, email, hash) values ('dependent', ?, 'user@example.test', null)", [$deployment->id]);
			}
			else {
				$this->database->executeSql("insert into Email (id, deploymentId) values ('dependent', ?)", [$deployment->id]);
			}
			try {
				$this->store->deleteDeployment($this->actor, "mine", $deployment->id);
				self::fail("Dependent records must prevent deletion");
			}
			catch(\InvalidArgumentException $error) {
				self::assertStringContainsString("users or emails", $error->getMessage());
			}
			try {
				$this->database->executeSql("delete from ApplicationDeployment where id = ?", [$deployment->id]);
				self::fail("Foreign key must prevent cascading deletion");
			}
			catch(\GT\Database\StatementExecutionException) {}
			self::assertSame(1, $this->database->executeSql("select count(*) as total from $dependent")->fetch()->getInt("total"));
		}
	}

	public function testDeleteDeployment_deletionAndProductionSelectionRollBackIfEitherAuditWriteFails():void {
		foreach(["APPLICATION_UPDATED", "DEPLOYMENT_DELETED"] as $action) {
			$deployment = $this->store->saveDeployment($this->actor, "mine", null, $this->data());
			$this->store->save($this->actor, "mine", new ApplicationName("My app"), $deployment->id);
			$this->database->executeSql("create trigger reject_delete_audit before insert on Audit when new.action = '$action' begin select raise(abort, 'audit failed'); end");
			try {
				$this->store->deleteDeployment($this->actor, "mine", $deployment->id);
				self::fail("Deletion must fail when auditing fails");
			}
			catch(\Throwable $error) { self::assertStringContainsString("audit failed", $error->getMessage()); }
			self::assertSame($deployment->id, $this->store->get($this->actor, "mine")->productionApplicationDeploymentId);
			self::assertSame(0, $this->database->executeSql("select count(*) as total from Audit where action = 'DEPLOYMENT_DELETED'")->fetch()->getInt("total"));
			self::assertNotEmpty($this->store->deployments($this->actor, "mine"));
			$this->database->executeSql("drop trigger reject_delete_audit");
		}
	}

	public function testSave_emptyApplicationCanBeReadAndRenamedWithAnAuditDiff():void {
		$application = $this->store->get($this->actor, "mine");
		self::assertSame("mine", $application->id);
		self::assertNull($application->productionApplicationDeploymentId);
		self::assertSame([], $this->store->deployments($this->actor, "mine"));
		$this->store->save($this->actor, "mine", new ApplicationName("Renamed"), null);
		self::assertSame("Renamed", $this->store->get($this->actor, "mine")->name);
		$row = $this->database->executeSql("select * from Audit")->fetch();
		self::assertSame("APPLICATION_UPDATED", $row->getString("action"));
		self::assertSame("owner", $row->getString("userId"));
		$detail = json_decode($row->getString("detail"));
		self::assertSame("My app", $detail->from->name);
		self::assertSame("Renamed", $detail->to->name);
	}

	public function testSave_missingAndForeignApplicationsCannotBeReadOrChanged():void {
		foreach(["missing", "foreign"] as $identifier) {
			try {
				$this->store->get($this->actor, $identifier);
				self::fail("Should not expose application");
			}
			catch(HttpNotFound) {}
			try {
				$this->store->save($this->actor, $identifier, new ApplicationName("Attack"), null);
				self::fail("Should not update Application");
			}
			catch(HttpNotFound) {}
			try {
				$this->store->saveDeployment($this->actor, $identifier, null, $this->data());
				self::fail("Should not add deployment");
			}
			catch(HttpNotFound) {}
		}
		self::assertSame(0, $this->database->executeSql("select count(*) as total from Audit")->fetch()->getInt("total"));
		self::assertSame(0, $this->database->executeSql("select count(*) as total from ApplicationDeployment")->fetch()->getInt("total"));
	}

	public function testSaveDeployment_deploymentCreationUpdateProductionAndKeyStability():void {
		$created = $this->store->saveDeployment($this->actor, "mine", null, $this->data());
		self::assertSame(32, strlen($created->secret));
		$repository = new \Authwave\Model\ApplicationRepository($this->database,
			new Audit($this->database->queryCollection("audit")), new \Authwave\Security\DomainVerification());
		$usable = $repository->getDeploymentById($created->id);
		self::assertSame("https://www.example.test/login/", (string)$usable->getClientReturnUri());
		self::assertSame($created->secret, $usable->secret);
		// The key suffix is directly usable by the existing PHP client/cipher contract.
		$cipher = (new \GT\Cipher\Message\PlainTextMessage("test", new \GT\Cipher\InitVector()))
			->encrypt(new \GT\Cipher\Key($created->secret));
		self::assertNotEmpty((string)$cipher);
		$updated = $this->store->saveDeployment($this->actor, "mine", $created->id,
			new DeploymentData("Production", "account.example.test", "http://localhost:8080/", "/authenticate/"));
		$createdAudit = json_decode($this->database->executeSql("select detail from Audit where action = 'DEPLOYMENT_CREATED'")->fetch()->getString("detail"));
		self::assertFalse(property_exists($createdAudit, "from"));
		self::assertSame($created->id, $createdAudit->to->id);
		self::assertSame("mine", $createdAudit->applicationId);
		$updatedAudit = json_decode($this->database->executeSql("select detail from Audit where action = 'DEPLOYMENT_UPDATED'")->fetch()->getString("detail"));
		self::assertSame("Development", $updatedAudit->from->title);
		self::assertSame("Production", $updatedAudit->to->title);
		self::assertSame("login.example.test", $updatedAudit->from->providerHost);
		self::assertSame("account.example.test", $updatedAudit->to->providerHost);
		self::assertFalse(property_exists($updatedAudit->to, "apiKey"));
		self::assertSame("Production", $this->store->deployments($this->actor, "mine")[0]->title);
		$this->store->save($this->actor, "mine", new ApplicationName("My app"), $created->id);
		self::assertSame($created->id, $this->store->get($this->actor, "mine")->productionApplicationDeploymentId);
		foreach($this->database->executeSql("select detail from Audit") as $row) {
			self::assertStringNotContainsString($created->secret, $row->getString("detail"));
		}
		$this->store->save($this->actor, "mine", new ApplicationName("My app"), "");
		self::assertNull($this->store->get($this->actor, "mine")->productionApplicationDeploymentId);
	}

	public function testSaveDeployment_foreignDeploymentCannotBeEditedOrUsedAsProduction():void {
		$this->database->executeSql("insert into ApplicationDeployment (id, applicationId, title, secret, providerHost, clientHost, clientLoginPath) values ('foreign-deployment','foreign','Foreign','secret','host.test','https://app.test','/')");
		foreach(["foreign-deployment", "missing", "0"] as $identifier) {
			try {
				$this->store->save($this->actor, "mine", new ApplicationName("Attack"), $identifier);
				self::fail("Should reject production selection");
			}
			catch(\InvalidArgumentException) {}
			try {
				$this->store->saveDeployment($this->actor, "mine", $identifier, $this->data());
				self::fail("Should reject deployment update");
			}
			catch(\InvalidArgumentException) {}
		}
		self::assertSame("My app", $this->store->get($this->actor, "mine")->name);
		self::assertSame([], $this->store->deployments($this->actor, "mine"));
	}

	public function testSave_auditFailuresRollBackAllKindsOfChanges():void {
		$deployment = $this->store->saveDeployment($this->actor, "mine", null, $this->data());
		$this->database->executeSql("create trigger reject_audit before insert on Audit begin select raise(abort, 'audit failed'); end");
		foreach([
			fn() => $this->store->save($this->actor, "mine", new ApplicationName("Wrong"), $deployment->id),
			fn() => $this->store->saveDeployment($this->actor, "mine", null, $this->data("Wrong")),
			fn() => $this->store->saveDeployment($this->actor, "mine", $deployment->id, $this->data("Wrong")),
		] as $operation) {
			try { $operation(); self::fail("Expected audit failure"); }
			catch(\Throwable $error) { self::assertStringContainsString("audit failed", $error->getMessage()); }
		}
		self::assertSame("My app", $this->store->get($this->actor, "mine")->name);
		self::assertNull($this->store->get($this->actor, "mine")->productionApplicationDeploymentId);
		self::assertCount(1, $this->store->deployments($this->actor, "mine"));
		self::assertSame("Development", $this->store->deployments($this->actor, "mine")[0]->title);
	}
	private function clientDeployment(string $host, bool $production, bool $verified,
		bool $connected = false):ApplicationDeployment {
		$deployment = $this->store->saveDeployment($this->actor, "mine", null, $this->data(host: $host));
		$this->database->executeSql("update Application set productionApplicationDeploymentId = ? where id = 'mine'",
			[$production ? $deployment->id : null]);
		$this->database->executeSql("update ApplicationDeployment set domainVerified = ?, clientConnected = ? where id = ?",
			[(int)$verified, (int)$connected, $deployment->id]);
		return $this->store->getDeploymentById($deployment->id);
	}

	#[\PHPUnit\Framework\Attributes\DataProvider("clientConnections")]
	public function testRecordClientConnection_onlyVerifiedProductionHostCounts(string $host, string $requested,
		bool $production, bool $verified, bool $expected):void {
		$deployment = $this->clientDeployment($host, $production, $verified);
		$sut = $this->store;

		$sut->recordClientConnection($deployment->id, new \GT\Http\Uri($requested),
			new \Authwave\Security\AnonUser("visitor"));
		$sut->recordClientConnection($deployment->id, new \GT\Http\Uri($requested),
			new \Authwave\Security\AnonUser("visitor"));

		self::assertSame($expected, $sut->getDeploymentById($deployment->id)->clientConnected);
		self::assertSame($expected, $sut->hasConnectedApplication($this->actor));
		self::assertFalse($sut->hasClientLogin($this->actor));
		self::assertSame((int)$expected, (int)$this->database->executeSql(
			"select count(*) as total from Audit where action = 'CLIENT_CONNECTED'")->fetch()->getInt("total"));
	}

	public static function clientConnections():iterable {
		yield ["login.test:9090", "http://login.test:9090/", true, true, true];
		yield ["login.test:9090", "http://other.test:9090/", true, true, false];
		yield ["login.test:9090", "http://login.test:9090/admin/", true, true, false];
		yield ["login.test:9090", "http://login.test:9090/login/", true, true, false];
		yield ["login.test:9090", "http://login.test/", true, true, false];
		yield ["login.test", "http://login.test/", false, true, false];
		yield ["login.test", "http://login.test/", true, false, false];
		yield ["localhost", "http://localhost/", true, true, false];
	}

	public function testRecordClientConnection_auditFailureRollsBack():void {
		$deployment = $this->clientDeployment("login.test", true, true);
		$audit = $this->createStub(Audit::class);
		$audit->method("recordChange")->willThrowException(new \RuntimeException("Audit failed"));
		$sut = new ApplicationRepository($this->database, $audit, new \Authwave\Security\DomainVerification());

		try {
			$sut->recordClientConnection($deployment->id, new \GT\Http\Uri("http://login.test/"),
				new \Authwave\Security\AnonUser("visitor"));
			self::fail("Expected audit failure");
		}
		catch(\RuntimeException) {
			self::assertFalse($sut->getDeploymentById($deployment->id)->clientConnected);
		}
	}

	public function testSessionRegeneration_reportsAreScopedAndOlderClientsClearStaleClaims():void {
		$deployment = $this->clientDeployment("login.test", true, true, true);
		foreach(["native", "container", "custom", "none", null, "invalid"] as $mode) {
			$this->store->recordSessionRegeneration($deployment->id, $mode);
			self::assertSame([["title" => $deployment->title,
				"regeneration" => $mode === null || $mode === "invalid" ? "unknown" : $mode]],
				$this->store->getSessionRegeneration($this->actor, "mine"));
			self::assertSame(1, (int)$this->database->executeSql(
				"select count(*) as total from ClientSessionSecurity")->fetch()->getInt("total"));
		}
		$this->expectException(HttpNotFound::class);
		$this->store->getSessionRegeneration($this->actor, "foreign");
	}

	public function testSessionRegeneration_newDeploymentIsUnknownAndDeletionCleansReport():void {
		$deployment = $this->clientDeployment("login.test", true, true, true);
		self::assertSame("unknown", $this->store->getSessionRegeneration($this->actor, "mine")[0]["regeneration"]);
		$this->store->recordSessionRegeneration($deployment->id, "none");
		$this->database->executeSql("delete from ApplicationDeployment where id = ?", [$deployment->id]);
		self::assertSame([], $this->store->getSessionRegeneration($this->actor, "mine"));
		self::assertSame(0, (int)$this->database->executeSql(
			"select count(*) as total from ClientSessionSecurity")->fetch()->getInt("total"));
	}

	public function testRecordClientLogin_completesOnceForAnOwnedProductionApplication():void {
		$deployment = $this->clientDeployment("login.test", true, true, true);
		$user = new User("owner", $deployment, "owner@example.test");
		$sut = $this->store;

		$sut->recordClientLogin($user);
		$sut->recordClientLogin($user);

		self::assertTrue($sut->getDeploymentById($deployment->id)->userLoggedIn);
		self::assertTrue($sut->hasClientLogin($this->actor));
		self::assertFalse($sut->hasClientLogin(new User("other", $deployment, "other@example.test")));
		$row = $this->database->executeSql("select userId, detail from Audit where action = 'FIRST_CLIENT_LOGIN'")->fetch();
		self::assertSame("owner", $row->getString("userId"));
		self::assertTrue(json_decode($row->getString("detail"))->to->userLoggedIn);
		self::assertSame(1, (int)$this->database->executeSql(
			"select count(*) as total from Audit where action = 'FIRST_CLIENT_LOGIN'")->fetch()->getInt("total"));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider("ineligibleClientLogins")]
	public function testRecordClientLogin_ineligibleDeploymentDoesNotComplete(string $host,
		bool $production, bool $verified, bool $connected):void {
		$deployment = $this->clientDeployment($host, $production, $verified, $connected);
		$sut = $this->store;

		$sut->recordClientLogin(new User("owner", $deployment, "owner@example.test"));

		self::assertFalse($sut->getDeploymentById($deployment->id)->userLoggedIn);
		self::assertFalse($sut->hasClientLogin($this->actor));
	}

	public static function ineligibleClientLogins():iterable {
		yield ["login.test", true, true, false];
		yield ["login.test", false, true, true];
		yield ["login.test", true, false, true];
		yield ["localhost", true, true, true];
	}

	public function testRecordClientLogin_auditFailureRollsBack():void {
		$deployment = $this->clientDeployment("login.test", true, true, true);
		$audit = $this->createStub(Audit::class);
		$audit->method("recordChange")->willThrowException(new \RuntimeException("Audit failed"));
		$sut = new ApplicationRepository($this->database, $audit, new \Authwave\Security\DomainVerification());

		try {
			$sut->recordClientLogin(new User("owner", $deployment, "owner@example.test"));
			self::fail("Expected audit failure");
		}
		catch(\RuntimeException) {
			self::assertFalse($sut->getDeploymentById($deployment->id)->userLoggedIn);
		}
	}

	#[\PHPUnit\Framework\Attributes\DataProvider("connectionChanges")]
	public function testSaveDeployment_connectionChangesResetClientProgress(DeploymentData $data,
		bool $preserved):void {
		$deployment = $this->clientDeployment("login.test", true, true, true);
		$this->store->recordClientLogin(new User("owner", $deployment, "owner@example.test"));
		$sut = $this->store;

		$saved = $sut->saveDeployment($this->actor, "mine", $deployment->id, $data);

		self::assertSame($preserved, $saved->clientConnected);
		self::assertSame($preserved, $saved->userLoggedIn);
		self::assertSame($preserved, $sut->hasConnectedApplication($this->actor));
	}

	public static function connectionChanges():iterable {
		yield [new DeploymentData("Renamed", "login.test", "https://www.example.test", "/login/"), true];
		yield [new DeploymentData("Development", "other.test", "https://www.example.test", "/login/"), false];
		yield [new DeploymentData("Development", "login.test", "https://changed.test", "/login/"), false];
		yield [new DeploymentData("Development", "login.test", "https://www.example.test", "/signin/"), false];
	}

	public function testSaveDeployment_emailSettingsPersistWithoutResettingConnection():void {
		$created = $this->store->saveDeployment($this->actor, "mine", null, $this->data());
		$this->database->executeSql("update ApplicationDeployment set domainVerified = 1, clientConnected = 1, userLoggedIn = 1 where id = ?", [$created->id]);
		$saved = $this->store->saveDeployment($this->actor, "mine", $created->id,
			new DeploymentData("Development", "login.example.test", "https://www.example.test", "/login/", "account", "team@example.test"));
		$loaded = $this->store->getDeploymentById($saved->id);
		self::assertSame("account@login.example.test", $loaded->getSenderAddress());
		self::assertSame("team@example.test", $loaded->emailReplyTo);
		self::assertTrue($loaded->domainVerified);
		self::assertTrue($loaded->clientConnected);
		self::assertTrue($loaded->userLoggedIn);
		self::assertSame($created->secret, $loaded->secret);
		self::assertSame("account", $this->store->deployments($this->actor, "mine")[0]->emailPrefix);
	}

	public function testSenderUpdatesAreScopedAndDeploymentEditsPreserveThem():void {
		$created = $this->store->saveDeployment($this->actor, "mine", null,
			new DeploymentData("Production", "login.example.test", "https://example.test", "/login/"));
		$this->database->executeSql("update ApplicationDeployment set domainVerified=1, clientConnected=1, userLoggedIn=1 where id=?", [$created->id]);
		$this->store->saveSender($this->actor, "mine", $created->id, " account ", " help@example.test ", " Accounts team ");
		$loaded = $this->store->getDeploymentById($created->id);
		self::assertSame("account@login.example.test", $loaded->getSenderAddress());
		self::assertSame("Accounts team", $loaded->getSenderName());
		self::assertSame("help@example.test", $loaded->emailReplyTo);
		self::assertTrue($loaded->domainVerified);
		self::assertTrue($loaded->clientConnected);
		self::assertTrue($loaded->userLoggedIn);
		self::assertSame($created->secret, $loaded->secret);
		$saved = $this->store->saveDeployment($this->actor, "mine", $created->id,
			new DeploymentData("Renamed", "account.example.test", "https://example.test", "/login/"),
			preserveSender: true);
		self::assertSame("account@account.example.test", $saved->getSenderAddress());
		self::assertSame("help@example.test", $saved->emailReplyTo);
		self::assertSame("Accounts team", $saved->getSenderName());
		self::assertSame("Accounts team", $this->store->getDeploymentById($created->id)->getSenderName());
		$this->store->saveSender($this->actor, "mine", $created->id, "security", "");
		self::assertNull($this->store->getDeploymentById($created->id)->emailReplyTo);
		$row = $this->database->executeSql("select detail from Audit where action='SENDER_SETTINGS_UPDATED' limit 1")->fetch();
		$detail = json_decode($row->getString("detail"), true);
		self::assertSame($created->id, $detail["deploymentId"]);
		self::assertSame("account", $detail["to"]["emailPrefix"]);
		$this->expectException(\InvalidArgumentException::class);
		$this->store->saveSender($this->actor, "mine", "foreign-deployment", "forged", "attacker@example.test");
	}

	public function testInvalidSenderDoesNotOverwriteSavedSettings():void {
		$created = $this->store->saveDeployment($this->actor, "mine", null,
			new DeploymentData("Production", "login.example.test", "https://example.test", "/login/"));
		try {
			$this->store->saveSender($this->actor, "mine", $created->id, "forged@example.test", "help@example.test");
			self::fail("A full email address must not be accepted as a sender prefix.");
		}
		catch(\InvalidArgumentException) {
			self::assertSame("security", $this->store->getDeploymentById($created->id)->emailPrefix);
		}
	}

	public function testSenderRejectsInvalidFromNameWithoutChangingSavedSettings():void {
		$created = $this->store->saveDeployment($this->actor, "mine", null,
			new DeploymentData("Production", "login.example.test", "https://example.test", "/login/"));
		foreach(["", " ", "Injected\r\nBcc: another@example.test", str_repeat("x", 257)] as $name) {
			try {
				$this->store->saveSender($this->actor, "mine", $created->id, "account", "", $name);
				self::fail("Invalid From names must not be accepted.");
			}
			catch(\InvalidArgumentException) {
				self::assertNull($this->store->getDeploymentById($created->id)->emailFromName);
			}
		}
	}

}
