<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Tests;

use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\AreaChangeListener;

/** Listener vacío para asignar orden de inserción (seq) a áreas en tests del índice. */
final class NullListener implements AreaChangeListener{

	private static ?self $i = null;
	private static int $seq = 0;

	public static function seq(Area $a) : Area{
		$a->attach(self::$i ??= new self(), ++self::$seq);
		return $a;
	}

	public function onAreaChanged(Area $area, string $field) : void{}

	public function assertPermissionRegistered(string $permission) : void{}

	public function assertParentValid(Area $area, string $parentId) : void{}
}
