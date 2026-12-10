<?php
namespace Authwave\Test\Model;

use Authwave\Model\LogoUpload;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class LogoUploadTest extends TestCase {
	#[DataProvider("svgUploads")]
	public function testSvgValidation(string $content, ?string $expected):void {
		$path = tempnam(sys_get_temp_dir(), "authwave-logo-");
		try {
			file_put_contents($path, $content);
			self::assertSame($expected, (new LogoUpload())->extension($path));
		}
		finally {
			unlink($path);
		}
	}

	public static function svgUploads():iterable {
		$open = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24">';
		yield "vector logo" => [$open . '<path d="M0 0h24v24z" fill="#123456"/></svg>', "svg"];
		yield "embedded colours" => [$open . '<style>.brand { fill: #123456; }</style><path class="brand" d="M0 0h24v24z"/></svg>', "svg"];
		yield "internal gradient" => [$open . '<defs><linearGradient id="g"><stop stop-color="#fff"/></linearGradient></defs><path fill="url(#g)"/></svg>', "svg"];
		yield "script" => [$open . '<script>alert(1)</script></svg>', null];
		yield "event handler" => [$open . '<path onclick="alert(1)"/></svg>', null];
		yield "embedded HTML" => [$open . '<foreignObject><div/></foreignObject></svg>', null];
		yield "external use" => [$open . '<use href="https://example.test/logo.svg#x"/></svg>', null];
		yield "external paint" => [$open . '<path fill="url(https://example.test/paint)"/></svg>', null];
		yield "CSS stylesheet" => [$open . '<style>@import "https://example.test/style.css";</style></svg>', null];
		yield "XML stylesheet" => ['<?xml-stylesheet href="https://example.test/style.css"?>' . $open . '</svg>', null];
		yield "DTD" => ['<!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]>' . $open . '<text>&x;</text></svg>', null];
		yield "invalid XML" => [$open . '<path>', null];
		yield "not an image" => ['not an image', null];
	}
}
