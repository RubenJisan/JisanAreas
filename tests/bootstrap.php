<?php

declare(strict_types=1);

// Autoload de la librería + (si no hay PHPUnit) el mini-shim. Los stubs de PocketMine solo se cargan si no existe el real.

spl_autoload_register(static function(string $class) : void{
	$prefix = "rubenjisan\\JisanAreas\\Tests\\";
	if(str_starts_with($class, $prefix)){
		$f = __DIR__ . "/Unit/" . str_replace("\\", "/", substr($class, strlen($prefix))) . ".php";
		if(is_file($f)){
			require $f;
		}
		return;
	}
	$prefix = "rubenjisan\\JisanAreas\\";
	if(str_starts_with($class, $prefix)){
		$f = __DIR__ . "/../src/rubenjisan/JisanAreas/" . str_replace("\\", "/", substr($class, strlen($prefix))) . ".php";
		if(is_file($f)){
			require $f;
		}
	}
});

// libasynql opcional: con LIBASYNQL_SRC=<ruta a libasynql/src> se activan los tests de DatabaseStorage (sin Composer).
if(($src = getenv("LIBASYNQL_SRC")) !== false && $src !== "" && !class_exists(\poggit\libasynql\DataConnector::class, false)){
	spl_autoload_register(static function(string $class) use ($src) : void{
		if(str_starts_with($class, "poggit\\libasynql\\")){
			$f = rtrim($src, "/") . "/" . str_replace("\\", "/", $class) . ".php";
			if(is_file($f)){
				require $f;
			}
		}
	});
}

if(!class_exists(\PHPUnit\Framework\TestCase::class)){
	require __DIR__ . "/shim/TestCase.php";
}
if(!class_exists(\pocketmine\Server::class)){
	require __DIR__ . "/stubs/pocketmine.php";
}
