<?php
namespace Authwave\Test\Model;

use Authwave\Model\ApplicationSessionPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ApplicationSessionPolicyTest extends TestCase {
	#[DataProvider("invalidTimeouts")]
	public function testConstruct_rejectsInvalidTimeouts(int $maximum, int $idle):void {
		$this->expectException(InvalidArgumentException::class);
		$sut = new ApplicationSessionPolicy("app", $maximum, $idle);
	}

	public function testZeroDisablesEachLimitAndSmallerMaximumsAreAllowed():void {
		$defaults = new ApplicationSessionPolicy("app");
		self::assertSame(0, $defaults->maximumLifetimeMinutes);
		self::assertSame(0, $defaults->idleTimeoutMinutes);
		self::assertFalse($defaults->hasLimits());
		foreach([[0, 300], [300, 0], [60, 300]] as [$maximum, $idle]) {
			$policy = new ApplicationSessionPolicy("app", $maximum, $idle);
			self::assertTrue($policy->hasLimits());
		}
	}

	public static function invalidTimeouts():iterable {
		yield [-1, 1];
		yield [60, -1];
		yield [65536, 1];
		yield [1, 65536];
	}
}
