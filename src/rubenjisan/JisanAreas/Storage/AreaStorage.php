<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas\Storage;

use Closure;
use rubenjisan\JisanAreas\Area;
use Throwable;

/**
 * Almacenamiento intercambiable (YAML o base de datos). Las áreas SIEMPRE viven en memoria: el almacenamiento solo
 * carga al iniciar y persiste cambios. Todas las llamadas se hacen desde el hilo principal.
 */
interface AreaStorage{

	/**
	 * Lo llama el AreaService antes de cargar, con el nombre del plugin dueño (p. ej. para derivar el prefijo de tablas).
	 */
	public function bind(string $pluginName) : void;

	/**
	 * Carga todas las áreas. Los errores por área se reportan con $onWarning y esa área se omite (no tumba las demás).
	 *
	 * @param Closure(list<Area>): void $onLoaded
	 * @param Closure(Throwable): void  $onError   fallo global (archivo ilegible, tabla inaccesible...)
	 * @param Closure(string): void     $onWarning
	 */
	public function load(Closure $onLoaded, Closure $onError, Closure $onWarning) : void;

	/**
	 * Persiste cambios. YAML reescribe el archivo completo con $all; la base de datos solo escribe $dirty y $removedIds.
	 *
	 * @param array<string, Area>           $dirty      áreas nuevas o modificadas (id => Area)
	 * @param list<string>                  $removedIds ids borrados
	 * @param array<string, Area>           $all        snapshot de todas las áreas
	 * @param (Closure(): void)|null        $onSuccess
	 * @param (Closure(Throwable): void)|null $onError
	 */
	public function save(array $dirty, array $removedIds, array $all, ?Closure $onSuccess = null, ?Closure $onError = null) : void;

	/** Espera de forma BLOQUEANTE a que terminen las escrituras pendientes. Solo se usa al desactivar el plugin. */
	public function flush() : void;

	/** true si load()/save() terminan después de retornar (base de datos). */
	public function isAsync() : bool;
}
