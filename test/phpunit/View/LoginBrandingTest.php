<?php
namespace Authwave\Test\View;

use Authwave\Model\{Application, ApplicationDeployment};
use Authwave\View\LoginBranding;
use GT\Dom\HTMLDocument;
use GT\DomTemplate\Binder;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LoginBrandingTest extends TestCase {
	#[DataProvider("productionSelections")]
	public function testApply_usesApplicationIdentityAndIdentifiesNonProduction(?string $production,
		string $deploymentTitle, bool $badge):void {
		$application = new Application("branding-test-no-logo", "RealTest", null,
			productionApplicationDeploymentId: $production);
		$deployment = new ApplicationDeployment("deployment", $application, $deploymentTitle,
			"secret", "client.test", "/");
		$bindings = [];
		$binder = $this->createMock(Binder::class);
		$binder->expects(self::atLeastOnce())->method("bindKeyValue")->willReturnCallback(function(string $key, mixed $value)use(&$bindings):void {
			$bindings[$key] = $value;
		});
		$sut = new LoginBranding();

		$sut->apply(new HTMLDocument(), $binder, $deployment);

		self::assertSame("RealTest", $bindings["applicationName"]);
		self::assertSame("RealTest - Login", $bindings["title"]);
		self::assertSame($deploymentTitle, $bindings["deploymentName"]);
		self::assertSame($badge, $bindings["nonProduction"]);
	}

	public function testApply_includesSavedColourAndCustomCss():void {
		$css = ".auth-heading h1 { letter-spacing: 2px; }";
		$theme = new \Authwave\Model\ApplicationTheme("light", ["primary" => "#1570EF", "cssOverrides" => $css], "app");
		$application = new Application("app", "My app", null, themes: [$theme]);
		$deployment = new ApplicationDeployment("deployment", $application, "Production", "secret", "client.test", "/");
		$document = new HTMLDocument();
		(new LoginBranding())->apply($document, $this->createStub(Binder::class), $deployment);
		$style = $document->querySelector("#application-theme")->textContent;
		self::assertStringContainsString("--theme-color-primary: #1570EF", $style);
		self::assertStringContainsString($css, $style);
	}

	public static function productionSelections():iterable {
		yield "production" => ["deployment", "Production", false];
		yield "development" => ["other-deployment", "Development", true];
		yield "no production selected" => [null, "Development", true];
	}

	public function testApply_selectsSavedGitHubThemeAndScopesBrandColoursToIt():void {
		$theme = new \Authwave\Model\ApplicationTheme("light", [
			"uiTheme" => "GitHub", "primary" => "#123456",
		], "app");
		$application = new Application("app", "My app", null, themes: [$theme]);
		$deployment = new ApplicationDeployment("deployment", $application, "Production",
			"secret", "client.test", "/");
		$document = new HTMLDocument();
		(new LoginBranding())->apply($document, $this->createStub(Binder::class), $deployment);

		self::assertSame("github", $document->documentElement->getAttribute("data-flair-theme"));
		self::assertSame("github", $document->documentElement->getAttribute("data-application-flair-theme"));
		self::assertStringContainsString(':root[data-flair-theme="github"][data-color-scheme="light"]',
			$document->querySelector("#application-theme")->textContent);
		self::assertStringContainsString("--theme-color-primary: #123456",
			$document->querySelector("#application-theme")->textContent);
	}
}
