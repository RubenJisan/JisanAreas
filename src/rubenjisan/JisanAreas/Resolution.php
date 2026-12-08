<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas;

/**
 * Resultado de resolver un permiso: el estado final y el área que lo decidió (null si decidió el valor por defecto
 * del servicio, o el bypass). Si decidió por herencia de un padre, $area es el padre.
 */
final class Resolution{

	public function __construct(
		public readonly PermissionState $state,
		public readonly ?Area $area
	){
	}

	public function isAllowed() : bool{
		return $this->state === PermissionState::ALLOW;
	}
}
