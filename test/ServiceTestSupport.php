<?php
namespace Authwave\Service\Test;

use Closure;
use RuntimeException;
use Throwable;

class Test {
	private static int $failed = 0;
	private static int $passed = 0;

	public static function run(string $name, Closure $action):void {
		try { $action(); self::$passed++; echo "PASS $name\n"; }
		catch(Throwable $error) { self::$failed++; fwrite(STDERR, "FAIL $name: $error\n"); }
	}

	public static function same(mixed $expected, mixed $actual):void {
		if($expected !== $actual) throw new RuntimeException("Expected " . var_export($expected, true) . ", got " . var_export($actual, true));
	}

	public static function check(bool $condition, string $message = "Assertion failed"):void {
		if(!$condition) throw new RuntimeException($message);
	}

	public static function throws(Closure $action):void {
		try { $action(); }
		catch(Throwable) { return; }
		throw new RuntimeException("Expected an exception.");
	}

	public static function finish():never {
		echo self::$passed . " passed, " . self::$failed . " failed\n";
		exit(self::$failed ? 1 : 0);
	}
}
