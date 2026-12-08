<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Tests;

use PHPUnit\Framework\TestCase;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\Exception\InvalidAreaException;
use rubenjisan\JisanAreas\Storage\AreaSerializer;
use rubenjisan\JisanAreas\Storage\YamlStorage;

final class StorageTest extends TestCase{

	private string $dir;

	protected function setUp() : void{
		$this->dir = sys_get_temp_dir() . "/jisanareas_" . bin2hex(random_bytes(4));
		mkdir($this->dir);
	}

	protected function tearDown() : void{
		foreach(glob($this->dir . "/*") ?: [] as $f){
			@unlink($f);
		}
		@rmdir($this->dir);
	}

	private function full() : Area{
		return (new Area("123", "mundo", 5, 1, -7, -9, 40, 30, false, false, 1700000000))
			->setName("Spawn")->setPriority(-2)->setOwner("uuid-owner")
			->addMember("uuid-m", ["block.break" => true, "block.place" => false])
			->setPermission("attack.player", false)
			->setProperty("faction", "rojos")->setProperty("cfg", ["a" => [1, 2.5, true], "b" => []])->setProperty("n", 0);
	}

	private function same(Area $a, Area $b) : void{
		self::assertSame($a->getId(), $b->getId());
		self::assertSame($a->getName(), $b->getName());
		self::assertSame($a->getWorld(), $b->getWorld());
		self::assertSame($a->getMin(), $b->getMin());
		self::assertSame($a->getMax(), $b->getMax());
		self::assertSame($a->isIgnoreY(), $b->isIgnoreY());
		self::assertSame($a->isWorldWide(), $b->isWorldWide());
		self::assertSame($a->getPriority(), $b->getPriority());
		self::assertSame($a->getOwner(), $b->getOwner());
		self::assertSame($a->getParent(), $b->getParent());
		self::assertSame($a->getMembers(), $b->getMembers());
		self::assertSame($a->getPermissions(), $b->getPermissions());
		self::assertSame($a->getProperties(), $b->getProperties());
		self::assertSame($a->getCreatedAt(), $b->getCreatedAt());
	}

	public function testArrayRoundTrip() : void{
		$a = $this->full();
		$this->same($a, AreaSerializer::fromArray("123", AreaSerializer::toArray($a)));
	}

	public function testRowRoundTrip() : void{
		$a = $this->full();
		$a->loadParent("padre");
		$row = AreaSerializer::toRow($a, 1800000000);
		$b = AreaSerializer::fromRow($row, $a->getMembers());
		$this->same($a, $b);
		self::assertSame(1800000000, $row["updated_at"]);
	}

	public function testIgnoreYAndWorldWideRoundTrip() : void{
		$a = new Area("y", "w", 0, 9, 0, 5, 9, 5, true);
		$b = AreaSerializer::fromArray("y", AreaSerializer::toArray($a));
		self::assertTrue($b->isIgnoreY());
		self::assertTrue($b->containsXYZ("w", 3, -9999, 3));
		$w = new Area("ww", "w", 0, 0, 0, 0, 0, 0, false, true);
		$c = AreaSerializer::fromArray("ww", AreaSerializer::toArray($w));
		self::assertTrue($c->isWorldWide());
		$r = AreaSerializer::fromRow(AreaSerializer::toRow($a, 1), []);
		self::assertTrue($r->isIgnoreY());
	}

	public function testInvalidFieldsGiveClearErrors() : void{
		foreach([
			[["world" => "w", "min" => [0, 0], "max" => [1, 1, 1]], "min"],
			[["world" => "w", "min" => [0, 0, 0], "max" => [1, 1, 1], "priority" => "alta"], "priority"],
			[["world" => "", "min" => [0, 0, 0], "max" => [1, 1, 1]], "world"],
			[["world" => "w", "min" => [0, 0, 0], "max" => [1, 1, 1], "permissions" => ["block.break" => "si"]], "permissions"],
		] as [$data, $needle]){
			try{
				AreaSerializer::fromArray("x", $data);
				self::assertTrue(false, "debió fallar con $needle");
			}catch(InvalidAreaException $e){
				self::assertStringContainsString("'x'", $e->getMessage());
				self::assertStringContainsString($needle, $e->getMessage());
			}
		}
	}

	public function testYamlStorageRoundTripAndAtomicFile() : void{
		$s = YamlStorage::inFolder($this->dir);
		$a = $this->full();
		$b = (new Area("b", "w2", 0, 0, 0, 3, 3, 3))->setParent("123");
		$ok = false;
		$s->save(["123" => $a, "b" => $b], [], ["123" => $a, "b" => $b], function() use (&$ok) : void{ $ok = true; });
		self::assertTrue($ok);
		self::assertTrue(is_file($this->dir . "/areas.yml"));
		self::assertFalse(is_file($this->dir . "/areas.yml.tmp"), "no quedan temporales");

		$loaded = null;
		$s->load(function(array $l) use (&$loaded) : void{ $loaded = $l; }, function() : void{ throw new \RuntimeException("error"); }, function(string $w) : void{ throw new \RuntimeException($w); });
		self::assertCount(2, $loaded);
		$byId = [];
		foreach($loaded as $x){
			$byId[$x->getId()] = $x;
		}
		$this->same($a, $byId["123"]);
		self::assertSame("123", $byId["b"]->getParent());
	}

	public function testYamlLoadSkipsInvalidAreasWithWarning() : void{
		file_put_contents($this->dir . "/areas.yml", "version: 1\nareas:\n  bueno:\n    world: w\n    min: [0, 0, 0]\n    max: [5, 5, 5]\n  malo:\n    world: w\n    min: [0, 0]\n");
		$warnings = [];
		$loaded = null;
		YamlStorage::inFolder($this->dir)->load(function(array $l) use (&$loaded) : void{ $loaded = $l; }, function() : void{ throw new \RuntimeException("no debe"); }, function(string $w) use (&$warnings) : void{ $warnings[] = $w; });
		self::assertCount(1, $loaded);
		self::assertSame("bueno", $loaded[0]->getId());
		self::assertCount(1, $warnings);
		self::assertStringContainsString("malo", $warnings[0]);
	}

	public function testYamlLoadReportsCorruptFile() : void{
		file_put_contents($this->dir . "/areas.yml", "areas: [unclosed\n  - : :");
		$err = null;
		YamlStorage::inFolder($this->dir)->load(function() : void{ throw new \RuntimeException("no debe"); }, function(\Throwable $e) use (&$err) : void{ $err = $e; }, function() : void{});
		self::assertNotNull($err);
	}

	public function testMissingFileLoadsEmpty() : void{
		$loaded = null;
		YamlStorage::inFolder($this->dir)->load(function(array $l) use (&$loaded) : void{ $loaded = $l; }, function() : void{}, function() : void{});
		self::assertSame([], $loaded);
	}
}
