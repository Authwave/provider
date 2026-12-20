<?php
namespace Authwave\Test\Integration;

use Authwave\Model\{Application, ApplicationDeployment, ApplicationRepository, ApplicationSessionPolicy};
use Authwave\Security\{AnonUser, Audit, UnsupportedSessionManagement};
use Authwave\Session\LoginSession;
use GT\Cipher\{InitVector, Key};
use GT\Cipher\Message\PlainTextMessage;
use GT\Http\{Response, Uri};
use GT\Session\{Session, SessionStore};
use PHPUnit\Framework\Attributes\{DataProvider, PreserveGlobalState, RunTestsInSeparateProcesses};
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
class LoginSessionManagementRequestTest extends TestCase {
	#[DataProvider("requests")]
	public function testIncomingLoginEnforcesConfiguredPolicy(mixed $version, int $maximum,
		int $idle, bool $allowed):void {
		require dirname(__DIR__, 2) . "/page/_common.php";
		$secret = str_repeat("s", 32);
		$deployment = new ApplicationDeployment("deployment",
			new Application("app", "Example", "sender@example.test"),
			"Example", $secret, "https://app.example.test", "/callback");
		$session = $this->createStub(Session::class);
		$anonymous = new AnonUser("visitor");
		$login = new LoginSession(new SessionStore("login", $session), $this->createStub(Audit::class), $anonymous);
		$apps = $this->createMock(ApplicationRepository::class);
		$apps->expects(self::once())->method("getDeploymentById")->with("deployment")->willReturn($deployment);
		$apps->expects(self::once())->method("getSessionPolicyByApplicationId")->with("app")
			->willReturn(new ApplicationSessionPolicy("app", $maximum, $idle));
		$apps->expects($allowed ? self::once() : self::never())->method("recordClientConnection");
		$response = $this->createMock(Response::class);
		$response->expects($allowed ? self::once() : self::never())->method("redirect")->with("/");
		$iv = new InitVector();
		$payload = ["action" => "login", "secretIv" => (string)new InitVector(),
			"sessionRegeneration" => "container"];
		if($version !== null) { $payload["sessionManagement"] = $version; }
		$cipher = (new PlainTextMessage(http_build_query($payload), $iv))->encrypt(new Key($secret));
		$uri = new Uri("https://login.example.test/?" . http_build_query([
			"c" => (string)$cipher, "i" => (string)$iv, "d" => "deployment"]));
		try {
			\go($apps, $this->createStub(\Authwave\User\UserRepository::class), $uri, $login,
				$session, $response, new \GT\Config\Config(), new \GT\Dom\HTMLDocument("<html><body></body></html>"),
				$anonymous, $this->createStub(\GT\Cookie\CookieHandler::class),
				$this->createStub(\Authwave\Admin\Onboarding\AdminProvider::class));
			self::assertTrue($allowed, "Unsupported client was accepted");
			self::assertSame($deployment, $login->getDeployment());
			self::assertSame($version, $login->getDataKey("sessionManagement"));
			self::assertSame("container", $login->getDataKey("sessionRegeneration"));
		}
		catch(UnsupportedSessionManagement $error) {
			self::assertFalse($allowed, "Supported client was rejected");
			self::assertSame(400, $error->getHttpCode());
			self::assertNull($login->getDeployment(), "Rejected request changed login state");
		}
	}

	public static function requests():iterable {
		foreach([[30, 0], [0, 15], [30, 15]] as [$maximum, $idle]) {
			foreach(["1", "2", null, "0", "3", "", ["2"]] as $version) {
				yield [$version, $maximum, $idle, in_array($version, ["1", "2"], true)];
			}
		}
		foreach(["1", "2", null, "0", "3", "", ["2"]] as $version) {
			yield [$version, 0, 0, $version === null || is_string($version)];
		}
	}
}
