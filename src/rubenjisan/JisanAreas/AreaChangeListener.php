<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas;

/**
 * Contrato interno que usa un Area para avisar a su AreaService. No es parte de la API pública.
 *
 * @internal
 */
interface AreaChangeListener{

	/**
	 * Se llama DESPUÉS de mutar el área. $field: name, world, bounds, priority, owner, members,
	 * permissions, properties, parent.
	 */
	public function onAreaChanged(Area $area, string $field) : void;

	/** Lanza UnknownPermissionException si el permiso no está registrado. */
	public function assertPermissionRegistered(string $permission) : void;

	/** Lanza InvalidAreaException si el padre no existe o crearía un ciclo. */
	public function assertParentValid(Area $area, string $parentId) : void;
}
