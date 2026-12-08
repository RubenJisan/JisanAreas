<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Exception;

use rubenjisan\JisanAreas\Area;
use function array_map;
use function implode;

/**
 * Se lanza (o se entrega a $onFail) cuando se pidió denyOverlap y el área nueva se solapa con otras ya registradas.
 */
class AreaOverlapException extends AreaException{

	/**
	 * @param list<Area> $conflicts áreas existentes con las que se solapa
	 */
	public function __construct(private string $areaId, private array $conflicts){
		$ids = implode(", ", array_map(static fn(Area $a) : string => "'" . $a->getId() . "'", $conflicts));
		parent::__construct("No se pudo crear el área '$areaId' porque está dentro de otra área (se solapa con: $ids).");
	}

	public function getAreaId() : string{ return $this->areaId; }

	/** @return list<Area> */
	public function getConflicts() : array{ return $this->conflicts; }
}
