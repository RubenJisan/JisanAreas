<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas;

/**
 * Permisos predefinidos. Todos vienen registrados en cada AreaService con valor por defecto ALLOW
 * ("sin área, sin restricción"). Para permisos propios usa AreaService::registerPermission().
 *
 * Formato válido de un id de permiso: minúsculas, dígitos y guion bajo separados por puntos
 * (ej: "block.break", "mi_plugin.usar_portal").
 */
final class AreaPermission{

	public const BLOCK_BREAK = "block.break";
	public const BLOCK_PLACE = "block.place";
	public const BLOCK_INTERACT = "block.interact";
	public const CONTAINER_OPEN = "container.open";
	public const ENTITY_INTERACT = "entity.interact";
	/** PvP: jugador ataca a jugador. */
	public const ATTACK_PLAYER = "attack.player";
	/** Jugador ataca a una entidad que no es jugador. */
	public const ATTACK_ENTITY = "attack.entity";
	public const DAMAGE_RECEIVE = "damage.receive";
	public const ITEM_DROP = "item.drop";
	public const ITEM_PICKUP = "item.pickup";
	/**
	 * Sin evento asociado (no hay seguimiento de movimiento): es un permiso para que el plugin dueño
	 * lo consulte con can() desde su propia lógica.
	 */
	public const AREA_ENTER = "area.enter";

	/** Formato válido de cualquier id de permiso. */
	public const FORMAT = '/^[a-z0-9_]+(\.[a-z0-9_]+)*$/';

	private function __construct(){
	}

	/**
	 * @return list<string>
	 */
	public static function all() : array{
		return [
			self::BLOCK_BREAK, self::BLOCK_PLACE, self::BLOCK_INTERACT, self::CONTAINER_OPEN,
			self::ENTITY_INTERACT, self::ATTACK_PLAYER, self::ATTACK_ENTITY, self::DAMAGE_RECEIVE,
			self::ITEM_DROP, self::ITEM_PICKUP, self::AREA_ENTER,
		];
	}

	public static function isValidId(string $id) : bool{
		return preg_match(self::FORMAT, $id) === 1;
	}
}
