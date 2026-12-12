<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Tests;

use PHPUnit\Framework\TestCase;
use pocketmine\entity\Location;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\block\FakeBlock;
use pocketmine\event\plugin\PluginDisableEvent;
use pocketmine\player\Player;
use pocketmine\Server;
use pocketmine\world\Position;
use pocketmine\world\World;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\AreaBuilder;
use rubenjisan\JisanAreas\AreaPermission;
use rubenjisan\JisanAreas\AreaService;
use rubenjisan\JisanAreas\Exception\AreaException;
use rubenjisan\JisanAreas\Exception\AreaOverlapException;
use rubenjisan\JisanAreas\Exception\DuplicateAreaException;
use rubenjisan\JisanAreas\Exception\InvalidAreaException;
use rubenjisan\JisanAreas\Exception\UnknownPermissionException;
use rubenjisan\JisanAreas\PermissionState;
use rubenjisan\JisanAreas\Storage\YamlStorage;

final class AreaServiceTest extends TestCase{

	private string $dir;
	private World $world;
	private Server $server;

	protected function setUp() : void{
		$this->dir = sys_get_temp_dir() . "/jisanareas_svc_" . bin2hex(random_bytes(4));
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

	private function plugin() : FakePlugin{
		return new FakePlugin($this->dir);
	}

	private function build(?FakePlugin $plugin = null, ?\Closure $configure = null) : AreaService{
		$b = AreaService::create($plugin ?? $this->plugin())->setSaveDebounce(0.0);
		if($configure !== null){
			$configure($b);
		}
		return $b->build();
	}

	private function pos(int $x, int $y, int $z) : Position{
		return new Position($x, $y, $z, $this->world);
	}

	private function player(string $uuid, int $x = 0, int $y = 0, int $z = 0) : Player{
		return new Player($uuid, $this->pos($x, $y, $z));
	}

	private function box(string $id, int $x1, int $z1, int $x2, int $z2, int $prio = 0) : Area{
		return (new Area($id, "w", $x1, 0, $z1, $x2, 100, $z2))->setPriority($prio);
	}

	public function testCrudAndDuplicates() : void{
		$s = $this->build();
		self::assertTrue($s->isReady());
		$a = $this->box("a", 0, 0, 10, 10);
		$s->addArea($a);
		self::assertSame($a, $s->getArea("a"));
		self::assertSame(1, $s->count());
		self::assertSame($a, $s->getAreaAt($this->pos(5, 5, 5)));
		self::assertNull($s->getAreaAt($this->pos(50, 5, 5)));
		self::assertTrue($s->isInArea($this->pos(5, 5, 5), "a"));
		self::assertFalse($s->isInArea($this->pos(5, 5, 5), "zzz"));
		try{
			$s->addArea($this->box("a", 20, 20, 30, 30));
			self::assertTrue(false, "debió lanzar");
		}catch(DuplicateAreaException $e){
			self::assertStringContainsString("'a'", $e->getMessage());
		}
		self::assertTrue($s->removeArea("a"));
		self::assertFalse($s->removeArea("a"));
		self::assertNull($s->getAreaAt($this->pos(5, 5, 5)));
	}

	public function testAreaCannotBelongToTwoServicesButCanBeReaddedAfterRemoval() : void{
		$s = $this->build();
		$a = $this->box("a", 0, 0, 10, 10);
		$s->addArea($a);
		$other = $this->build(new FakePlugin($this->dir . "_2", "Other"));
		try{
			$other->addArea($a);
			self::assertTrue(false);
		}catch(InvalidAreaException $e){
			self::assertStringContainsString("ya pertenece", $e->getMessage());
		}
		$s->removeArea($a);
		$s->addArea($a);
		self::assertSame($a, $s->getArea("a"));
	}

	public function testCanWithDefaultsPriorityBypassAndOwner() : void{
		$s = $this->build(null, fn(\rubenjisan\JisanAreas\AreaServiceBuilder $b) => $b->setBypass(fn(Player $p) : bool => $p->admin));
		$here = $this->pos(5, 5, 5);
		$p = $this->player("u1");
		self::assertTrue($s->can($p, $here, AreaPermission::BLOCK_BREAK), "sin áreas: permitido por defecto");

		$spawn = $this->box("spawn", 0, 0, 20, 20, 1)->setPermission(AreaPermission::BLOCK_BREAK, false)->setOwner("owner")->addMember("vip", [AreaPermission::BLOCK_BREAK => true]);
		$s->addArea($spawn);
		self::assertFalse($s->can($p, $here, AreaPermission::BLOCK_BREAK));
		self::assertTrue($s->can($p, $here, AreaPermission::BLOCK_PLACE), "otro permiso sin definir: valor por defecto");
		self::assertTrue($s->can("owner", $here, AreaPermission::BLOCK_BREAK), "dueño por id");
		self::assertTrue($s->can($this->player("vip"), $here, AreaPermission::BLOCK_BREAK), "miembro con permiso propio");
		$admin = $this->player("adm");
		$admin->admin = true;
		self::assertTrue($s->can($admin, $here, AreaPermission::BLOCK_BREAK), "bypass global");
		self::assertTrue($s->can($p, $this->pos(100, 5, 100), AreaPermission::BLOCK_BREAK), "fuera del área");

		// un área de mayor prioridad que permite, dentro del spawn
		$plaza = $this->box("plaza", 2, 2, 8, 8, 5)->setPermission(AreaPermission::BLOCK_BREAK, true);
		$s->addArea($plaza);
		self::assertTrue($s->can($p, $here, AreaPermission::BLOCK_BREAK));
		self::assertFalse($s->can($p, $this->pos(15, 5, 15), AreaPermission::BLOCK_BREAK));
	}

	public function testDefaultPolicyDenyAndCustomPermissions() : void{
		$s = $this->build(null, fn($b) => $b->setDefaultPolicy(false)->registerPermission("mochilas.abrir", true));
		$p = $this->player("u");
		self::assertFalse($s->can($p, $this->pos(1, 1, 1), AreaPermission::BLOCK_BREAK), "política DENY sin áreas");
		self::assertTrue($s->can($p, $this->pos(1, 1, 1), "mochilas.abrir"));
		$s->registerPermission("extra.cosa", false);
		self::assertFalse($s->can($p, $this->pos(1, 1, 1), "extra.cosa"));
		$s->addArea($this->box("a", 0, 0, 5, 5)->setPermission(AreaPermission::BLOCK_BREAK, true));
		self::assertTrue($s->can($p, $this->pos(1, 1, 1), AreaPermission::BLOCK_BREAK));
	}

	public function testUnregisteredPermissionThrowsClearly() : void{
		$s = $this->build();
		try{
			$s->can("u", $this->pos(0, 0, 0), "no.existe");
			self::assertTrue(false);
		}catch(UnknownPermissionException $e){
			self::assertStringContainsString("no.existe", $e->getMessage());
		}
		$this->expectException(UnknownPermissionException::class);
		$s->addArea($this->box("a", 0, 0, 5, 5)->setPermission("otro.perm", true));
	}

	public function testMutatingAReggisteredAreaReindexesAndFiresHooks() : void{
		$events = [];
		$s = $this->build(null, function($b) use (&$events) : void{
			$b->onAreaCreate(function(Area $a) use (&$events) : void{ $events[] = "create:" . $a->getId(); })
				->onAreaUpdate(function(Area $a, string $f) use (&$events) : void{ $events[] = "update:" . $a->getId() . ":" . $f; })
				->onAreaRemove(function(Area $a) use (&$events) : void{ $events[] = "remove:" . $a->getId(); });
		});
		$a = $this->box("a", 0, 0, 10, 10, 1);
		$b = $this->box("b", 0, 0, 10, 10, 2);
		$s->addArea($a);
		$s->addArea($b);
		self::assertSame($b, $s->getAreaAt($this->pos(1, 1, 1)));
		$a->setPriority(9);
		self::assertSame($a, $s->getAreaAt($this->pos(1, 1, 1)));
		$a->setBounds(100, 0, 100, 110, 100, 110);
		self::assertSame($b, $s->getAreaAt($this->pos(1, 1, 1)));
		self::assertSame($a, $s->getAreaAt($this->pos(105, 1, 105)));
		$s->removeArea("a");
		self::assertSame(["create:a", "create:b", "update:a:priority", "update:a:bounds", "remove:a"], $events);
	}

	public function testThrowingHookDoesNotBreakTheService() : void{
		$plugin = $this->plugin();
		$s = $this->build($plugin, fn($b) => $b->onAreaCreate(function() : void{ throw new \RuntimeException("boom"); }));
		$s->addArea($this->box("a", 0, 0, 5, 5));
		self::assertTrue($s->hasArea("a"));
		self::assertTrue($plugin->logger->has("boom"));
	}

	public function testSavingIsDebouncedAndRoundTripsThroughYaml() : void{
		$plugin = $this->plugin();
		$s = AreaService::create($plugin)->setSaveDebounce(1000.0)->build();
		$s->addArea($this->box("a", 0, 0, 10, 10)->setOwner("u1")->setProperty("faction", "rojos"));
		$plugin->scheduler->runAll();
		self::assertFalse(is_file($this->dir . "/areas.yml"), "aún dentro de la espera: no escribe");
		$s->saveAsync();
		self::assertTrue(is_file($this->dir . "/areas.yml"));

		$again = $this->build($this->plugin());
		self::assertSame("u1", $again->getArea("a")?->getOwner());
		self::assertSame("rojos", $again->getArea("a")?->getProperty("faction"));
		self::assertSame($again->getArea("a"), $again->getAreaAt($this->pos(5, 5, 5)));
	}

	public function testChangesAreSavedByTheSchedulerAndRemovalsPersist() : void{
		$plugin = $this->plugin();
		$s = $this->build($plugin);
		$s->addArea($this->box("a", 0, 0, 10, 10));
		$s->addArea($this->box("b", 20, 20, 30, 30));
		$plugin->scheduler->runAll();
		self::assertCount(2, $this->build($this->plugin())->getAllAreas());
		$s->removeArea("a");
		$s->getArea("b")?->setPriority(7);
		$plugin->scheduler->runAll();
		$reloaded = $this->build($this->plugin());
		self::assertNull($reloaded->getArea("a"));
		self::assertSame(7, $reloaded->getArea("b")?->getPriority());
	}

	public function testRemoveThenAddSameIdIsNotLost() : void{
		$plugin = $this->plugin();
		$s = $this->build($plugin);
		$s->addArea($this->box("a", 0, 0, 10, 10));
		$s->removeArea("a");
		$s->addArea($this->box("a", 50, 50, 60, 60));
		$plugin->scheduler->runAll();
		$r = $this->build($this->plugin());
		self::assertSame($r->getArea("a"), $r->getAreaAt($this->pos(55, 5, 55)));
	}

	public function testPluginDisableFlushesPendingChanges() : void{
		$plugin = $this->plugin();
		$s = AreaService::create($plugin)->setSaveDebounce(1000.0)->build();
		$s->addArea($this->box("a", 0, 0, 10, 10));
		self::assertFalse(is_file($this->dir . "/areas.yml"));
		$this->server->pm->fire(new PluginDisableEvent($plugin));
		self::assertTrue(is_file($this->dir . "/areas.yml"));
		self::assertSame(0, $s->count(), "el servicio libera todo");
		$this->server->pm->fire(new PluginDisableEvent($plugin)); // idempotente
	}

	public function testCorruptFileIsNeverOverwritten() : void{
		file_put_contents($this->dir . "/areas.yml", "areas: [roto\n  - : :");
		$plugin = $this->plugin();
		$s = $this->build($plugin);
		self::assertTrue($s->isReady());
		self::assertTrue($plugin->logger->has("no se pudieron cargar"));
		$s->addArea($this->box("a", 0, 0, 5, 5));
		$plugin->scheduler->runAll();
		$s->save();
		self::assertStringContainsString("[roto", (string) file_get_contents($this->dir . "/areas.yml"));
	}

	public function testLoadedAreasWithUnregisteredPermissionsAreSkippedWithWarning() : void{
		file_put_contents($this->dir . "/areas.yml", "areas:\n  ok:\n    world: w\n    min: [0, 0, 0]\n    max: [5, 5, 5]\n  raro:\n    world: w\n    min: [0, 0, 0]\n    max: [5, 5, 5]\n    permissions:\n      desconocido.perm: true\n");
		$plugin = $this->plugin();
		$s = $this->build($plugin);
		self::assertTrue($s->hasArea("ok"));
		self::assertFalse($s->hasArea("raro"));
		self::assertTrue($plugin->logger->has("raro"));
		$s2 = $this->build($this->plugin(), fn($b) => $b->registerPermission("desconocido.perm"));
		self::assertTrue($s2->hasArea("raro"));
	}

	public function testParentsCycleDetectionAndOrphaning() : void{
		$s = $this->build();
		$s->addArea($this->box("p", 0, 0, 50, 50, 1)->setPermission(AreaPermission::BLOCK_BREAK, false));
		$s->addArea($this->box("c", 5, 5, 10, 10, 9)->setParent("p"));
		$s->addArea($this->box("g", 6, 6, 7, 7, 20)->setParent("c"));
		$u = $this->player("u");
		self::assertFalse($s->can($u, $this->pos(6, 5, 6), AreaPermission::BLOCK_BREAK), "hereda del abuelo p");
		self::assertSame("p", $s->getEffectiveValue($u, $this->pos(6, 5, 6), AreaPermission::BLOCK_BREAK)->area?->getId());
		try{
			$s->getArea("p")?->setParent("g");
			self::assertTrue(false, "ciclo");
		}catch(InvalidAreaException $e){
			self::assertStringContainsString("ciclo", $e->getMessage());
		}
		try{
			$s->addArea($this->box("x", 0, 0, 1, 1)->setParent("fantasma"));
			self::assertTrue(false);
		}catch(InvalidAreaException $e){
			self::assertStringContainsString("fantasma", $e->getMessage());
		}
		self::assertCount(1, $s->getChildren("p"));
		$s->removeArea("p");
		self::assertNull($s->getArea("c")?->getParent(), "los hijos quedan sin padre");
		self::assertTrue($s->can($u, $this->pos(6, 5, 6), AreaPermission::BLOCK_BREAK));
	}

	public function testPropertyIndexFollowsChanges() : void{
		$s = $this->build();
		$a = $this->box("a", 0, 0, 5, 5)->setProperty("faction", "rojos");
		$b = $this->box("b", 10, 10, 15, 15)->setProperty("faction", "azules")->setProperty("n", 1);
		$s->addArea($a);
		$s->addArea($b);
		self::assertSame([$a], $s->getAreasByProperty("faction", "rojos"));
		self::assertCount(2, $s->getAreasByProperty("faction"));
		self::assertSame([], $s->getAreasByProperty("faction", "verdes"));
		$a->setProperty("faction", "azules");
		self::assertSame([], $s->getAreasByProperty("faction", "rojos"));
		self::assertCount(2, $s->getAreasByProperty("faction", "azules"));
		$a->removeProperty("faction");
		self::assertSame([$b], $s->getAreasByProperty("faction", "azules"));
		self::assertSame([], $s->getAreasByProperty("n", "1"), "comparación estricta: 1 != '1'");
		self::assertSame([$b], $s->getAreasByProperty("n", 1));
		$s->removeArea("b");
		self::assertSame([], $s->getAreasByProperty("faction"));
		self::assertSame([], $s->getAreasByProperty("n"));
	}

	public function testBulkAddIsAtomicWhenOneIsInvalid() : void{
		$s = $this->build();
		$s->addArea($this->box("dup", 0, 0, 1, 1));
		try{
			$s->addAreas([$this->box("n1", 10, 10, 11, 11), $this->box("dup", 20, 20, 21, 21)]);
			self::assertTrue(false);
		}catch(DuplicateAreaException){
		}
		self::assertFalse($s->hasArea("n1"));
		$s->addAreas([$this->box("n1", 10, 10, 11, 11), $this->box("n2", 12, 12, 13, 13)]);
		self::assertSame("n2", $s->getAreaAtXYZ("w", 12, 1, 12)?->getId());
	}

	public function testWorldPolicy() : void{
		$plugin = $this->plugin();
		$s = $this->build($plugin);
		$s->addArea(new Area("ghost", "no_existe", 0, 0, 0, 1, 1, 1));
		self::assertTrue($plugin->logger->has("no_existe"));
		$strict = $this->build(new FakePlugin($this->dir . "_s", "Strict"), fn($b) => $b->setFailOnMissingWorld(true));
		$this->expectException(InvalidAreaException::class);
		$strict->addArea(new Area("ghost", "no_existe", 0, 0, 0, 1, 1, 1));
	}

	public function testSpatialQueries() : void{
		$s = $this->build();
		$s->addArea($this->box("a", 0, 0, 20, 20, 1));
		$s->addArea($this->box("b", 10, 10, 40, 40, 2));
		$s->addArea($this->box("far", 500, 500, 510, 510, 3));
		self::assertSame(["b", "a"], array_map(fn(Area $x) => $x->getId(), $s->getAreasAt($this->pos(15, 5, 15))));
		self::assertSame(["a"], array_map(fn(Area $x) => $x->getId(), $s->getAreasIntersecting($s->getArea("b"))));
		self::assertTrue($s->wouldOverlap("w", 18, 0, 18, 100, 100, 100));
		self::assertFalse($s->wouldOverlap("w", 100, 0, 100, 120, 100, 120));
		self::assertFalse($s->wouldOverlap("w", 500, 0, 500, 505, 100, 505, "far"), "ignora la propia");
		self::assertSame(["b", "a"], array_map(fn(Area $x) => $x->getId(), $s->getAreasInChunk("w", 0, 0)));
		self::assertSame([], $s->getAreasInChunk("w", 10, 10));
		self::assertCount(1, $s->getAreasInChunk("w", 31, 31));
		self::assertSame([], $s->getAreasByOwner("nadie"));
		self::assertCount(3, $s->getAreasByWorld("w"));
		self::assertSame([], $s->getAreasByWorld("otro"));
	}

	public function testWorldWideArea() : void{
		$s = $this->build();
		$s->addArea((new Area("todo", "w", 0, 0, 0, 0, 0, 0, false, true))->setPermission(AreaPermission::BLOCK_PLACE, false)->setPriority(-100));
		$s->addArea($this->box("zona", 0, 0, 10, 10, 0)->setPermission(AreaPermission::BLOCK_PLACE, true));
		$u = $this->player("u");
		self::assertFalse($s->can($u, $this->pos(99999, 70, -99999), AreaPermission::BLOCK_PLACE));
		self::assertTrue($s->can($u, $this->pos(5, 70, 5), AreaPermission::BLOCK_PLACE));
	}

	public function testConditionalPermission() : void{
		$s = $this->build();
		$night = false;
		$a = $this->box("a", 0, 0, 10, 10)->setPermission(AreaPermission::BLOCK_BREAK, true);
		$a->setPermissionCondition(AreaPermission::BLOCK_BREAK, function() use (&$night) : bool{ return $night; });
		$s->addArea($a);
		$u = $this->player("u");
		self::assertTrue($s->can($u, $this->pos(1, 1, 1), AreaPermission::BLOCK_BREAK), "condición falsa: cae al valor por defecto (permitido)");
		$a->setPermission(AreaPermission::BLOCK_BREAK, false);
		self::assertTrue($s->can($u, $this->pos(1, 1, 1), AreaPermission::BLOCK_BREAK), "regla DENY inactiva mientras la condición sea false");
		$night = true;
		self::assertFalse($s->can($u, $this->pos(1, 1, 1), AreaPermission::BLOCK_BREAK));
	}

	public function testProtectionListenerCancelsAndOverrides() : void{
		$s = $this->build();
		$s->addArea($this->box("spawn", 0, 0, 20, 20)->setPermission(AreaPermission::BLOCK_BREAK, false)->setOwner("dueno"));
		$s->enableListener([AreaPermission::BLOCK_BREAK]);
		$block = new FakeBlock($this->pos(5, 5, 5));
		$fire = function(string $uuid, ?FakeBlock $b = null) : BlockBreakEvent{
			$e = new BlockBreakEvent($this->player($uuid), $b ?? new FakeBlock($this->pos(5, 5, 5)));
			$this->server->pm->fire($e);
			return $e;
		};
		self::assertTrue($fire("extraño")->isCancelled());
		self::assertFalse($fire("dueno")->isCancelled());
		self::assertFalse($fire("extraño", new FakeBlock($this->pos(500, 5, 500)))->isCancelled(), "fuera del área");
		$s->enableListener()->override(AreaPermission::BLOCK_BREAK, function(object $e, AreaService $areas) : void{
			// la lambda reemplaza el manejo por defecto: aquí permitimos siempre
		});
		self::assertFalse($fire("extraño")->isCancelled(), "override reemplaza el manejo por defecto");
		$s->enableListener()->removeOverride(AreaPermission::BLOCK_BREAK);
		self::assertTrue($fire("extraño")->isCancelled());
		$breakHandlers = array_filter($this->server->pm->handlers, fn($h) => $h[0] === BlockBreakEvent::class && $h[2] === \pocketmine\event\EventPriority::HIGH);
		self::assertCount(1, $breakHandlers, "enableListener repetido no duplica handlers");
	}

	public function testCreationModeDefaultCreation() : void{
		$s = $this->build();
		$p = $this->player("builder");
		$mode = $s->enableCreationMode($p, false, (new AreaBuilder())->setId("nueva")->setName("Zona")->setPriority(3)->setOwner("builder"));
		$e1 = new BlockBreakEvent($p, new FakeBlock($this->pos(10, 70, -5)));
		$this->server->pm->fire($e1);
		self::assertTrue($e1->isCancelled(), "el bloque no se rompe");
		self::assertFalse($s->hasArea("nueva"));
		self::assertNotNull($mode->getPos1());
		$e2 = new BlockBreakEvent($p, new FakeBlock($this->pos(-4, 80, 12)));
		$this->server->pm->fire($e2);
		self::assertTrue($e2->isCancelled());
		$a = $s->getArea("nueva");
		self::assertNotNull($a);
		self::assertSame([-4, 70, -5], $a->getMin());
		self::assertSame([10, 80, 12], $a->getMax());
		self::assertSame(3, $a->getPriority());
		self::assertSame("Zona", $a->getName());
		self::assertFalse($mode->isActive());
		// la sesión terminó: el siguiente golpe ya es normal
		$e3 = new BlockBreakEvent($p, new FakeBlock($this->pos(0, 70, 0)));
		$this->server->pm->fire($e3);
		self::assertFalse($e3->isCancelled());
	}

	public function testCreationModeFullHeightAndOnCreateOverride() : void{
		$s = $this->build();
		$p = $this->player("builder");
		$seen = null;
		$s->enableCreationMode($p, true, (new AreaBuilder())->setId("alta")->setPriority(1))
			->onCreate(function(Player $pl, AreaBuilder $b, Location $p1, Location $p2) use (&$seen, $s) : void{
				$seen = [$pl, $p1->x, $p2->x];
				$b->setName("desde-lambda")->register($s);
			});
		$this->server->pm->fire(new BlockBreakEvent($p, new FakeBlock($this->pos(0, 64, 0))));
		$this->server->pm->fire(new BlockBreakEvent($p, new FakeBlock($this->pos(9, 200, 9))));
		self::assertSame($p, $seen[0]);
		$a = $s->getArea("alta");
		self::assertNotNull($a);
		self::assertSame("desde-lambda", $a->getName());
		self::assertSame([0, -64, 0], $a->getMin(), "alto completo: mínimo real del mundo");
		self::assertSame([9, 319, 9], $a->getMax(), "alto completo: máximo real del mundo");
	}

	public function testCreationModeWithoutIdGeneratesAutomaticId() : void{
		$plugin = $this->plugin();
		$s = $this->build($plugin);
		$p = $this->player("builder");
		$s->enableCreationMode($p);
		$this->server->pm->fire(new BlockBreakEvent($p, new FakeBlock($this->pos(0, 64, 0))));
		$this->server->pm->fire(new BlockBreakEvent($p, new FakeBlock($this->pos(3, 64, 3))));
		self::assertSame(1, $s->count(), "sin id el área se crea igual, con id automático");
		$ids = array_keys($s->getAllAreas());
		self::assertSame(1, preg_match('/^area_[0-9a-f]{16}$/', (string) $ids[0]));
		self::assertFalse($plugin->logger->has("Falta el id"));
		self::assertNull($s->getCreationMode($p));
	}

	public function testAutoGeneratedIdsAreUniqueAndFormatted() : void{
		$s = $this->build();
		$seen = [];
		for($i = 0; $i < 300; ++$i){
			$area = (new AreaBuilder())->setWorld("w")->setBounds($i * 10, 0, 0, $i * 10 + 5, 10, 5)->register($s);
			self::assertNotNull($area);
			self::assertSame(1, preg_match('/^area_[0-9a-f]{16}$/', $area->getId()));
			$seen[$area->getId()] = true;
		}
		self::assertCount(300, $seen);
		self::assertSame(300, $s->count());
	}

	public function testEmptyIdMeansAutoAndExplicitIdStillWins() : void{
		$s = $this->build();
		$auto = (new AreaBuilder())->setId("")->setId(null)->setWorld("w")->setBounds(0, 0, 0, 5, 5, 5)->register($s);
		self::assertNotNull($auto);
		self::assertTrue(str_starts_with($auto->getId(), "area_"));
		$fixed = (new AreaBuilder())->setId("spawn")->setWorld("w")->setBounds(20, 0, 0, 25, 5, 5)->register($s);
		self::assertSame("spawn", $fixed?->getId());
		self::assertTrue($s->hasArea("spawn"));
		self::assertSame($auto, $s->getArea($auto->getId()));
	}

	public function testAutoIdSurvivesSaveAndReloadFromYaml() : void{
		$plugin = $this->plugin();
		$s = $this->build($plugin);
		$area = (new AreaBuilder())->setWorld("w")->setBounds(0, 0, 0, 10, 10, 10)->setOwner("u1")->register($s);
		self::assertNotNull($area);
		$plugin->scheduler->runAll();
		$again = $this->build($this->plugin());
		self::assertSame("u1", $again->getArea($area->getId())?->getOwner(), "el id automático se guarda y se recupera igual");
		self::assertSame(1, $again->count());
	}

	public function testSameBuilderWithoutIdGivesDifferentIdsEachBuild() : void{
		$b = (new AreaBuilder())->setWorld("w")->setBounds(0, 0, 0, 5, 5, 5);
		self::assertTrue($b->build()->getId() !== $b->build()->getId());
	}

	public function testAutoIdWorksWithDenyOverlapAndOnSuccess() : void{
		$s = $this->build();
		$got = null;
		$mk = fn() => (new AreaBuilder())->setWorld("w")->setBounds(0, 0, 0, 10, 10, 10)->setDenyOverlap(true);
		$mk()->register($s, function(Area $a) use (&$got) : void{ $got = $a->getId(); });
		self::assertNotNull($got);
		self::assertTrue($s->hasArea($got));
		$failed = null;
		$mk()->register($s, null, function(AreaException $e) use (&$failed) : void{ $failed = $e::class; });
		self::assertSame(AreaOverlapException::class, $failed);
		self::assertSame(1, $s->count());
	}

	public function testDisableCreationModeAndQuit() : void{
		$s = $this->build();
		$p = $this->player("builder");
		$s->enableCreationMode($p);
		self::assertNotNull($s->getCreationMode($p));
		$s->disableCreationMode($p);
		self::assertNull($s->getCreationMode($p));
		$s->enableCreationMode($p);
		$this->server->pm->fire(new \pocketmine\event\player\PlayerQuitEvent($p));
		self::assertNull($s->getCreationMode($p));
	}

	public function testBuilderValidationAndEmptyArgumentRule() : void{
		$b = (new AreaBuilder())->setId("")->setName(null)->setPriority(null);
		try{
			$b->build();
			self::assertTrue(false);
		}catch(InvalidAreaException $e){
			self::assertStringContainsString("límites", $e->getMessage(), "id vacío = automático; lo que falta son los límites");
		}
		try{
			(new AreaBuilder())->setId("x")->setWorld("w")->build();
			self::assertTrue(false);
		}catch(InvalidAreaException $e){
			self::assertStringContainsString("límites", $e->getMessage());
		}
		$a = (new AreaBuilder())->setId("x")->setWorld("w")->setBounds(5, 1, 5, 0, 9, 0)->setPriority(0)->setIgnoreY(false)->build();
		self::assertSame([0, 1, 0], $a->getMin());
		$loc1 = new Location(1.7, 64.2, -0.5, $this->world);
		$loc2 = new Location(-3.2, 70.0, 4.9, $this->world);
		$c = (new AreaBuilder())->setId("l")->setPositions($loc1, $loc2)->build();
		self::assertSame([-4, 64, -1], $c->getMin(), "floor de cada coordenada");
		self::assertSame([1, 70, 4], $c->getMax());
		$this->expectException(\InvalidArgumentException::class);
		(new AreaBuilder())->setId("m")->setPositions($loc1, new Location(0, 0, 0, new World("otro")))->build();
	}

	public function testEffectiveValueReportsDeciderAndDefault() : void{
		$s = $this->build();
		$s->addArea($this->box("a", 0, 0, 10, 10)->setPermission(AreaPermission::ITEM_DROP, false));
		$u = $this->player("u");
		$r = $s->getEffectiveValue($u, $this->pos(1, 1, 1), AreaPermission::ITEM_DROP);
		self::assertSame(PermissionState::DENY, $r->state);
		self::assertSame("a", $r->area?->getId());
		$r = $s->getEffectiveValue($u, $this->pos(1, 1, 1), AreaPermission::ITEM_PICKUP);
		self::assertSame(PermissionState::ALLOW, $r->state);
		self::assertNull($r->area);
	}

	public function testStorageLoadsAreasSeparatelyPerPlugin() : void{
		$a = new FakePlugin($this->dir, "A");
		$b = new FakePlugin($this->dir . "_b", "B");
		$sa = $this->build($a);
		$sb = $this->build($b);
		$sa->addArea($this->box("solo-a", 0, 0, 5, 5));
		self::assertFalse($sb->hasArea("solo-a"), "ambientes aislados por plugin");
		$sb->registerPermission("b.perm");
		self::assertFalse($sa->isPermissionRegistered("b.perm"));
		@rmdir($this->dir . "_b");
	}
}
