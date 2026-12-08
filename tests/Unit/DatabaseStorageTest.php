<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Tests;

use PHPUnit\Framework\TestCase;
use pocketmine\Server;
use pocketmine\world\Position;
use pocketmine\world\World;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\AreaPermission;
use rubenjisan\JisanAreas\AreaService;
use rubenjisan\JisanAreas\Storage\DatabaseStorage;
use SQLite3;

/**
 * Se ejecuta solo si libasynql está disponible (composer require-dev, o LIBASYNQL_SRC=<ruta> sin Composer) y existe ext-sqlite3.
 */
final class DatabaseStorageTest extends TestCase{

	private ?SQLite3 $db = null;
	private string $dir = "";

	private function available() : bool{
		return class_exists(\poggit\libasynql\DataConnector::class) && class_exists(SQLite3::class);
	}

	protected function setUp() : void{
		$this->dir = sys_get_temp_dir() . "/jisanareas_db_" . bin2hex(random_bytes(4));
		mkdir($this->dir);
		if($this->available()){
			$this->db = new SQLite3($this->dir . "/test.sqlite");
		}
	}

	protected function tearDown() : void{
		$this->db?->close();
		foreach(glob($this->dir . "/*") ?: [] as $f){
			@unlink($f);
		}
		@rmdir($this->dir);
	}

	private function storage(?SqliteFakeConnector $c = null, string $prefix = "t_") : DatabaseStorage{
		$s = DatabaseStorage::create($c ?? new SqliteFakeConnector($this->db), DatabaseStorage::SQLITE, $prefix);
		$s->bind("Plugin");
		return $s;
	}

	/** @return list<Area> */
	private function load(DatabaseStorage $s) : array{
		$out = null;
		$s->load(function(array $l) use (&$out) : void{ $out = $l; }, function(\Throwable $e) : void{ throw $e; }, function(string $w) : void{ throw new \RuntimeException($w); });
		self::assertNotNull($out);
		return $out;
	}

	/** @param list<Area> $list @return array<string, Area> */
	private function byId(array $list) : array{
		$m = [];
		foreach($list as $a){
			$m[$a->getId()] = $a;
		}
		return $m;
	}

	private function sample() : Area{
		$a = (new Area("zona", "w", 5, 1, -7, -9, 40, 30, false, false, 1700000000))
			->setName("Zona 'peligrosa'")->setPriority(-2)->setOwner("u-owner")
			->addMember("u1", ["block.break" => true, "block.place" => false])->addMember("u2")
			->setPermission("attack.player", false)
			->setProperty("faction", "rojos")->setProperty("cfg", ["a" => [1, 2.5, true], "txt" => "con \"comillas\" y ; punto"]);
		$a->loadParent("padre");
		return $a;
	}

	public function testGeneratedSqlParsesAndNamesAreUniquePerPrefix() : void{
		if(!$this->available()){
			self::assertTrue(true);
			return;
		}
		$c = new SqliteFakeConnector($this->db);
		$this->storage($c, "a_");
		$this->storage($c, "b_"); // otro prefijo en el mismo conector: sin duplicados
		$this->expectException(\InvalidArgumentException::class);
		$this->storage($c, "a_"); // mismo prefijo: libasynql lo rechaza (documentado)
	}

	public function testRoundTripThroughRealSqlite() : void{
		if(!$this->available()){
			self::assertTrue(true);
			return;
		}
		$s = $this->storage();
		self::assertSame([], $this->load($s));
		$a = $this->sample();
		$ignore = new Area("alto", "w", 0, 9, 0, 3, 9, 3, true);
		$wide = new Area("mundo", "w2", 0, 0, 0, 0, 0, 0, false, true);
		$ok = false;
		$s->save(["zona" => $a, "alto" => $ignore, "mundo" => $wide], [], [], function() use (&$ok) : void{ $ok = true; });
		self::assertTrue($ok);

		$loaded = $this->byId($this->load($this->storage(null, "t_x")));
		self::assertSame([], $loaded, "otro prefijo = otras tablas");
		$loaded = $this->byId($this->load($this->storage(new SqliteFakeConnector($this->db))));
		self::assertCount(3, $loaded);
		$b = $loaded["zona"];
		self::assertSame($a->getName(), $b->getName());
		self::assertSame($a->getMin(), $b->getMin());
		self::assertSame($a->getMax(), $b->getMax());
		self::assertSame($a->getPriority(), $b->getPriority());
		self::assertSame($a->getOwner(), $b->getOwner());
		self::assertSame("padre", $b->getParent());
		self::assertSame($a->getMembers(), $b->getMembers());
		self::assertSame($a->getPermissions(), $b->getPermissions());
		self::assertSame($a->getProperties(), $b->getProperties());
		self::assertSame(1700000000, $b->getCreatedAt());
		self::assertTrue($loaded["alto"]->isIgnoreY());
		self::assertTrue($loaded["alto"]->containsXYZ("w", 1, -99999, 1));
		self::assertTrue($loaded["mundo"]->isWorldWide());
	}

	public function testUpdateAndDeleteReplaceMembersAndRows() : void{
		if(!$this->available()){
			self::assertTrue(true);
			return;
		}
		$s = $this->storage();
		$a = $this->sample();
		$other = new Area("otra", "w", 0, 0, 0, 1, 1, 1);
		$s->save(["zona" => $a, "otra" => $other], [], []);
		$a->removeMember("u1");
		$a->setPriority(9);
		$s->save(["zona" => $a], [], []);
		$loaded = $this->byId($this->load($s));
		self::assertSame(9, $loaded["zona"]->getPriority());
		self::assertFalse($loaded["zona"]->isMember("u1"));
		self::assertTrue($loaded["zona"]->isMember("u2"));
		self::assertCount(2, $loaded);
		$s->save([], ["zona"], []);
		$loaded = $this->byId($this->load($s));
		self::assertSame(["otra"], array_keys($loaded));
		self::assertSame(0, (int) $this->db->querySingle("SELECT COUNT(*) FROM t_area_members"), "se borraron los miembros del área eliminada");
	}

	public function testErrorsAreReportedToOnError() : void{
		if(!$this->available()){
			self::assertTrue(true);
			return;
		}
		$s = $this->storage();
		$this->db->exec("DROP TABLE t_areas");
		$err = null;
		$s->save(["zona" => $this->sample()], [], [], null, function(\Throwable $e) use (&$err) : void{ $err = $e; });
		self::assertNotNull($err);
	}

	public function testServiceEndToEndWithDatabase() : void{
		if(!$this->available()){
			self::assertTrue(true);
			return;
		}
		$server = Server::reset();
		$server->wm->existing["w"] = true;
		$world = new World("w");
		$plugin = new FakePlugin($this->dir, "DbPlugin");
		$connector = new SqliteFakeConnector($this->db);
		$svc = AreaService::create($plugin)->setStorage(DatabaseStorage::create($connector, DatabaseStorage::SQLITE))->setSaveDebounce(0.0)->setBatchSize(2)->build();
		self::assertTrue($svc->isReady());
		for($i = 0; $i < 5; ++$i){
			$svc->addArea((new Area("a$i", "w", $i * 20, 0, 0, $i * 20 + 5, 50, 5))->setOwner("u")->setProperty("i", $i));
		}
		$svc->getArea("a0")?->setPermission(AreaPermission::BLOCK_BREAK, false);
		$plugin->scheduler->runAll(); // lote 1 (máx. 2 operaciones)
		self::assertSame(2, (int) $this->db->querySingle("SELECT COUNT(*) FROM dbplugin_areas"), "solo el primer lote");
		$plugin->scheduler->runAll();
		$plugin->scheduler->runAll();
		self::assertSame(5, (int) $this->db->querySingle("SELECT COUNT(*) FROM dbplugin_areas"));
		$svc->removeArea("a4");
		$svc->save();
		self::assertSame(4, (int) $this->db->querySingle("SELECT COUNT(*) FROM dbplugin_areas"));

		$plugin2 = new FakePlugin($this->dir, "DbPlugin");
		$svc2 = AreaService::create($plugin2)->setStorage(DatabaseStorage::create(new SqliteFakeConnector($this->db), DatabaseStorage::SQLITE))->build();
		self::assertSame(4, $svc2->count());
		self::assertFalse($svc2->can("x", new Position(2, 5, 2, $world), AreaPermission::BLOCK_BREAK));
		self::assertSame("a2", $svc2->getAreaAt(new Position(42, 5, 2, $world))?->getId());
		self::assertSame([$svc2->getArea("a3")], $svc2->getAreasByProperty("i", 3));
	}
}
