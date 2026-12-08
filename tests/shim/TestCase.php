<?php

declare(strict_types=1);

// Mini-sustituto de PHPUnit\Framework\TestCase, SOLO para ejecutar los tests donde PHPUnit no está instalado.
// Con PHPUnit real (composer install) este archivo no se carga.

namespace PHPUnit\Framework;

class AssertionFailedError extends \Exception{
}

abstract class TestCase{

	public int $assertions = 0;

	protected function setUp() : void{}

	protected function tearDown() : void{}

	public function runSetUp() : void{ $this->setUp(); }

	public function runTearDown() : void{ $this->tearDown(); }

	private function fail(string $msg) : never{
		throw new AssertionFailedError($msg);
	}

	public static function assertSame(mixed $expected, mixed $actual, string $message = "") : void{
		if($expected !== $actual){
			throw new AssertionFailedError(($message !== "" ? $message . ": " : "") . "esperado " . var_export($expected, true) . ", obtenido " . var_export($actual, true));
		}
	}

	public static function assertEquals(mixed $expected, mixed $actual, string $message = "") : void{
		if($expected != $actual){
			throw new AssertionFailedError(($message !== "" ? $message . ": " : "") . "esperado " . var_export($expected, true) . ", obtenido " . var_export($actual, true));
		}
	}

	public static function assertTrue(mixed $v, string $message = "") : void{
		self::assertSame(true, $v, $message);
	}

	public static function assertFalse(mixed $v, string $message = "") : void{
		self::assertSame(false, $v, $message);
	}

	public static function assertNull(mixed $v, string $message = "") : void{
		self::assertSame(null, $v, $message);
	}

	public static function assertNotNull(mixed $v, string $message = "") : void{
		if($v === null){
			throw new AssertionFailedError($message !== "" ? $message : "se esperaba no-null");
		}
	}

	public static function assertCount(int $n, \Countable|array $c, string $message = "") : void{
		self::assertSame($n, \count($c), $message);
	}

	public static function assertEmpty(mixed $v, string $message = "") : void{
		if(!empty($v)){
			throw new AssertionFailedError($message !== "" ? $message : "se esperaba vacío");
		}
	}

	public static function assertContains(mixed $needle, iterable $haystack, string $message = "") : void{
		foreach($haystack as $v){
			if($v === $needle){
				return;
			}
		}
		throw new AssertionFailedError($message !== "" ? $message : "no se encontró " . var_export($needle, true));
	}

	public static function assertInstanceOf(string $class, mixed $v, string $message = "") : void{
		if(!($v instanceof $class)){
			throw new AssertionFailedError($message !== "" ? $message : "se esperaba instancia de $class");
		}
	}

	public static function assertStringContainsString(string $needle, string $haystack, string $message = "") : void{
		if(!\str_contains($haystack, $needle)){
			throw new AssertionFailedError($message !== "" ? $message : "'$needle' no está en '$haystack'");
		}
	}

	public static function assertGreaterThan(int|float $min, int|float $v, string $message = "") : void{
		if(!($v > $min)){
			throw new AssertionFailedError($message !== "" ? $message : "$v no es mayor que $min");
		}
	}

	private ?string $expectedException = null;

	public function expectException(string $class) : void{
		$this->expectedException = $class;
	}

	public function getExpectedException() : ?string{
		return $this->expectedException;
	}
}
