<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas;

/**
 * Estado de un permiso dentro de un área.
 *
 * INHERIT significa "esta área no decide": la resolución continúa con el padre (si hay)
 * y luego con el área de menor prioridad.
 */
enum PermissionState : string{
	case ALLOW = "allow";
	case DENY = "deny";
	case INHERIT = "inherit";

	public static function fromBool(bool $value) : self{
		return $value ? self::ALLOW : self::DENY;
	}

	/**
	 * @return bool|null null cuando es INHERIT
	 */
	public function toBool() : ?bool{
		return match($this){
			self::ALLOW => true,
			self::DENY => false,
			self::INHERIT => null,
		};
	}
}
