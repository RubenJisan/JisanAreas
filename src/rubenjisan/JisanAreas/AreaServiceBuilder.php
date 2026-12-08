<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas;

use Closure;
use InvalidArgumentException;
use pocketmine\plugin\Plugin;
use rubenjisan\JisanAreas\Exception\InvalidAreaException;
use rubenjisan\JisanAreas\Storage\AreaStorage;
use rubenjisan\JisanAreas\Storage\YamlStorage;

/**
 * Builder del AreaService (uno por plugin dueño). Se obtiene con AreaService::create($this).
 *
 * Regla de argumentos vacíos: null o "" no hacen nada y se conserva el valor por defecto; 0, 0.0, false y [] son
 * válidos; un valor presente pero inválido (setBatchSize(0), setSaveDebounce(-1)) lanza InvalidArgumentException.
 *
 * Importante: los permisos propios (registerPermission) deben registrarse ANTES de build(), porque con YamlStorage las
 * áreas se cargan dentro de build() y validan sus permisos contra los registrados.
 */
final class AreaServiceBuilder{

	private ?AreaStorage $storage = null;
	private bool $defaultAllow = true;
	private bool $ownerBypass = true;
	private ?Closure $bypass = null;
	private ?Closure $idResolver = null;
	private int $largeThreshold = 256;
	private int $cacheLimit = 4096;
	private ?float $saveDebounce = null;
	private int $batchSize = 50;
	private bool $failOnMissingWorld = false;
	/** @var array<string, bool> */
	private array $customPermissions = [];
	private ?Closure $onAreaCreate = null;
	private ?Closure $onAreaRemove = null;
	private ?Closure $onAreaUpdate = null;
	private ?Closure $onReady = null;
	private ?Closure $onLoadFail = null;

	public function __construct(private Plugin $plugin){
	}

	/** Almacenamiento (YamlStorage o DatabaseStorage). Por defecto: areas.yml en el dataFolder del plugin dueño. */
	public function setStorage(?AreaStorage $storage) : self{
		if($storage !== null){
			$this->storage = $storage;
		}
		return $this;
	}

	/**
	 * Valor por defecto de los permisos predefinidos cuando ningún área decide. true/ALLOW (por defecto): sin área no hay
	 * restricción. false/DENY: todo denegado salvo lo que un área permita. INHERIT no es válido aquí.
	 */
	public function setDefaultPolicy(bool|PermissionState|null $policy) : self{
		if($policy === null){
			return $this;
		}
		if($policy instanceof PermissionState){
			if($policy === PermissionState::INHERIT){
				throw new InvalidArgumentException("La política por defecto debe ser ALLOW o DENY");
			}
			$policy = $policy === PermissionState::ALLOW;
		}
		$this->defaultAllow = $policy;
		return $this;
	}

	/** ¿El propietario de un área tiene todos los permisos en ella (salvo que el área decida algo para él)? Por defecto true. */
	public function setOwnerBypass(?bool $ownerBypass) : self{
		if($ownerBypass !== null){
			$this->ownerBypass = $ownerBypass;
		}
		return $this;
	}

	/**
	 * Bypass global: si la lambda devuelve true para un jugador, can() siempre es true para él (ej: admins).
	 * Firma: fn(Player $player): bool
	 */
	public function setBypass(?Closure $bypass) : self{
		if($bypass !== null){
			$this->bypass = $bypass;
		}
		return $this;
	}

	/**
	 * Cómo obtener el identificador persistente de un jugador. Por defecto su UUID (getUniqueId()->toString()).
	 * Firma: fn(Player $player): string
	 */
	public function setPlayerIdResolver(?Closure $resolver) : self{
		if($resolver !== null){
			$this->idResolver = $resolver;
		}
		return $this;
	}

	/** Áreas que tocan más chunks que este umbral no se indexan por chunk (lista aparte). Por defecto 256. */
	public function setLargeAreaChunkThreshold(?int $chunks) : self{
		if($chunks !== null){
			if($chunks < 1){
				throw new InvalidArgumentException("El umbral de áreas grandes debe ser >= 1");
			}
			$this->largeThreshold = $chunks;
		}
		return $this;
	}

	/** Máximo de chunks cacheados (candidatas fusionadas). Por defecto 4096. */
	public function setCacheLimit(?int $entries) : self{
		if($entries !== null){
			if($entries < 1){
				throw new InvalidArgumentException("El límite de caché debe ser >= 1");
			}
			$this->cacheLimit = $entries;
		}
		return $this;
	}

	/** Segundos sin cambios antes de guardar. Por defecto 5 con YAML y 2 con base de datos. 0 = guardar en el siguiente ciclo. */
	public function setSaveDebounce(?float $seconds) : self{
		if($seconds !== null){
			if($seconds < 0){
				throw new InvalidArgumentException("El tiempo de espera de guardado no puede ser negativo");
			}
			$this->saveDebounce = $seconds;
		}
		return $this;
	}

	/** Operaciones máximas por lote de guardado con base de datos. Por defecto 50. */
	public function setBatchSize(?int $size) : self{
		if($size !== null){
			if($size < 1){
				throw new InvalidArgumentException("El tamaño de lote debe ser >= 1");
			}
			$this->batchSize = $size;
		}
		return $this;
	}

	/** true: crear un área en un mundo inexistente lanza excepción. false (defecto): solo advierte en consola. */
	public function setFailOnMissingWorld(?bool $fail) : self{
		if($fail !== null){
			$this->failOnMissingWorld = $fail;
		}
		return $this;
	}

	/**
	 * Registra un permiso propio del plugin dueño (ej: "mochilas.abrir").
	 *
	 * @param bool $default valor cuando ningún área decide
	 */
	public function registerPermission(?string $id, bool $default = true) : self{
		if($id !== null && $id !== ""){
			if(!AreaPermission::isValidId($id)){
				throw new \rubenjisan\JisanAreas\Exception\UnknownPermissionException("Id de permiso inválido '$id' (minúsculas, dígitos, _ y puntos)");
			}
			$this->customPermissions[$id] = $default;
		}
		return $this;
	}

	/** @param (Closure(Area): void)|null $hook después de crear un área */
	public function onAreaCreate(?Closure $hook) : self{
		if($hook !== null){ $this->onAreaCreate = $hook; }
		return $this;
	}

	/** @param (Closure(Area): void)|null $hook después de borrar un área */
	public function onAreaRemove(?Closure $hook) : self{
		if($hook !== null){ $this->onAreaRemove = $hook; }
		return $this;
	}

	/** @param (Closure(Area, string): void)|null $hook después de modificar un área; recibe el campo cambiado */
	public function onAreaUpdate(?Closure $hook) : self{
		if($hook !== null){ $this->onAreaUpdate = $hook; }
		return $this;
	}

	/** @param (Closure(AreaService): void)|null $hook cuando las áreas terminaron de cargar */
	public function onReady(?Closure $hook) : self{
		if($hook !== null){ $this->onReady = $hook; }
		return $this;
	}

	/** @param (Closure(\Throwable): void)|null $hook si la carga inicial de áreas falla (el guardado queda desactivado para no pisar datos) */
	public function onLoadFail(?Closure $hook) : self{
		if($hook !== null){ $this->onLoadFail = $hook; }
		return $this;
	}

	/**
	 * Crea el servicio, registra su limpieza automática y carga las áreas.
	 *
	 * @throws InvalidAreaException si el plugin dueño no está habilitado
	 */
	public function build() : AreaService{
		if(!$this->plugin->isEnabled()){
			throw new InvalidAreaException("El plugin '{$this->plugin->getName()}' debe estar habilitado para crear su AreaService (hazlo en onEnable)");
		}
		$storage = $this->storage ?? YamlStorage::inFolder($this->plugin->getDataFolder());
		$defaults = [];
		foreach(AreaPermission::all() as $perm){
			$defaults[$perm] = $this->defaultAllow;
		}
		foreach($this->customPermissions as $perm => $default){
			$defaults[$perm] = $default;
		}
		$debounce = $this->saveDebounce ?? ($storage->isAsync() ? 2.0 : 5.0);

		$service = new AreaService(
			$this->plugin, $storage, $defaults, $this->ownerBypass, $this->bypass, $this->idResolver,
			$this->largeThreshold, $this->cacheLimit, $debounce, $this->batchSize, $this->failOnMissingWorld,
			$this->onAreaCreate, $this->onAreaRemove, $this->onAreaUpdate, $this->onReady, $this->onLoadFail
		);
		$service->start();
		return $service;
	}
}
