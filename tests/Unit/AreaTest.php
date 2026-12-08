<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Tests;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\Exception\InvalidAreaException;
use rubenjisan\JisanAreas\Exception\InvalidPropertyException;
use rubenjisan\JisanAreas\Exception\UnknownPermissionException;
use rubenjisan\JisanAreas\PermissionState;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

final class AreaTest extends TestCase{

	public function testBoundsAreNormalizedAndInclusive() : void{
		$a = new Area("a", "w", 10, 70, 5, -3, 60, 20);
		self::assertSame([-3, 60, 5], $a->getMin());
		self::assertSame([10, 70, 20], $a->getMax());
		self::assertTrue($a->containsXYZ("w", -3, 60, 5));
		self::assertTrue($a->containsXYZ("w", 10, 70, 20));
		self::assertFalse($a->containsXYZ("w", 11, 70, 20));
		self::assertFalse($a->containsXYZ("w", 0, 71, 10));
		self::assertFalse($a->containsXYZ("otro", 0, 65, 10));
	}

	public function testIgnoreYCoversAnyHeight() : void{
		$a = new Area("a", "w", 0, 5, 0, 10, 6, 10, true);
		self::assertTrue($a->containsXYZ("w", 5, -500, 5));
		self::assertTrue($a->containsXYZ("w", 5, 100000, 5));
		self::assertSame(PHP_INT_MIN, $a->getMinY());
		self::assertSame(PHP_INT_MAX, $a->getMaxY());
		self::assertFalse($a->containsXYZ("w", 11, 0, 5));
	}

	public function testWorldWideContainsEverythingInItsWorld() : void{
		$a = new Area("a", "w", 0, 0, 0, 0, 0, 0, false, true);
		self::assertTrue($a->containsXYZ("w", 999999, -999, -888888));
		self::assertFalse($a->containsXYZ("x", 0, 0, 0));
		self::assertSame(PHP_INT_MAX, $a->getVolume());
		self::assertSame(PHP_INT_MAX, $a->getChunkCount());
	}

	public function testVolumeAndChunkCount() : void{
		$a = new Area("a", "w", 0, 0, 0, 15, 9, 15);
		self::assertSame(16 * 16 * 10, $a->getVolume());
		self::assertSame(1, $a->getChunkCount());
		$b = new Area("b", "w", -1, 0, -1, 16, 0, 16);
		self::assertSame(9, $b->getChunkCount());
	}

	public function testEmptyArgumentRuleKeepsPreviousValue() : void{
		$a = new Area("a", "w");
		$a->setName("Spawn")->setOwner("u1")->setPriority(5);
		$a->setName(null)->setName("")->setOwner(null)->setOwner("")->setPriority(null)->setPriority("");
		self::assertSame("Spawn", $a->getName());
		self::assertSame("u1", $a->getOwner());
		self::assertSame(5, $a->getPriority());
		$a->setPriority(0);
		self::assertSame(0, $a->getPriority(), "0 es un valor válido");
		$a->setProperty("k", 0)->setProperty("f", false)->setProperty("e", []);
		self::assertSame(0, $a->getProperty("k"));
		self::assertSame(false, $a->getProperty("f"));
		self::assertSame([], $a->getProperty("e"));
		$a->setProperty("n", null)->setProperty("", "x");
		self::assertFalse($a->hasProperty("n"));
	}

	public function testInvalidPriorityThrows() : void{
		$this->expectException(InvalidArgumentException::class);
		(new Area("a", "w"))->setPriority("abc");
	}

	public function testNumericStringPriorityIsAccepted() : void{
		$a = new Area("a", "w");
		self::assertSame(7, $a->setPriority("7")->getPriority());
		self::assertSame(-3, $a->setPriority("-3")->getPriority());
	}

	public function testPermissionIdFormatIsValidated() : void{
		$this->expectException(UnknownPermissionException::class);
		(new Area("a", "w"))->setPermission("Block Break", true);
	}

	public function testPermissionStates() : void{
		$a = new Area("a", "w");
		self::assertSame(PermissionState::INHERIT, $a->getPermission("block.break"));
		$a->setPermission("block.break", false);
		self::assertSame(PermissionState::DENY, $a->getPermission("block.break"));
		$a->setPermission("block.break", PermissionState::ALLOW);
		self::assertSame(PermissionState::ALLOW, $a->getPermission("block.break"));
		$a->setPermission("block.break", PermissionState::INHERIT);
		self::assertSame(PermissionState::INHERIT, $a->getPermission("block.break"));
		$a->addMember("u2", ["block.place" => true, "block.break" => PermissionState::INHERIT]);
		self::assertTrue($a->isMember("u2"));
		self::assertSame(PermissionState::ALLOW, $a->getMemberPermission("u2", "block.place"));
		self::assertSame(PermissionState::INHERIT, $a->getMemberPermission("u2", "block.break"));
		self::assertSame(PermissionState::INHERIT, $a->getMemberPermission("nadie", "block.place"));
	}

	public function testNonSerializablePropertyIsRejected() : void{
		$this->expectException(InvalidPropertyException::class);
		(new Area("a", "w"))->setProperty("x", new \stdClass());
	}

	public function testNestedArrayPropertyIsAccepted() : void{
		$a = (new Area("a", "w"))->setProperty("cfg", ["a" => [1, 2.5, true, "s"], "b" => []]);
		self::assertSame(["a" => [1, 2.5, true, "s"], "b" => []], $a->getProperty("cfg"));
	}

	public function testEmptyIdOrWorldIsRejected() : void{
		$this->expectException(InvalidAreaException::class);
		new Area("", "w");
	}

	public function testIntersects() : void{
		$a = new Area("a", "w", 0, 0, 0, 10, 10, 10);
		self::assertTrue($a->intersects(new Area("b", "w", 10, 10, 10, 20, 20, 20)));
		self::assertFalse($a->intersects(new Area("c", "w", 11, 0, 0, 20, 10, 10)));
		self::assertFalse($a->intersects(new Area("d", "x", 0, 0, 0, 10, 10, 10)));
		self::assertTrue($a->intersectsBounds("w", 5, 5, 5, -5, -5, -5));
	}

	public function testSelfParentIsRejected() : void{
		$this->expectException(InvalidAreaException::class);
		(new Area("a", "w"))->setParent("a");
	}
}
