<?php

declare(strict_types=1);

/**
 * Benchmark del camino caliente: AreaService::canXYZ() con distinta cantidad de áreas.
 *   php bench/benchmark.php            (usa los stubs de PocketMine de tests/stubs; no necesita servidor)
 * Mide la librería, no PocketMine: sirve para ver cómo escala, no como cifra absoluta del servidor.
 */

require __DIR__ . "/../tests/bootstrap.php";

use pocketmine\Server;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\AreaPermission;
use rubenjisan\JisanAreas\AreaService;
use rubenjisan\JisanAreas\Tests\FakePlugin;

require_once __DIR__ . "/../tests/Unit/FakePlugin.php";

function bench(string $label, int $ops, \Closure $fn) : void{
	$fn(); // calentamiento
	$t = hrtime(true);
	for($i = 0; $i < $ops; ++$i){
		$fn();
	}
	$ns = (hrtime(true) - $t) / $ops;
	printf("    %-46s %8.0f ns/op  (%.2f M ops/s)\n", $label, $ns, 1000 / $ns);
}

$dir = sys_get_temp_dir() . "/jisanareas_bench";
@mkdir($dir);
$sizes = [100, 1000, 10000, 100000];
mt_srand(7);

foreach($sizes as $n){
	Server::reset()->wm->existing["w"] = true;
	@unlink($dir . "/areas.yml");
	$plugin = new FakePlugin($dir);
	$svc = AreaService::create($plugin)->setSaveDebounce(1e9)->build();

	// áreas pequeñas (parcelas ~20x20) repartidas en una cuadrícula; mundo grande
	$side = (int) ceil(sqrt($n));
	$areas = [];
	for($i = 0; $i < $n; ++$i){
		$gx = ($i % $side) * 40;
		$gz = intdiv($i, $side) * 40;
		$areas[] = (new Area("p$i", "w", $gx, 0, $gz, $gx + 20, 100, $gz + 20))->setPriority($i % 3)
			->setOwner("o$i")->setPermission(AreaPermission::BLOCK_BREAK, false);
	}
	$t = hrtime(true);
	$svc->addAreas($areas);
	$build = (hrtime(true) - $t) / 1e6;
	$stats = $svc->getIndexStats();
	$span = $side * 40;
	printf("\n== %d áreas (carga en lote: %.1f ms, chunks indexados: %d, memoria PHP: %.1f MB)\n", $n, $build, $stats["chunkEntries"], memory_get_usage() / 1048576);

	bench("can() dentro de una parcela (hit)", 400000, fn() => $svc->canXYZ("u", "w", 5 + 40 * mt_rand(0, $side - 1), 50, 5, AreaPermission::BLOCK_BREAK));
	bench("can() en un hueco entre parcelas (miss)", 400000, fn() => $svc->canXYZ("u", "w", 30, 50, 30, AreaPermission::BLOCK_BREAK));
	bench("can() lejos de todo (chunk sin áreas)", 400000, fn() => $svc->canXYZ("u", "w", $span * 3, 50, $span * 3, AreaPermission::BLOCK_BREAK));
	bench("can() en otro mundo sin áreas", 400000, fn() => $svc->canXYZ("u", "otro", 5, 50, 5, AreaPermission::BLOCK_BREAK));
	bench("getAreaAtXYZ (hit)", 400000, fn() => $svc->getAreaAtXYZ("w", 5, 50, 5));

	// ahora con un área de mundo completo y una grande que fuerzan la fusión + caché
	$svc->addArea((new Area("mundo", "w", 0, 0, 0, 0, 0, 0, false, true))->setPriority(-5)->setPermission(AreaPermission::BLOCK_PLACE, false));
	$svc->addArea((new Area("enorme", "w", 0, 0, 0, $span, 100, $span))->setPriority(-1)->setPermission(AreaPermission::BLOCK_PLACE, true));
	bench("can() con área mundial + enorme (hit, caché)", 400000, fn() => $svc->canXYZ("u", "w", 5, 50, 5, AreaPermission::BLOCK_PLACE));
	bench("can() con área mundial + enorme (hueco)", 400000, fn() => $svc->canXYZ("u", "w", 30, 50, 30, AreaPermission::BLOCK_PLACE));
	$st = $svc->getIndexStats();
	printf("    (grandes: %d, entradas de caché: %d)\n", $st["largeAreas"], $st["cacheEntries"]);

	$t = hrtime(true);
	$svc->getArea("p0")?->setBounds(10000, 0, 10000, 10020, 100, 10020);
	printf("    reindexar UN área tras cambiar sus límites: %.3f ms\n", (hrtime(true) - $t) / 1e6);
}
echo "\n";
