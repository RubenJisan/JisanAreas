<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Index;

use Closure;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\PermissionState;
use rubenjisan\JisanAreas\Resolution;

/**
 * Resolución de permisos por prioridad (regla única, ver README sec. "Resolución").
 * Desacoplada de PocketMine: se puede probar sin servidor.
 *
 * Para cada área candidata (ordenadas por prioridad descendente), el PRIMER estado que no sea INHERIT gana:
 *   1. entrada explícita del miembro para ese permiso
 *   2. propietario => ALLOW (si $ownerBypass)
 *   3. permiso general del área
 * Si el área devuelve INHERIT y tiene padre, se repite 1-3 con el padre (y el padre del padre) antes de pasar
 * al área siguiente. Las condiciones (lambdas) solo gobiernan los pasos 1 y 3.
 *
 * Si ninguna decide, devuelve INHERIT con área null (el servicio aplica el valor por defecto).
 */
final class PermissionResolver{

	/** Profundidad máxima de la cadena padre -> padre (protección extra; el servicio ya evita ciclos). */
	private const MAX_PARENT_DEPTH = 32;

	private function __construct(){
	}

	/**
	 * @param list<Area>                 $areas        áreas que contienen la posición, ordenadas por prioridad desc.
	 * @param object|null                $player       el Player de PocketMine si se conoce (se pasa a las condiciones).
	 * @param (Closure(string): ?Area)|null $parentLookup resuelve un id de área padre.
	 */
	public static function resolve(array $areas, string $subjectId, ?object $player, string $permission, bool $ownerBypass = true, ?Closure $parentLookup = null) : Resolution{
		foreach($areas as $area){
			$current = $area;
			$depth = 0;
			while($current !== null){
				$state = self::decide($current, $subjectId, $player, $permission, $ownerBypass);
				if($state !== PermissionState::INHERIT){
					return new Resolution($state, $current);
				}
				$parentId = $current->getParent();
				if($parentId === null || $parentLookup === null || ++$depth > self::MAX_PARENT_DEPTH){
					break;
				}
				$current = $parentLookup($parentId);
			}
		}
		return new Resolution(PermissionState::INHERIT, null);
	}

	private static function decide(Area $area, string $subjectId, ?object $player, string $permission, bool $ownerBypass) : PermissionState{
		$member = $area->getMemberPermission($subjectId, $permission);
		$general = $area->getPermission($permission);

		// La condición solo se evalúa si hay algo explícito que gobernar.
		$explicitOk = true;
		if(($member !== PermissionState::INHERIT || $general !== PermissionState::INHERIT) && ($cond = $area->getPermissionCondition($permission)) !== null){
			$explicitOk = (bool) $cond($player, $subjectId, $area, $permission);
		}

		if($explicitOk && $member !== PermissionState::INHERIT){
			return $member;
		}
		if($ownerBypass && $area->isOwner($subjectId)){
			return PermissionState::ALLOW;
		}
		if($explicitOk){
			return $general;
		}
		return PermissionState::INHERIT;
	}
}
