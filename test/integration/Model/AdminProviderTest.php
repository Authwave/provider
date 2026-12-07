<?php
namespace Authwave\Test\Integration\Model;

use Authwave\Admin\Onboarding\AdminProvider;
use Authwave\Model\ApplicationRepository;
use Authwave\Security\{Audit, DomainVerification};
use GT\Database\{Database, Connection\Settings};
use GT\Http\Uri;
use PHPUnit\Framework\TestCase;

class AdminProviderTest extends TestCase {
	private Database $database;
	private ApplicationRepository $applications;

	protected function setUp():void {
		$this->database = new Database(new Settings("query", "sqlite", ":memory:"));
		foreach(explode(";", file_get_contents("test/behat/database/schema/001-schema.sql")) as $sql) {
			if(trim($sql) !== "") $this->database->executeSql($sql);
		}
		$this->applications = new ApplicationRepository($this->database,
			new Audit($this->database->queryCollection("audit")), new DomainVerification());
	}

	public function testEmptyProviderBootstrapsItsOwnIdentityWithoutCustomerOwnership():void {
		$provider = new AdminProvider($this->database, $this->applications, "admin.authwave.com");
		$deployment = $provider->deployment(new Uri("https://admin.authwave.com/"));
		self::assertSame(AdminProvider::DEPLOYMENT_ID, $deployment->id);
		self::assertSame("admin.authwave.com", $deployment->providerHost);
		self::assertSame("https://admin.authwave.com", $deployment->clientHost);
		self::assertSame(32, strlen($deployment->secret));
		self::assertSame(0, $this->database->executeSql("select count(*) as total from UserAdmin")->fetch()->getInt("total"));
		self::assertSame($deployment->secret, $provider->deployment(new Uri("https://admin.authwave.com/login/"))->secret);
		self::assertSame(1, $this->database->executeSql("select count(*) as total from ApplicationDeployment")->fetch()->getInt("total"));
	}

	public function testMatchesExactConfiguredHostIncludingDevelopmentPort():void {
		$provider = new AdminProvider($this->database, $this->applications, "LOCALHOST:9090");
		self::assertTrue($provider->matches(new Uri("http://localhost:9090/")));
		self::assertFalse($provider->matches(new Uri("http://localhost:9091/")));
		self::assertFalse($provider->matches(new Uri("https://login.example.com/")));
		self::assertFalse($provider->matches(new Uri("http://localhost.evil.test:9090/")));
		self::assertFalse((new AdminProvider($this->database, $this->applications))->matches(new Uri("http://localhost:9090/")));
	}

	public function testChangingAdminHostnameKeepsExistingLoginIdentity():void {
		$provider = new AdminProvider($this->database, $this->applications, "old.example.com");
		$old = $provider->deployment(new Uri("http://old.example.com/"));
		$provider = new AdminProvider($this->database, $this->applications, "admin.authwave.com");
		$new = $provider->deployment(new Uri("https://admin.authwave.com/"));
		self::assertSame($old->id, $new->id);
		self::assertSame($old->secret, $new->secret);
		self::assertSame("admin.authwave.com", $new->providerHost);
		self::assertSame("https://admin.authwave.com", $new->clientHost);
	}

	public function testOtherHostCannotCreateInternalIdentity():void {
		$provider = new AdminProvider($this->database, $this->applications, "admin.authwave.com");
		$this->expectException(\InvalidArgumentException::class);
		$provider->deployment(new Uri("https://login.example.com/"));
	}
}
