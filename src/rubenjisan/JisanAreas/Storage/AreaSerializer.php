<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Storage;

use InvalidArgumentException;
use rubenjisan\JisanAreas\Area;
use rubenjisan\JisanAreas\Exception\AreaException;
use rubenjisan\JisanAreas\Exception\InvalidAreaException;
use function array_is_list;
use function is_array;
use function is_bool;
use function is_int;
use function is_string;
use function json_decode;
use function json_encode;
use const JSON_THROW_ON_ERROR;

/**
 * Convierte Area <-> arrays (YAML) y Area <-> filas (base de datos). Las condiciones (lambdas) no se persisten.
 * Sin dependencias de PocketMine.
 */
final class AreaSerializer{

	private function __construct(){
	}

	// ------------------------------------------------------------------ YAML

	/**
	 * Estructura de un área en areas.yml (el id es la clave del mapa).
	 *
	 * @return array<string, mixed>
	 */
	public static function toArray(Area $area) : array{
		$data = ["world" => $area->getWorld()];
		if($area->getName() !== null){
			$data["name"] = $area->getName();
		}
		if($area->isWorldWide()){
			$data["worldWide"] = true;
		}else{
			$data["min"] = [$area->getMinX(), $area->isIgnoreY() ? 0 : $area->getMinY(), $area->getMinZ()];
			$data["max"] = [$area->getMaxX(), $area->isIgnoreY() ? 0 : $area->getMaxY(), $area->getMaxZ()];
			if($area->isIgnoreY()){
				$data["ignoreY"] = true;
			}
		}
		$data["priority"] = $area->getPriority();
		if($area->getOwner() !== null){
			$data["owner"] = $area->getOwner();
		}
		if($area->getParent() !== null){
			$data["parent"] = $area->getParent();
		}
		$data["members"] = $area->getMembers();
		$data["permissions"] = $area->getPermissions();
		$data["properties"] = $area->getProperties();
		$data["createdAt"] = $area->getCreatedAt();
		return $data;
	}

	/**
	 * @param mixed $data lo leído del YAML para ese id
	 * @throws InvalidAreaException con el id y el campo inválido
	 */
	public static function fromArray(string $id, mixed $data) : Area{
		if(!is_array($data)){
			throw new InvalidAreaException("Área '$id': se esperaba un mapa de campos");
		}
		$world = $data["world"] ?? null;
		if(!is_string($world) || $world === ""){
			throw new InvalidAreaException("Área '$id': campo 'world' inválido o ausente");
		}
		$worldWide = ($data["worldWide"] ?? false) === true;
		$ignoreY = ($data["ignoreY"] ?? false) === true;
		$min = [0, 0, 0];
		$max = [0, 0, 0];
		if(!$worldWide){
			$min = self::triple($id, "min", $data["min"] ?? null);
			$max = self::triple($id, "max", $data["max"] ?? null);
		}
		$createdAt = $data["createdAt"] ?? null;
		try{
			$area = new Area($id, $world, $min[0], $min[1], $min[2], $max[0], $max[1], $max[2], $ignoreY, $worldWide, is_int($createdAt) ? $createdAt : null);
			self::applyCommon($area, $data["name"] ?? null, $data["priority"] ?? 0, $data["owner"] ?? null, $data["parent"] ?? null, $data["members"] ?? [], $data["permissions"] ?? [], $data["properties"] ?? []);
		}catch(AreaException|InvalidArgumentException $e){
			throw new InvalidAreaException("Área '$id': " . $e->getMessage(), 0, $e);
		}
		return $area;
	}

	// ------------------------------------------------------------------ base de datos

	/**
	 * Columnas de la tabla de áreas (sin miembros). Texto vacío = sin valor.
	 *
	 * @return array<string, int|string>
	 */
	public static function toRow(Area $area, int $now) : array{
		return [
			"id" => $area->getId(),
			"name" => $area->getName() ?? "",
			"world" => $area->getWorld(),
			"min_x" => $area->getMinX(), "min_y" => $area->getMinY(), "min_z" => $area->getMinZ(),
			"max_x" => $area->getMaxX(), "max_y" => $area->getMaxY(), "max_z" => $area->getMaxZ(),
			"ignore_y" => $area->isIgnoreY() ? 1 : 0,
			"world_wide" => $area->isWorldWide() ? 1 : 0,
			"priority" => $area->getPriority(),
			"owner" => $area->getOwner() ?? "",
			"parent" => $area->getParent() ?? "",
			"permissions" => json_encode($area->getPermissions(), JSON_THROW_ON_ERROR),
			"properties" => json_encode($area->getProperties(), JSON_THROW_ON_ERROR),
			"created_at" => $area->getCreatedAt(),
			"updated_at" => $now,
		];
	}

	/**
	 * @param array<string, mixed>                       $row     fila de la tabla de áreas
	 * @param array<string, array<string, bool>>         $members idJugador => permisos de ESTA área
	 * @throws InvalidAreaException
	 */
	public static function fromRow(array $row, array $members) : Area{
		$id = (string) ($row["id"] ?? "");
		try{
			$area = new Area(
				$id, (string) ($row["world"] ?? ""),
				(int) $row["min_x"], (int) $row["min_y"], (int) $row["min_z"],
				(int) $row["max_x"], (int) $row["max_y"], (int) $row["max_z"],
				((int) ($row["ignore_y"] ?? 0)) === 1,
				((int) ($row["world_wide"] ?? 0)) === 1,
				(int) ($row["created_at"] ?? \time())
			);
			$permissions = json_decode((string) ($row["permissions"] ?? "[]"), true, 512, JSON_THROW_ON_ERROR);
			$properties = json_decode((string) ($row["properties"] ?? "[]"), true, 512, JSON_THROW_ON_ERROR);
			self::applyCommon($area, (string) ($row["name"] ?? ""), (int) ($row["priority"] ?? 0), (string) ($row["owner"] ?? ""), (string) ($row["parent"] ?? ""), $members, $permissions ?? [], $properties ?? []);
		}catch(AreaException|InvalidArgumentException|\JsonException $e){
			throw new InvalidAreaException("Área '$id' (base de datos): " . $e->getMessage(), 0, $e);
		}
		return $area;
	}

	// ------------------------------------------------------------------ interno

	/**
	 * @return array{int, int, int}
	 */
	private static function triple(string $id, string $field, mixed $value) : array{
		if(!is_array($value) || !array_is_list($value) || \count($value) !== 3 || !is_int($value[0]) || !is_int($value[1]) || !is_int($value[2])){
			throw new InvalidAreaException("Área '$id': campo '$field' inválido (se espera [x, y, z] con enteros)");
		}
		return [$value[0], $value[1], $value[2]];
	}

	private static function applyCommon(Area $area, mixed $name, mixed $priority, mixed $owner, mixed $parent, mixed $members, mixed $permissions, mixed $properties) : void{
		if(is_string($name)){
			$area->setName($name);
		}
		if(!is_int($priority)){
			throw new InvalidAreaException("campo 'priority' debe ser entero");
		}
		$area->setPriority($priority);
		if(is_string($owner)){
			$area->setOwner($owner);
		}
		if(is_string($parent)){
			$area->loadParent($parent);
		}
		if(!is_array($members) || !is_array($permissions) || !is_array($properties)){
			throw new InvalidAreaException("'members', 'permissions' y 'properties' deben ser mapas");
		}
		foreach($members as $pid => $perms){
			if(!is_array($perms)){
				throw new InvalidAreaException("members.$pid debe ser un mapa permiso => bool");
			}
			foreach($perms as $p => $v){
				if(!is_bool($v)){
					throw new InvalidAreaException("members.$pid.$p debe ser true o false");
				}
			}
			$area->addMember((string) $pid, $perms);
		}
		foreach($permissions as $p => $v){
			if(!is_bool($v)){
				throw new InvalidAreaException("permissions.$p debe ser true o false");
			}
			$area->setPermission((string) $p, $v);
		}
		foreach($properties as $k => $v){
			$area->setProperty((string) $k, $v);
		}
	}
}
