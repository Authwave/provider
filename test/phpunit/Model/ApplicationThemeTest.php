<?php

namespace Authwave\Test\Model;

use Authwave\Model\ApplicationTheme;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class ApplicationThemeTest extends TestCase {
	public function testToCss_onlyKnownKeysAndHexColoursAreRendered():void {
		$sut = new ApplicationTheme("dark", [
			"primary" => "#abcdef",
			"secondary" => "#1234",
			"pageBackground" => "#12345678",
			"buttonPrimaryText" => "#fff",
			"bodyText" => "</style><script>alert(1)</script>",
			"headingText" => ["#fff"],
			"linkText" => "#fff; display:none",
			"unknown" => "#123456",
		], "app");
		self::assertSame(':root[data-flair-theme="bright"][data-color-scheme="dark"] { --theme-color-primary: #abcdef; --theme-color-secondary: #1234; --theme-color-page: #12345678; --theme-button-primary-text: #fff; }', $sut->toCss());
	}

	#[\PHPUnit\Framework\Attributes\DataProvider("invalidJson")]
	public function testFromJson_invalidJsonAndNonObjectsKeepDefaults(string $json):void {
		$sut = ApplicationTheme::fromJson("light", $json, "app");

		self::assertSame("", $sut->toCss());
	}

	#[\PHPUnit\Framework\Attributes\DataProvider("contrastColours")]
	public function testContrastingText(string $background, string $expected):void {
		self::assertSame($expected, ApplicationTheme::contrastingText($background));
	}

	#[\PHPUnit\Framework\Attributes\DataProvider("contrastColours")]
	public function testToCss_legacyPrimaryGetsContrastingText(string $background, string $expected):void {
		$theme = new ApplicationTheme("light", ["primary" => $background], "app");
		self::assertStringContainsString("--theme-button-primary-text: $expected;", $theme->toCss());
	}

	public function testSecondaryColour():void {
		self::assertSame("#9e77ed", ApplicationTheme::secondaryColour("#c328d1"));
		self::assertSame("#77bced", ApplicationTheme::secondaryColour("#000080"));
		self::assertSame("#b2b2b2", ApplicationTheme::secondaryColour("#808080"));
		$theme = new ApplicationTheme("dark", ["primary" => "#000080"], "app");
		self::assertStringContainsString("--theme-color-secondary: #77bced;", $theme->toCss());
	}

	public static function contrastColours():iterable {
		yield ["#FFFF00", "#000000"];
		yield ["#FFFFFF", "#000000"];
		yield ["#000080", "#FFFFFF"];
		yield ["#000000", "#FFFFFF"];
	}

	public static function invalidJson():iterable {
		foreach(['{', 'null', '42', '"#fff"', '[]', '["#fff"]', '{}'] as $json) {
			yield [$json];
		}
	}
	public function testConstruct_rejectsInvalidScheme():void {
		$this->expectException(InvalidArgumentException::class);
		$sut = new ApplicationTheme('dark"] { body { display:none }', [], "app");
	}
}
