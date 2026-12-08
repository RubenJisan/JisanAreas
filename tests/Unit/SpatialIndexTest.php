<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Tests;

use PHPUnit\Framework\TestCase;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\Index\SpatialIndex;

final class SpatialIndexTest extends TestCase{

	private function area(string $id, int $x1, int $y1, int $z1, int $x2, int $y2, int $z2, int $prio = 0, string $world = "w") : Area{
		return NullListener::seq((new Area($id, $world, $x1, $y1, $z1, $x2, $y2, $z2))->setPriority($prio));
	}

	/** @param list<Area> $list @return list<string> */
	private function ids(array $list) : array{
		return array_map(static fn(Area $a) : string => $a->getId(), $list);
	}

	public function testBasicLookupAndBoundaries() : void{
		$i = new SpatialIndex();
		$i->add($this->area("a", 0, 0, 0, 10, 10, 10));
		self::assertSame("a", $i->getAreaAt("w", 0, 0, 0)?->getId());
		self::assertSame("a", $i->getAreaAt("w", 10, 10, 10)?->getId());
		self::assertNull($i->getAreaAt("w", 11, 5, 5));
		self::assertNull($i->getAreaAt("w", 5, 11, 5));
		self::assertNull($i->getAreaAt("otro", 5, 5, 5));
		self::assertTrue($i->hasWorld("w"));
		self::assertFalse($i->hasWorld("otro"));
	}

	public function testNegativeCoordinatesAndChunkSeams() : void{
		$i = new SpatialIndex();
		$i->add($this->area("neg", -33, 0, -17, -16, 5, -1));
		foreach([[-33, -17], [-16, -1], [-17, -16], [-20, -9]] as [$x, $z]){
			self::assertSame("neg", $i->getAreaAt("w", $x, 3, $z)?->getId(), "($x,$z)");
		}
		self::assertNull($i->getAreaAt("w", 0, 3, 0));
		self::assertNull($i->getAreaAt("w", -34, 3, -5));
	}

	public function testPriorityThenVolumeThenInsertionOrder() : void{
		$i = new SpatialIndex();
		$big = $this->area("big", 0, 0, 0, 15, 15, 15, 0);
		$small = $this->area("small", 0, 0, 0, 3, 3, 3, 0);
		$high = $this->area("high", 0, 0, 0, 15, 15, 15, 9);
		$twinA = $this->area("twinA", 0, 0, 0, 3, 3, 3, 0);
		foreach([$big, $small, $high, $twinA] as $a){
			$i->add($a);
		}
		self::assertSame(["high", "small", "twinA", "big"], $this->ids($i->getAreasAt("w", 1, 1, 1)));
		self::assertSame("high", $i->getAreaAt("w", 1, 1, 1)?->getId());
		self::assertSame(["high", "big"], $this->ids($i->getAreasAt("w", 10, 10, 10)));
	}

	public function testLargeAreasAreNotIndexedPerChunk() : void{
		$i = new SpatialIndex(4, 16);
		$huge = $this->area("huge", 0, 0, 0, 16 * 50, 10, 16 * 50);
		$small = $this->area("small", 0, 0, 0, 5, 5, 5, 1);
		$i->add($huge);
		$i->add($small);
		self::assertSame(1, $i->getStats()["largeAreas"]);
		self::assertSame(1, $i->getStats()["chunkEntries"], "solo la pequeña ocupa un chunk");
		self::assertSame(["small", "huge"], $this->ids($i->getAreasAt("w", 2, 2, 2)));
		self::assertSame(["huge"], $this->ids($i->getAreasAt("w", 400, 2, 400)));
	}

	public function testWorldWideAreaAndWorldIsolation() : void{
		$i = new SpatialIndex();
		$i->add(NullListener::seq(new Area("all", "w", 0, 0, 0, 0, 0, 0, false, true)));
		$i->add($this->area("x", 0, 0, 0, 5, 5, 5, 0, "x"));
		self::assertSame("all", $i->getAreaAt("w", 123456, -40, -98765)?->getId());
		self::assertSame("x", $i->getAreaAt("x", 1, 1, 1)?->getId());
		self::assertNull($i->getAreaAt("x", 100, 1, 1));
	}

	public function testUpdateReindexesOnlyThatArea() : void{
		$i = new SpatialIndex();
		$a = $this->area("a", 0, 0, 0, 10, 10, 10);
		$b = $this->area("b", 100, 0, 100, 110, 10, 110);
		$i->add($a);
		$i->add($b);
		$a->setBounds(200, 0, 200, 210, 10, 210);
		$i->update($a);
		self::assertNull($i->getAreaAt("w", 5, 5, 5));
		self::assertSame("a", $i->getAreaAt("w", 205, 5, 205)?->getId());
		self::assertSame("b", $i->getAreaAt("w", 105, 5, 105)?->getId());
		$a->setPriority(50);
		$i->update($a);
		self::assertSame("a", $i->getAreaAt("w", 205, 5, 205)?->getId());
	}

	public function testPriorityChangeReordersCandidates() : void{
		$i = new SpatialIndex();
		$a = $this->area("a", 0, 0, 0, 10, 10, 10, 1);
		$b = $this->area("b", 0, 0, 0, 10, 10, 10, 2);
		$i->add($a);
		$i->add($b);
		self::assertSame("b", $i->getAreaAt("w", 1, 1, 1)?->getId());
		$a->setPriority(3);
		$i->update($a);
		self::assertSame("a", $i->getAreaAt("w", 1, 1, 1)?->getId());
	}

	public function testRemove() : void{
		$i = new SpatialIndex(4, 16);
		$a = $this->area("a", 0, 0, 0, 40, 10, 40);
		$b = $this->area("huge", 0, 0, 0, 16 * 50, 10, 16 * 50);
		$i->add($a);
		$i->add($b);
		$i->remove($b);
		self::assertSame(["a"], $this->ids($i->getAreasAt("w", 5, 5, 5)));
		$i->remove($a);
		self::assertFalse($i->hasWorld("w"));
		self::assertSame(0, $i->getStats()["indexedAreas"]);
		$i->remove($a); // idempotente
	}

	public function testCacheStaysBoundedAndIsInvalidated() : void{
		$i = new SpatialIndex(4, 3);
		$i->add($this->area("huge", 0, 0, 0, 16 * 50, 10, 16 * 50, 0));
		for($c = 0; $c < 10; ++$c){
			$i->add($this->area("s$c", $c * 16, 0, 0, $c * 16 + 3, 5, 3, 1));
		}
		for($c = 0; $c < 10; ++$c){
			self::assertSame("s$c", $i->getAreaAt("w", $c * 16 + 1, 1, 1)?->getId());
		}
		self::assertTrue($i->getStats()["cacheEntries"] <= 3, "caché acotada: " . $i->getStats()["cacheEntries"]);
		// invalidar: cambiar una pequeña actualiza lo que devuelve el chunk
		$s9 = $this->area("extra", 9 * 16, 0, 0, 9 * 16 + 3, 5, 3, 99);
		$i->add($s9);
		self::assertSame("extra", $i->getAreaAt("w", 9 * 16 + 1, 1, 1)?->getId());
		$i->remove($s9);
		self::assertSame("s9", $i->getAreaAt("w", 9 * 16 + 1, 1, 1)?->getId());
	}

	public function testBulkLoadMatchesIncrementalAndBruteForce() : void{
		mt_srand(1234);
		$areas = [];
		for($n = 0; $n < 150; ++$n){
			$x = mt_rand(-300, 300);
			$z = mt_rand(-300, 300);
			$w = mt_rand(1, 10) === 1 ? mt_rand(100, 900) : mt_rand(1, 40);
			$areas[] = $this->area("a$n", $x, mt_rand(0, 50), $z, $x + $w, mt_rand(51, 120), $z + mt_rand(1, $w), mt_rand(0, 4));
		}
		$inc = new SpatialIndex(16, 64);
		foreach($areas as $a){
			$inc->add($a);
		}
		$bulk = new SpatialIndex(16, 64);
		$bulk->beginBulk();
		foreach($areas as $a){
			$bulk->add($a);
		}
		$bulk->endBulk();

		for($q = 0; $q < 3000; ++$q){
			$x = mt_rand(-350, 700);
			$y = mt_rand(-10, 130);
			$z = mt_rand(-350, 700);
			$expected = array_values(array_filter($areas, static fn(Area $a) : bool => $a->containsXYZ("w", $x, $y, $z)));
			usort($expected, SpatialIndex::compare(...));
			$e = $this->ids($expected);
			self::assertSame($e, $this->ids($inc->getAreasAt("w", $x, $y, $z)), "incremental ($x,$y,$z)");
			self::assertSame($e, $this->ids($bulk->getAreasAt("w", $x, $y, $z)), "bulk ($x,$y,$z)");
			self::assertSame($e[0] ?? null, $inc->getAreaAt("w", $x, $y, $z)?->getId());
		}
	}

	public function testAddingTwiceThrows() : void{
		$i = new SpatialIndex();
		$a = $this->area("a", 0, 0, 0, 1, 1, 1);
		$i->add($a);
		$this->expectException(\LogicException::class);
		$i->add($a);
	}
}
