<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use pocketmine\entity\Location;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\FakeBlock;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\world\Position;
use pocketmine\world\World;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\AreaBuilder;
use rubenjisan\JisanAreas\AreaService;
use rubenjisan\JisanAreas\Exception\AreaException;
use rubenjisan\JisanAreas\Exception\AreaOverlapException;
use rubenjisan\JisanAreas\Exception\DuplicateAreaException;

/** Reclamos (denyOverlap), áreas cuadradas por radio y callbacks onSuccess/onFail. */
final class ClaimTest extends TestCase{

	private string $dir;
	private World $world;
	private Server $server;

	protected function setUp() : void{
		$this->dir = sys_get_temp_dir() . "/jisanareas_claim_" . bin2hex(random_bytes(4));
		mkdir($this->dir);
		$this->server = Server::reset();
		$this->server->wm->existing["w"] = true;
		$this->world = new World("w");
	}

	protected function tearDown() : void{
		foreach(glob($this->dir . "/*") ?: [] as $f){
			@unlink($f);
		}
		@rmdir($this->dir);
	}

	private function build(?FakePlugin $plugin = null, ?\Closure $configure = null) : AreaService{
		$b = AreaService::create($plugin ?? new FakePlugin($this->dir))->setSaveDebounce(0.0);
		if($configure !== null){
			$configure($b);
		}
		return $b->build();
	}

	private function loc(float $x, float $y, float $z, ?World $w = null) : Location{
		return new Location($x, $y, $z, $w ?? $this->world);
	}

	private function claim(string $id, int $x1, int $z1, int $x2, int $z2) : AreaBuilder{
		return (new AreaBuilder())->setId($id)->setWorld("w")->setBounds($x1, 0, $z1, $x2, 100, $z2)->setDenyOverlap(true);
	}

	// ------------------------------------------------------------------ setSquare

	public function testSquareAroundLocationWithRadius() : void{
		$a = (new AreaBuilder())->setId("sq")->setSquare($this->loc(10.7, 64.9, -3.2), 2)->build();
		self::assertTrue($a->isIgnoreY(), "por defecto cubre todo el alto");
		self::assertSame(8, $a->getMinX());
		self::assertSame(12, $a->getMaxX());
		self::assertSame(-6, $a->getMinZ(), "floor(-3.2) = -4; -4 - 2");
		self::assertSame(-2, $a->getMaxZ());
		self::assertTrue($a->containsXYZ("w", 10, -50, -4));
		self::assertTrue($a->containsXYZ("w", 8, 9999, -6), "esquina");
		self::assertFalse($a->containsXYZ("w", 13, 64, -4));
		self::assertFalse($a->containsXYZ("w", 10, 64, -1));
		self::assertSame(5 * 5 * Area::IGNORE_Y_HEIGHT, $a->getVolume());
	}

	public function testSquareRadiusZeroIsASingleColumnAndVerticalRadiusMakesACube() : void{
		$col = (new AreaBuilder())->setId("c")->setSquare($this->loc(5, 70, 5), 0)->build();
		self::assertTrue($col->containsXYZ("w", 5, 0, 5));
		self::assertFalse($col->containsXYZ("w", 6, 0, 5));
		$cube = (new AreaBuilder())->setId("k")->setSquare($this->loc(0, 64, 0), 3, 1)->build();
		self::assertFalse($cube->isIgnoreY());
		self::assertSame([-3, 63, -3], $cube->getMin());
		self::assertSame([3, 65, 3], $cube->getMax());
	}

	public function testSquareTakesWorldFromLocationAndOverridesPreviousBounds() : void{
		$other = new World("otro");
		$a = (new AreaBuilder())->setId("s")->setWorld("w")->setBounds(0, 0, 0, 100, 100, 100)->setSquare($this->loc(1, 1, 1, $other), 1)->build();
		self::assertSame("otro", $a->getWorld());
		self::assertSame(-0, $a->getMinX());
		self::assertSame(2, $a->getMaxX());
	}

	public function testSquareValidation() : void{
		$b = new AreaBuilder();
		$b->setId("s")->setWorld("w")->setBounds(0, 0, 0, 5, 5, 5)->setSquare(null, 3)->setSquare($this->loc(0, 0, 0), null);
		self::assertSame([5, 5, 5], $b->build()->getMax(), "null no hace nada");
		$this->expectException(InvalidArgumentException::class);
		$b->setSquare($this->loc(0, 0, 0), -1);
	}

	// ------------------------------------------------------------------ denyOverlap

	public function testDenyOverlapThrowsWithConflictsAndSavesNothing() : void{
		$plugin = new FakePlugin($this->dir);
		$s = $this->build($plugin);
		$this->claim("base", 0, 0, 20, 20)->register($s);
		$plugin->scheduler->runAll();
		$before = (string) file_get_contents($this->dir . "/areas.yml");
		try{
			$this->claim("invasor", 10, 10, 30, 30)->register($s);
			self::assertTrue(false, "debió lanzar");
		}catch(AreaOverlapException $e){
			self::assertSame("invasor", $e->getAreaId());
			self::assertSame(["base"], array_map(fn(Area $a) => $a->getId(), $e->getConflicts()));
			self::assertStringContainsString("está dentro de otra área", $e->getMessage());
		}
		self::assertFalse($s->hasArea("invasor"));
		$plugin->scheduler->runAll();
		self::assertSame($before, (string) file_get_contents($this->dir . "/areas.yml"), "lo rechazado no llega al archivo");
		self::assertSame(1, $this->build(new FakePlugin($this->dir))->count());
	}

	public function testOverlapShapes() : void{
		$s = $this->build();
		$this->claim("base", 0, 0, 20, 20)->register($s);
		$ok = fn(string $id, int $x1, int $z1, int $x2, int $z2) : bool => $this->claim($id, $x1, $z1, $x2, $z2)->register($s, null, fn() => null) !== null;
		self::assertFalse($ok("dentro", 5, 5, 8, 8), "totalmente dentro");
		self::assertFalse($ok("encima", -5, -5, 30, 30), "rodea a la existente");
		self::assertFalse($ok("borde", 20, 20, 25, 25), "comparte un bloque de esquina");
		self::assertFalse($ok("parcial", 15, -10, 40, 3), "solape parcial");
		self::assertTrue($ok("vecina", 21, 0, 30, 20), "adyacente sin tocar: permitido");
		self::assertTrue($ok("lejos", 100, 100, 110, 110));
		self::assertSame(3, $s->count());
	}

	public function testOverlapIsOffByDefaultAndPerWorldAndIgnoresWorldWide() : void{
		$s = $this->build();
		$s->addArea((new Area("mundo", "w", 0, 0, 0, 0, 0, 0, false, true)));
		$this->claim("a", 0, 0, 20, 20)->register($s);
		self::assertTrue($s->hasArea("a"), "las áreas de mundo completo no cuentan como conflicto");
		(new AreaBuilder())->setId("libre")->setWorld("w")->setBounds(5, 0, 5, 8, 100, 8)->register($s);
		self::assertTrue($s->hasArea("libre"), "sin setDenyOverlap se permite solapar");
		$this->server->wm->existing["otro"] = true;
		(new AreaBuilder())->setId("otro_mundo")->setWorld("otro")->setBounds(0, 0, 0, 20, 100, 20)->setDenyOverlap(true)->register($s);
		self::assertTrue($s->hasArea("otro_mundo"), "otro mundo no choca");
	}

	public function testDenyOverlapConsidersHeightAndIgnoreY() : void{
		$s = $this->build();
		(new AreaBuilder())->setId("bajo")->setWorld("w")->setBounds(0, 0, 0, 10, 50, 10)->setDenyOverlap(true)->register($s);
		$arriba = (new AreaBuilder())->setId("alto")->setWorld("w")->setBounds(0, 60, 0, 10, 90, 10)->setDenyOverlap(true);
		self::assertNotNull($arriba->register($s, null, fn() => null), "misma columna pero distinta altura: no se solapan");
		$todo = (new AreaBuilder())->setId("todo")->setSquare($this->loc(5, 70, 5), 1)->setDenyOverlap(true);
		self::assertNull($todo->register($s, null, fn() => null), "alto completo choca con ambas");
	}

	public function testCallbacksOnSuccessAndOnFailAndNoThrowWhenOnFailGiven() : void{
		$s = $this->build();
		$ok = [];
		$fail = [];
		$r1 = $this->claim("base", 0, 0, 20, 20)->register($s, function(Area $a) use (&$ok) : void{ $ok[] = $a->getId(); }, function() use (&$fail) : void{ $fail[] = "no debe"; });
		self::assertNotNull($r1);
		$r2 = $this->claim("choca", 5, 5, 30, 30)->register($s, function(Area $a) use (&$ok) : void{ $ok[] = $a->getId(); }, function(AreaException $e, ?Area $a) use (&$fail) : void{
			$fail[] = [get_class($e), $a?->getId()];
		});
		self::assertNull($r2);
		self::assertSame(["base"], $ok);
		self::assertSame([[AreaOverlapException::class, "choca"]], $fail);
		// duplicado también va a onFail
		$dup = [];
		$this->claim("base", 500, 500, 510, 510)->register($s, null, function(AreaException $e) use (&$dup) : void{ $dup[] = get_class($e); });
		self::assertSame([DuplicateAreaException::class], $dup);
	}

	public function testThrowingCallbacksAreCaught() : void{
		$plugin = new FakePlugin($this->dir);
		$s = $this->build($plugin);
		self::assertNotNull($this->claim("a", 0, 0, 5, 5)->register($s, function() : void{ throw new \RuntimeException("exploto"); }));
		self::assertTrue($plugin->logger->has("exploto"));
		self::assertTrue($s->hasArea("a"));
	}

	public function testAddAreaDirectCallsAndReturnValue() : void{
		$s = $this->build();
		self::assertTrue($s->addArea(new Area("a", "w", 0, 0, 0, 5, 5, 5), true));
		$got = null;
		self::assertFalse($s->addArea(new Area("b", "w", 3, 0, 3, 9, 5, 9), true, null, function(AreaException $e) use (&$got) : void{ $got = $e; }));
		self::assertInstanceOf(AreaOverlapException::class, $got);
		self::assertTrue($s->addArea(new Area("b", "w", 3, 0, 3, 9, 5, 9), false));
	}

	public function testBulkDenyOverlapChecksExistingAndWithinBatchAtomically() : void{
		$s = $this->build();
		$s->addArea(new Area("x", "w", 0, 0, 0, 10, 10, 10));
		$fail = null;
		self::assertFalse($s->addAreas([new Area("n1", "w", 100, 0, 100, 110, 10, 110), new Area("n2", "w", 5, 0, 5, 6, 6, 6)], true, null, function(AreaException $e, ?Area $a) use (&$fail) : void{ $fail = [$e, $a?->getId()]; }));
		self::assertInstanceOf(AreaOverlapException::class, $fail[0]);
		self::assertSame("n2", $fail[1]);
		self::assertFalse($s->hasArea("n1"), "atómico");
		self::assertFalse($s->addAreas([new Area("m1", "w", 200, 0, 200, 210, 10, 210), new Area("m2", "w", 205, 0, 205, 220, 10, 220)], true, null, fn() => null), "choque dentro del mismo lote");
		$added = null;
		self::assertTrue($s->addAreas([new Area("m1", "w", 200, 0, 200, 210, 10, 210), new Area("m2", "w", 300, 0, 300, 310, 10, 310)], true, function(array $l) use (&$added) : void{ $added = array_map(fn(Area $a) => $a->getId(), $l); }));
		self::assertSame(["m1", "m2"], $added);
	}

	public function testOverlapCannotBeCheckedWhileLoading() : void{
		$plugin = new FakePlugin($this->dir);
		$gate = new class implements \rubenjisan\JisanAreas\Storage\AreaStorage{
			public ?\Closure $finish = null;

			public function bind(string $pluginName) : void{}

			public function load(\Closure $onLoaded, \Closure $onError, \Closure $onWarning) : void{ $this->finish = $onLoaded; }

			public function save(array $dirty, array $removedIds, array $all, ?\Closure $onSuccess = null, ?\Closure $onError = null) : void{ $onSuccess?->__invoke(); }

			public function flush() : void{}

			public function isAsync() : bool{ return true; }
		};
		$s = AreaService::create($plugin)->setStorage($gate)->build();
		self::assertFalse($s->isReady());
		$msg = null;
		self::assertFalse($s->addArea(new Area("a", "w", 0, 0, 0, 5, 5, 5), true, null, function(AreaException $e) use (&$msg) : void{ $msg = $e->getMessage(); }));
		self::assertStringContainsString("cargando", (string) $msg);
		self::assertTrue($s->addArea(new Area("b", "w", 0, 0, 0, 5, 5, 5)), "sin denyOverlap se puede mientras carga");
		($gate->finish)([]);
		self::assertTrue($s->isReady());
		self::assertTrue($s->hasArea("b"));
	}

	// ------------------------------------------------------------------ remove / reload / save / carga

	public function testRemoveCallbacks() : void{
		$s = $this->build();
		$s->addArea(new Area("a", "w", 0, 0, 0, 5, 5, 5));
		$removed = null;
		$fail = null;
		self::assertTrue($s->removeArea("a", function(Area $a) use (&$removed) : void{ $removed = $a->getId(); }));
		self::assertSame("a", $removed);
		self::assertFalse($s->removeArea("a", null, function(AreaException $e) use (&$fail) : void{ $fail = $e->getMessage(); }));
		self::assertStringContainsString("'a'", (string) $fail);
		self::assertFalse($s->removeArea("a"), "sin lambdas sigue sin lanzar");
	}

	public function testSaveAsyncCallbacksAndReloadCallbacks() : void{
		$s = $this->build();
		$s->addArea(new Area("a", "w", 0, 0, 0, 5, 5, 5));
		$saved = 0;
		$s->saveAsync(function() use (&$saved) : void{ ++$saved; });
		self::assertSame(1, $saved);
		$s->saveAsync(function() use (&$saved) : void{ ++$saved; });
		self::assertSame(2, $saved, "sin pendientes también avisa");
		$reloaded = null;
		$s->reload(function(AreaService $svc) use (&$reloaded) : void{ $reloaded = $svc->count(); });
		self::assertSame(1, $reloaded);
	}

	public function testLoadFailureCallbacks() : void{
		file_put_contents($this->dir . "/areas.yml", "areas: [roto\n  - : :");
		$builderFail = null;
		$s = $this->build(null, function($b) use (&$builderFail) : void{
			$b->onLoadFail(function(\Throwable $e) use (&$builderFail) : void{ $builderFail = $e->getMessage(); })
				->onReady(function() use (&$builderFail) : void{ $builderFail = "ready-no-debe"; });
		});
		self::assertNotNull($builderFail);
		self::assertStringContainsString("YAML", (string) $builderFail);
		$reloadFail = null;
		$s->reload(function() use (&$reloadFail) : void{ $reloadFail = "ok-no-debe"; }, function(\Throwable $e) use (&$reloadFail) : void{ $reloadFail = "fail"; });
		self::assertSame("fail", $reloadFail);
		unlink($this->dir . "/areas.yml");
		$okReload = null;
		$s->reload(function() use (&$okReload) : void{ $okReload = "ok"; });
		self::assertSame("ok", $okReload);
	}

	// ------------------------------------------------------------------ modo creación + reclamo

	public function testCreationModeClaimDefaultPathWithOnFailAndOnSuccess() : void{
		$s = $this->build();
		$p = new Player("jugador", new Position(0, 64, 0, $this->world));
		$claimData = fn(string $id) => (new AreaBuilder())->setId($id)->setDenyOverlap(true)->setOwner("jugador");
		$ok = [];
		$fail = [];
		$flow = function(string $id, int $x1, int $z1, int $x2, int $z2) use ($s, $p, $claimData, &$ok, &$fail) : void{
			$s->enableCreationMode($p, true, $claimData($id))
				->onSuccess(function(Area $a) use (&$ok) : void{ $ok[] = $a->getId(); })
				->onFail(function(AreaException $e, ?Area $a) use (&$fail) : void{ $fail[] = get_class($e); });
			$this->server->pm->fire(new BlockBreakEvent($p, new FakeBlock(new Position($x1, 64, $z1, $this->world))));
			$this->server->pm->fire(new BlockBreakEvent($p, new FakeBlock(new Position($x2, 64, $z2, $this->world))));
		};
		$flow("primera", 0, 0, 10, 10);
		$flow("segunda", 5, 5, 20, 20);
		$flow("tercera", 50, 50, 60, 60);
		self::assertSame(["primera", "tercera"], $ok);
		self::assertSame([AreaOverlapException::class], $fail);
		self::assertFalse($s->hasArea("segunda"));
	}

	public function testCreationModeMissingIdGeneratesIdAndCallsOnSuccess() : void{
		$s = $this->build();
		$p = new Player("j", new Position(0, 64, 0, $this->world));
		$created = null;
		$failed = false;
		$s->enableCreationMode($p)
			->onSuccess(function(Area $a) use (&$created) : void{ $created = $a; })
			->onFail(function() use (&$failed) : void{ $failed = true; });
		$this->server->pm->fire(new BlockBreakEvent($p, new FakeBlock(new Position(0, 64, 0, $this->world))));
		$this->server->pm->fire(new BlockBreakEvent($p, new FakeBlock(new Position(3, 64, 3, $this->world))));
		self::assertFalse($failed);
		self::assertNotNull($created);
		self::assertTrue(str_starts_with($created->getId(), "area_"));
		self::assertSame($created, $s->getArea($created->getId()));
	}

	public function testFactionClaimScenario() : void{
		$s = $this->build();
		$claim = fn(string $faction, float $x, float $z, int $radius) => (new AreaBuilder())
			->setId("claim_" . $faction)->setSquare($this->loc($x, 64, $z), $radius)->setDenyOverlap(true)
			->setProperty("faction", $faction)->setPriority(5);
		$events = [];
		$onFail = function(AreaException $e) use (&$events) : void{
			$events[] = $e instanceof AreaOverlapException ? "choque con " . $e->getConflicts()[0]->getProperty("faction") : "otro";
		};
		self::assertNotNull($claim("rojos", 0, 0, 10)->register($s, null, $onFail));
		self::assertNull($claim("azules", 15, 0, 10)->register($s, null, $onFail), "se pisan en x=5..10");
		self::assertNotNull($claim("verdes", 40, 0, 10)->register($s, null, $onFail));
		self::assertSame(["choque con rojos"], $events);
		self::assertSame(["claim_rojos", "claim_verdes"], array_keys($s->getAllAreas()));
		self::assertSame("rojos", $s->getAreaAtXYZ("w", 3, 200, -4)?->getProperty("faction"));
	}

	public function testOnPos1RunsOnFirstSelectionAndAgainWhenPos2IsInAnotherWorld() : void{
		$s = $this->build();
		$other = new World("otro");
		$p = new Player("j", new Position(0, 64, 0, $this->world));
		$calls = [];
		$s->enableCreationMode($p, false, (new AreaBuilder())->setId("z"))
			->onPos1(function(Player $pl, Location $pos1) use (&$calls, $p) : void{ $calls[] = [$pl === $p, $pos1->getWorld()->getFolderName(), (int) $pos1->x]; });
		$this->server->pm->fire(new BlockBreakEvent($p, new FakeBlock(new Position(4, 64, 4, $this->world))));
		$this->server->pm->fire(new BlockBreakEvent($p, new FakeBlock(new Position(9, 64, 9, $other))));
		self::assertSame([[true, "w", 4], [true, "otro", 9]], $calls, "pos2 en otro mundo cuenta como nueva pos1");
		$this->server->pm->fire(new BlockBreakEvent($p, new FakeBlock(new Position(12, 64, 12, $other))));
		self::assertCount(2, $calls, "la segunda posición NO dispara onPos1");
		self::assertTrue($s->hasArea("z"));
	}
}
