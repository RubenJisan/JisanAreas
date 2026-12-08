<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Tests;

use PHPUnit\Framework\TestCase;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\Index\PermissionResolver;
use rubenjisan\JisanAreas\PermissionState;

final class PermissionResolverTest extends TestCase{

	private const P = "block.break";

	private function area(string $id, int $prio = 0) : Area{
		return (new Area($id, "w", 0, 0, 0, 10, 10, 10))->setPriority($prio);
	}

	public function testNoAreasMeansInherit() : void{
		$r = PermissionResolver::resolve([], "u", null, self::P);
		self::assertSame(PermissionState::INHERIT, $r->state);
		self::assertNull($r->area);
	}

	public function testFirstNonInheritByPriorityWins() : void{
		$hi = $this->area("hi", 9);
		$lo = $this->area("lo", 1);
		$lo->setPermission(self::P, true);
		$r = PermissionResolver::resolve([$hi, $lo], "u", null, self::P);
		self::assertSame(PermissionState::ALLOW, $r->state, "hi no define: cae a lo");
		self::assertSame("lo", $r->area?->getId());
		$hi->setPermission(self::P, false);
		$r = PermissionResolver::resolve([$hi, $lo], "u", null, self::P);
		self::assertSame(PermissionState::DENY, $r->state);
		self::assertSame("hi", $r->area?->getId());
	}

	public function testMemberThenOwnerThenGeneral() : void{
		$a = $this->area("a");
		$a->setOwner("owner")->addMember("member", [self::P => true])->addMember("denied", [self::P => false])->setPermission(self::P, false);
		self::assertSame(PermissionState::ALLOW, PermissionResolver::resolve([$a], "member", null, self::P)->state);
		self::assertSame(PermissionState::ALLOW, PermissionResolver::resolve([$a], "owner", null, self::P)->state);
		self::assertSame(PermissionState::DENY, PermissionResolver::resolve([$a], "denied", null, self::P)->state);
		self::assertSame(PermissionState::DENY, PermissionResolver::resolve([$a], "stranger", null, self::P)->state);
		self::assertSame(PermissionState::DENY, PermissionResolver::resolve([$a], "owner", null, self::P, false)->state, "sin bypass de dueño");
	}

	public function testMemberExplicitBeatsOwnerBypass() : void{
		$a = $this->area("a");
		$a->setOwner("x")->addMember("x", [self::P => false]);
		self::assertSame(PermissionState::DENY, PermissionResolver::resolve([$a], "x", null, self::P)->state);
	}

	public function testParentInheritanceBeforeNextArea() : void{
		$parent = $this->area("parent")->setPermission(self::P, false);
		$child = $this->area("child", 10)->setParent("parent");
		$other = $this->area("other", 5)->setPermission(self::P, true);
		$lookup = static fn(string $id) : ?Area => $id === "parent" ? $parent : null;
		$r = PermissionResolver::resolve([$child, $other], "u", null, self::P, true, $lookup);
		self::assertSame(PermissionState::DENY, $r->state);
		self::assertSame("parent", $r->area?->getId(), "decide el padre");
		// si el hijo define algo, manda el hijo
		$child->setPermission(self::P, true);
		$r = PermissionResolver::resolve([$child, $other], "u", null, self::P, true, $lookup);
		self::assertSame(PermissionState::ALLOW, $r->state);
		self::assertSame("child", $r->area?->getId());
		// sin lookup no hay herencia
		$child->setPermission(self::P, PermissionState::INHERIT);
		$r = PermissionResolver::resolve([$child, $other], "u", null, self::P);
		self::assertSame("other", $r->area?->getId());
	}

	public function testParentChainTerminatesEvenWithCycleInData() : void{
		$a = $this->area("a");
		$b = $this->area("b");
		$a->loadParent("b");
		$b->loadParent("a");
		$lookup = static fn(string $id) : ?Area => $id === "a" ? $a : ($id === "b" ? $b : null);
		$r = PermissionResolver::resolve([$a], "u", null, self::P, true, $lookup);
		self::assertSame(PermissionState::INHERIT, $r->state);
	}

	public function testConditionGatesExplicitRulesButNotOwnerBypass() : void{
		$night = false;
		$received = null;
		$a = $this->area("a");
		$a->setOwner("owner")->setPermission(self::P, true);
		$a->setPermissionCondition(self::P, function(?object $player, string $subject, Area $area, string $perm) use (&$night, &$received) : bool{
			$received = [$player, $subject, $area->getId(), $perm];
			return $night;
		});
		$p = new \stdClass();
		self::assertSame(PermissionState::INHERIT, PermissionResolver::resolve([$a], "u", $p, self::P)->state, "condición falsa: salta la regla");
		self::assertSame([$p, "u", "a", self::P], $received);
		self::assertSame(PermissionState::ALLOW, PermissionResolver::resolve([$a], "owner", null, self::P)->state, "el dueño no depende de la condición");
		$night = true;
		self::assertSame(PermissionState::ALLOW, PermissionResolver::resolve([$a], "u", null, self::P)->state);
	}

	public function testConditionIsNotEvaluatedWhenNothingExplicit() : void{
		$calls = 0;
		$a = $this->area("a");
		$a->setPermissionCondition(self::P, function() use (&$calls) : bool{ ++$calls; return true; });
		PermissionResolver::resolve([$a], "u", null, self::P);
		self::assertSame(0, $calls);
	}

	public function testFallsThroughToLowerAreaWhenConditionFails() : void{
		$hi = $this->area("hi", 9)->setPermission(self::P, false);
		$hi->setPermissionCondition(self::P, static fn() : bool => false);
		$lo = $this->area("lo", 1)->setPermission(self::P, true);
		$r = PermissionResolver::resolve([$hi, $lo], "u", null, self::P);
		self::assertSame("lo", $r->area?->getId());
	}
}
