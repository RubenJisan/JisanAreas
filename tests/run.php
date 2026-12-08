<?php

declare(strict_types=1);

// Ejecutor mínimo: php tests/run.php [filtro]. Con PHPUnit real usa `vendor/bin/phpunit` (ver phpunit.xml).

require __DIR__ . "/bootstrap.php";

$filter = $argv[1] ?? "";
$passed = 0;
$failed = 0;
$assertions = 0;
foreach(glob(__DIR__ . "/Unit/*Test.php") as $file){
	$class = "rubenjisan\\JisanAreas\\Tests\\" . basename($file, ".php");
	if($filter !== "" && !str_contains($class, $filter)){
		continue;
	}
	$ref = new ReflectionClass($class);
	foreach($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $m){
		if(!str_starts_with($m->getName(), "test")){
			continue;
		}
		$t = new $class();
		try{
			$t->runSetUp();
			try{
				$t->{$m->getName()}();
				$exp = $t->getExpectedException();
				if($exp !== null){
					throw new \PHPUnit\Framework\AssertionFailedError("se esperaba la excepción $exp");
				}
			}catch(\Throwable $e){
				$exp = $t->getExpectedException();
				if($exp === null || !($e instanceof $exp)){
					throw $e;
				}
			}
			$t->runTearDown();
			++$passed;
			echo "  ok   {$ref->getShortName()}::{$m->getName()}\n";
		}catch(\Throwable $e){
			++$failed;
			echo "  FAIL {$ref->getShortName()}::{$m->getName()}\n       " . get_class($e) . ": " . $e->getMessage() . "\n       " . $e->getFile() . ":" . $e->getLine() . "\n";
		}
	}
}
echo "\n$passed pasaron, $failed fallaron\n";
exit($failed > 0 ? 1 : 0);
