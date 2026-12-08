<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas;

use Closure;
use InvalidArgumentException;
use pocketmine\entity\Location;
use pocketmine\event\EventPriority;
use pocketmine\event\block\BlockBreakEvent;
use pocketmine\event\player\PlayerQuitEvent;
use pocketmine\event\plugin\PluginDisableEvent;
use pocketmine\player\Player;
use pocketmine\plugin\Plugin;
use pocketmine\scheduler\ClosureTask;
use pocketmine\Server;
use pocketmine\world\Position;
use rubenjisan\JisanAreas\Exception\AreaException;
use rubenjisan\JisanAreas\Exception\AreaOverlapException;
use rubenjisan\JisanAreas\Exception\DuplicateAreaException;
use rubenjisan\JisanAreas\Exception\InvalidAreaException;
use rubenjisan\JisanAreas\Exception\UnknownPermissionException;
use rubenjisan\JisanAreas\Index\PermissionResolver;
use rubenjisan\JisanAreas\Index\SpatialIndex;
use rubenjisan\JisanAreas\Protection\ProtectionListener;
use rubenjisan\JisanAreas\Storage\AreaStorage;
use Throwable;
use function array_keys;
use function array_values;
use function count;
use function floor;
use function microtime;
use function serialize;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * Servicio de áreas de UN plugin dueño. Cada plugin crea el suyo (AreaService::create($this)->...->build()) con su propio
 * almacenamiento, permisos registrados y hooks: dos plugins nunca se mezclan.
 *
 * Las áreas viven en memoria; el almacenamiento solo carga al inicio y guarda cambios (por lotes, sin bloquear).
 * Todo se usa desde el hilo principal.
 */
final class AreaService implements AreaChangeListener{

	private SpatialIndex $index;
	/** @var array<string, Area> */
	private array $areas = [];
	private int $seqCounter = 0;

	/** @var array<string, bool> permiso => valor por defecto (true = permitido) */
	private array $permDefaults = [];

	/** @var array<string, Area> */
	private array $dirty = [];
	/** @var array<string, true> */
	private array $removed = [];
	private float $lastChange = 0.0;
	private ?float $firstDirty = null;
	private int $inFlight = 0;

	/** @var array<string, array<string, array<string, Area>>> clave => valor serializado => id => Area */
	private array $propIndex = [];
	/** @var array<string, array<string, string>> idArea => [clave => valor serializado] */
	private array $propSnapshot = [];

	private bool $ready = false;
	/** Si la carga falló no se guarda nada (para no sobrescribir datos que no se pudieron leer). */
	private bool $loadFailed = false;
	private bool $closed = false;
	/** @var list<Closure> */
	private array $readyWaiters = [];

	/** @var array<string, CreationMode> uuid => sesión */
	private array $creationSessions = [];
	private bool $creationListenerRegistered = false;
	private ?ProtectionListener $protection = null;
	private Closure $parentLookup;

	/**
	 * @internal Usa AreaService::create($plugin)->...->build().
	 *
	 * @param array<string, bool>        $permDefaults
	 * @param (Closure(Player): bool)|null $bypass
	 * @param (Closure(Player): string)|null $idResolver
	 */
	public function __construct(
		private Plugin $plugin,
		private AreaStorage $storage,
		array $permDefaults,
		private bool $ownerBypass,
		private ?Closure $bypass,
		private ?Closure $idResolver,
		int $largeThreshold,
		int $cacheLimit,
		private float $saveDebounce,
		private int $batchSize,
		private bool $failOnMissingWorld,
		private ?Closure $onAreaCreate,
		private ?Closure $onAreaRemove,
		private ?Closure $onAreaUpdate,
		?Closure $onReady,
		private ?Closure $onLoadFail = null
	){
		$this->index = new SpatialIndex($largeThreshold, $cacheLimit);
		$this->permDefaults = $permDefaults;
		$this->parentLookup = fn(string $id) : ?Area => $this->areas[$id] ?? null;
		if($onReady !== null){
			$this->readyWaiters[] = $onReady;
		}
	}

	public static function create(Plugin $plugin) : AreaServiceBuilder{
		return new AreaServiceBuilder($plugin);
	}

	// ------------------------------------------------------------------ ciclo de vida

	/** @internal Lo llama el builder: registra limpieza, tarea de guardado y carga las áreas. */
	public function start() : void{
		$server = Server::getInstance();
		$server->getPluginManager()->registerEvent(PluginDisableEvent::class, function(PluginDisableEvent $e) : void{
			if($e->getPlugin() === $this->plugin){
				$this->shutdown();
			}
		}, EventPriority::NORMAL, $this->plugin);

		$this->plugin->getScheduler()->scheduleRepeatingTask(new ClosureTask(function() : void{
			$this->tick();
		}), 20);

		$this->storage->bind($this->plugin->getName());
		$this->beginLoad($this->onLoadFail);
	}

	/**
	 * @param (Closure(Throwable): void)|null $onFail
	 */
	private function beginLoad(?Closure $onFail) : void{
		$this->storage->load(
			function(array $areas) : void{ $this->applyLoaded($areas); },
			function(Throwable $e) use ($onFail) : void{
				$this->plugin->getLogger()->error("JisanAreas: no se pudieron cargar las áreas: " . $e->getMessage() . " (el guardado queda desactivado hasta recargar con éxito)");
				$this->loadFailed = true;
				$this->readyWaiters = [];
				$this->markReady();
				$this->safeCall($onFail, $e);
			},
			function(string $warning) : void{ $this->plugin->getLogger()->warning("JisanAreas: $warning"); }
		);
	}

	public function isReady() : bool{ return $this->ready; }

	/** Ejecuta la lambda cuando las áreas terminaron de cargar (inmediatamente si ya cargaron). */
	public function onReady(Closure $callback) : void{
		if($this->ready){
			$callback($this);
			return;
		}
		$this->readyWaiters[] = $callback;
	}

	public function getPlugin() : Plugin{ return $this->plugin; }

	public function getStorage() : AreaStorage{ return $this->storage; }

	/**
	 * Guarda lo pendiente y libera todo (áreas, índice, sesiones, hooks). Se llama solo al desactivar el plugin dueño.
	 * No cierra el DataConnector: eso lo hace el plugin dueño.
	 */
	public function shutdown() : void{
		if($this->closed){
			return;
		}
		try{
			$this->flush();
		}catch(Throwable $e){
			$this->plugin->getLogger()->error("JisanAreas: error guardando al apagar: " . $e->getMessage());
		}
		$this->closed = true;
		$this->creationSessions = [];
		foreach($this->areas as $area){
			$area->detach();
		}
		$this->areas = [];
		$this->index->clear();
		$this->propIndex = [];
		$this->propSnapshot = [];
		$this->dirty = [];
		$this->removed = [];
		$this->protection = null;
		$this->onAreaCreate = $this->onAreaRemove = $this->onAreaUpdate = null;
		$this->readyWaiters = [];
	}

	/**
	 * Descarta lo que hay en memoria y vuelve a cargar desde el almacenamiento. Guarda lo pendiente antes.
	 * Con base de datos la carga es asíncrona: usa las lambdas para saber cuándo terminó.
	 *
	 * @param (Closure(AreaService): void)|null $onSuccess al terminar de cargar
	 * @param (Closure(Throwable): void)|null   $onFail    si la carga falla (el servicio queda vacío y sin guardado hasta recargar bien)
	 */
	public function reload(?Closure $onSuccess = null, ?Closure $onFail = null) : void{
		$this->flush();
		foreach($this->areas as $area){
			$area->detach();
		}
		$this->areas = [];
		$this->index->clear();
		$this->propIndex = [];
		$this->propSnapshot = [];
		$this->ready = false;
		$this->loadFailed = false;
		if($onSuccess !== null){
			$this->readyWaiters[] = $onSuccess;
		}
		$this->beginLoad($onFail ?? $this->onLoadFail);
	}

	/**
	 * @param list<Area> $loaded
	 */
	private function applyLoaded(array $loaded) : void{
		if($this->closed){
			return;
		}
		$this->index->beginBulk();
		try{
			foreach($loaded as $area){
				$id = $area->getId();
				if(isset($this->areas[$id]) || isset($this->removed[$id])){
					continue; // lo hecho en memoria durante la carga manda sobre lo cargado
				}
				try{
					$this->assertPermissionsRegisteredIn($area);
				}catch(UnknownPermissionException $e){
					$this->plugin->getLogger()->warning("JisanAreas: área '$id' omitida: " . $e->getMessage());
					continue;
				}
				$this->insertArea($area);
			}
		}finally{
			$this->index->endBulk();
		}
		$this->repairParents();
		$this->markReady();
	}

	private function markReady() : void{
		$this->ready = true;
		$waiters = $this->readyWaiters;
		$this->readyWaiters = [];
		foreach($waiters as $w){
			$this->safeCall($w, $this);
		}
	}

	/** Padres inexistentes o ciclos en datos cargados: se corta el vínculo y se avisa. */
	private function repairParents() : void{
		foreach($this->areas as $area){
			$parent = $area->getParent();
			if($parent === null){
				continue;
			}
			$problem = null;
			if(!isset($this->areas[$parent])){
				$problem = "el padre '$parent' no existe";
			}else{
				$seen = [$area->getId() => true];
				for($cur = $this->areas[$parent] ?? null; $cur !== null; $cur = ($cur->getParent() !== null ? ($this->areas[$cur->getParent()] ?? null) : null)){
					if(isset($seen[$cur->getId()])){
						$problem = "la cadena de padres forma un ciclo";
						break;
					}
					$seen[$cur->getId()] = true;
				}
			}
			if($problem !== null){
				$this->plugin->getLogger()->warning("JisanAreas: área '{$area->getId()}': $problem; se quitó el padre.");
				$area->forgetParent();
				$this->markDirty($area);
			}
		}
	}

	// ------------------------------------------------------------------ permisos

	/**
	 * Registra un permiso propio del plugin dueño (o cambia el valor por defecto de uno existente).
	 *
	 * @param bool $default valor cuando ningún área decide (true = permitido)
	 */
	public function registerPermission(string $id, bool $default = true) : void{
		if(!AreaPermission::isValidId($id)){
			throw new UnknownPermissionException("Id de permiso inválido '$id' (minúsculas, dígitos, _ y puntos)");
		}
		$this->permDefaults[$id] = $default;
	}

	public function isPermissionRegistered(string $id) : bool{ return isset($this->permDefaults[$id]); }

	public function getPermissionDefault(string $id) : bool{
		return $this->permDefaults[$id] ?? throw new UnknownPermissionException("Permiso no registrado '$id'");
	}

	/** @return array<string, bool> */
	public function getRegisteredPermissions() : array{ return $this->permDefaults; }

	public function assertPermissionRegistered(string $permission) : void{
		if(!isset($this->permDefaults[$permission])){
			throw new UnknownPermissionException("Permiso no registrado '$permission'. Regístralo con registerPermission() antes de usarlo.");
		}
	}

	// ------------------------------------------------------------------ CRUD

	/** Builder de áreas (equivale a Area::builder()); termina con ->register($servicio). */
	public function createArea() : AreaBuilder{
		return new AreaBuilder();
	}

	/**
	 * Agrega un área. Valida id único, permisos registrados, padre existente y (según configuración) que el mundo exista.
	 *
	 * Con $denyOverlap = true la crea solo si NO se solapa con ninguna área ya registrada (ni siquiera parcialmente; las
	 * áreas de mundo completo se ignoran como "fondo"). La comprobación ocurre en memoria ANTES de marcar el área para
	 * guardar, así que lo rechazado nunca llega al YAML ni a la base de datos. Pensado para reclamos (facciones, parcelas).
	 * Si el servicio aún está cargando (base de datos asíncrona) no puede comprobar solapes y rechaza la creación.
	 *
	 * Fallos (duplicado, permiso desconocido, solape...):
	 *  - sin $onFail: lanza la excepción (AreaOverlapException::getConflicts() da las áreas en conflicto);
	 *  - con $onFail: NO lanza; llama $onFail(AreaException $motivo, Area $area) y devuelve false.
	 * Éxito: llama $onSuccess(Area $area) y devuelve true. Excepciones dentro de las lambdas se capturan y se loguean.
	 *
	 * @param bool|null                                          $denyOverlap null = false
	 * @param (Closure(Area): void)|null                         $onSuccess
	 * @param (Closure(AreaException, Area): void)|null          $onFail
	 * @throws AreaException si falla y no hay $onFail
	 */
	public function addArea(Area $area, ?bool $denyOverlap = null, ?Closure $onSuccess = null, ?Closure $onFail = null) : bool{
		try{
			$this->validateNew($area, []);
			if($denyOverlap === true){
				$this->assertNoOverlap($area);
			}
		}catch(AreaException $e){
			if($onFail === null){
				throw $e;
			}
			$this->safeCall($onFail, $e, $area);
			return false;
		}
		$this->insertArea($area);
		$this->markDirty($area);
		$this->safeCall($this->onAreaCreate, $area);
		$this->safeCall($onSuccess, $area);
		return true;
	}

	/**
	 * @throws AreaOverlapException
	 * @throws InvalidAreaException si el servicio aún no terminó de cargar
	 */
	private function assertNoOverlap(Area $area) : void{
		if(!$this->ready){
			throw new InvalidAreaException("No se puede comprobar el solape del área '{$area->getId()}': el servicio aún está cargando las áreas");
		}
		$conflicts = [];
		foreach($this->getAreasIntersecting($area) as $other){
			if(!$other->isWorldWide()){
				$conflicts[] = $other;
			}
		}
		if($conflicts !== []){
			throw new AreaOverlapException($area->getId(), $conflicts);
		}
	}

	/**
	 * Agrega muchas áreas en lote (una sola invalidación de cachés) y de forma ATÓMICA: se valida TODO antes de agregar;
	 * si alguna es inválida no se agrega ninguna. Con $denyOverlap = true también se rechaza que se solapen con áreas
	 * existentes o entre ellas.
	 *
	 * Sin $onFail lanza la excepción; con $onFail llama $onFail(AreaException $motivo, ?Area $culpable) y devuelve false.
	 * Con éxito llama $onSuccess(list<Area> $agregadas) y devuelve true.
	 *
	 * @param iterable<Area>                                $areas
	 * @param (Closure(list<Area>): void)|null              $onSuccess
	 * @param (Closure(AreaException, ?Area): void)|null    $onFail
	 * @throws AreaException si falla y no hay $onFail
	 */
	public function addAreas(iterable $areas, ?bool $denyOverlap = null, ?Closure $onSuccess = null, ?Closure $onFail = null) : bool{
		$batch = [];
		$current = null;
		try{
			foreach($areas as $area){
				$current = $area;
				$this->validateNew($area, $batch);
				if($denyOverlap === true){
					$this->assertNoOverlap($area);
					foreach($batch as $other){
						if(!$other->isWorldWide() && $area->intersects($other)){
							throw new AreaOverlapException($area->getId(), [$other]);
						}
					}
				}
				$batch[$area->getId()] = $area;
			}
		}catch(AreaException $e){
			if($onFail === null){
				throw $e;
			}
			$this->safeCall($onFail, $e, $current);
			return false;
		}
		$this->index->beginBulk();
		try{
			foreach($batch as $area){
				$this->insertArea($area);
				$this->markDirty($area);
			}
		}finally{
			$this->index->endBulk();
		}
		foreach($batch as $area){
			$this->safeCall($this->onAreaCreate, $area);
		}
		$this->safeCall($onSuccess, array_values($batch));
		return true;
	}

	/**
	 * Borra un área. Devuelve false si no existe (no lanza). El borrado en memoria es inmediato; la persistencia se
	 * hace en el siguiente guardado (usa saveAsync() si necesitas saber cuándo terminó).
	 *
	 * @param (Closure(Area): void)|null                $onSuccess recibe el área borrada
	 * @param (Closure(AreaException, ?Area): void)|null $onFail    si no existe (recibe el Area si se pasó una)
	 */
	public function removeArea(string|Area $area, ?Closure $onSuccess = null, ?Closure $onFail = null) : bool{
		$id = $area instanceof Area ? $area->getId() : $area;
		$existing = $this->areas[$id] ?? null;
		if($existing === null || ($area instanceof Area && $existing !== $area)){
			$this->safeCall($onFail, new InvalidAreaException("No existe un área registrada con id '$id'"), $area instanceof Area ? $area : null);
			return false;
		}
		$this->index->remove($existing);
		$this->unindexProperties($existing);
		unset($this->areas[$id], $this->dirty[$id]);
		$this->removed[$id] = true;
		$this->touch();
		$existing->detach();
		foreach($this->areas as $child){
			if($child->getParent() === $id){
				$child->forgetParent();
				$this->markDirty($child);
				$this->safeCall($this->onAreaUpdate, $child, "parent");
			}
		}
		$this->safeCall($this->onAreaRemove, $existing);
		$this->safeCall($onSuccess, $existing);
		return true;
	}

	public function getArea(string $id) : ?Area{ return $this->areas[$id] ?? null; }

	public function hasArea(string $id) : bool{ return isset($this->areas[$id]); }

	/** @return array<string, Area> */
	public function getAllAreas() : array{ return $this->areas; }

	public function count() : int{ return count($this->areas); }

	/** @return list<Area> los hijos directos de un área */
	public function getChildren(string $parentId) : array{
		$out = [];
		foreach($this->areas as $a){
			if($a->getParent() === $parentId){
				$out[] = $a;
			}
		}
		return $out;
	}

	/**
	 * @param array<string, Area> $pending áreas del mismo lote aún no agregadas
	 */
	private function validateNew(Area $area, array $pending) : void{
		$id = $area->getId();
		if(isset($this->areas[$id]) || isset($pending[$id])){
			throw new DuplicateAreaException("Ya existe un área con id '$id'");
		}
		if($area->getSeq() !== 0 || $this->isAttached($area)){
			throw new InvalidAreaException("El área '$id' ya pertenece a un servicio");
		}
		$this->assertPermissionsRegisteredIn($area);
		$parent = $area->getParent();
		if($parent !== null && !isset($this->areas[$parent]) && !isset($pending[$parent])){
			throw new InvalidAreaException("El padre '$parent' del área '$id' no existe");
		}
		if($this->failOnMissingWorld && !$this->worldExists($area->getWorld())){
			throw new InvalidAreaException("El mundo '{$area->getWorld()}' del área '$id' no existe");
		}
		if(!$this->failOnMissingWorld && !$this->worldExists($area->getWorld())){
			$this->plugin->getLogger()->warning("JisanAreas: el mundo '{$area->getWorld()}' del área '$id' no existe (por ahora).");
		}
	}

	private function isAttached(Area $area) : bool{
		return $area->getSeq() !== 0;
	}

	private function worldExists(string $world) : bool{
		$wm = Server::getInstance()->getWorldManager();
		return $wm->isWorldLoaded($world) || $wm->isWorldGenerated($world);
	}

	private function assertPermissionsRegisteredIn(Area $area) : void{
		foreach($area->getPermissions() as $perm => $_){
			$this->assertPermissionRegistered((string) $perm);
		}
		foreach($area->getMembers() as $perms){
			foreach($perms as $perm => $_){
				$this->assertPermissionRegistered((string) $perm);
			}
		}
		foreach($area->getConditionPermissions() as $perm){
			$this->assertPermissionRegistered($perm);
		}
	}

	private function insertArea(Area $area) : void{
		$area->attach($this, ++$this->seqCounter);
		$this->areas[$area->getId()] = $area;
		$this->index->add($area);
		$this->indexProperties($area);
	}

	// ------------------------------------------------------------------ AreaChangeListener (interno)

	public function onAreaChanged(Area $area, string $field) : void{
		if(($this->areas[$area->getId()] ?? null) !== $area){
			return;
		}
		switch($field){
			case "bounds":
			case "world":
			case "priority":
				$this->index->update($area);
				break;
			case "properties":
				$this->unindexProperties($area);
				$this->indexProperties($area);
				break;
		}
		$this->markDirty($area);
		$this->safeCall($this->onAreaUpdate, $area, $field);
	}

	public function assertParentValid(Area $area, string $parentId) : void{
		if(!isset($this->areas[$parentId])){
			throw new InvalidAreaException("El padre '$parentId' no existe");
		}
		$seen = [$area->getId() => true];
		for($cur = $this->areas[$parentId]; $cur !== null; $cur = $cur->getParent() !== null ? ($this->areas[$cur->getParent()] ?? null) : null){
			if(isset($seen[$cur->getId()])){
				throw new InvalidAreaException("Asignar '$parentId' como padre de '{$area->getId()}' crearía un ciclo");
			}
			$seen[$cur->getId()] = true;
		}
	}

	// ------------------------------------------------------------------ consultas espaciales

	/** ¿Hay alguna área en ese mundo? (descarte rápido) */
	public function hasAreasIn(string $world) : bool{
		return $this->index->hasWorld($world);
	}

	/** El área de mayor prioridad que contiene la posición (o al jugador), o null. */
	public function getAreaAt(Player|Position $target) : ?Area{
		$p = $target instanceof Player ? $target->getPosition() : $target;
		return $this->index->getAreaAt($p->getWorld()->getFolderName(), $p->getFloorX(), $p->getFloorY(), $p->getFloorZ());
	}

	public function getAreaAtXYZ(string $world, int $x, int $y, int $z) : ?Area{
		return $this->index->getAreaAt($world, $x, $y, $z);
	}

	/**
	 * @return list<Area> ordenadas por prioridad
	 */
	public function getAreasAt(Player|Position $target) : array{
		$p = $target instanceof Player ? $target->getPosition() : $target;
		return $this->index->getAreasAt($p->getWorld()->getFolderName(), $p->getFloorX(), $p->getFloorY(), $p->getFloorZ());
	}

	/**
	 * @return list<Area>
	 */
	public function getAreasAtXYZ(string $world, int $x, int $y, int $z) : array{
		return $this->index->getAreasAt($world, $x, $y, $z);
	}

	public function isInArea(Player|Position $target, ?string $areaId = null) : bool{
		$p = $target instanceof Player ? $target->getPosition() : $target;
		return $this->index->isInArea($p->getWorld()->getFolderName(), $p->getFloorX(), $p->getFloorY(), $p->getFloorZ(), $areaId);
	}

	/**
	 * Áreas que tocan ese chunk (por límites reales, no solo candidatas).
	 *
	 * @return list<Area>
	 */
	public function getAreasInChunk(string $world, int $chunkX, int $chunkZ) : array{
		$out = [];
		$x0 = $chunkX << 4;
		$z0 = $chunkZ << 4;
		foreach($this->index->candidatesForChunk($world, $chunkX, $chunkZ) as $area){
			if($area->intersectsBounds($world, $x0, PHP_INT_MIN, $z0, $x0 + 15, PHP_INT_MAX, $z0 + 15)){
				$out[] = $area;
			}
		}
		return $out;
	}

	/**
	 * Áreas que se solapan con otra (excluye a la propia).
	 *
	 * @return list<Area>
	 */
	public function getAreasIntersecting(Area $area) : array{
		$out = [];
		foreach($this->getAreasIntersectingBounds($area->getWorld(), $area->getMinX(), $area->getMinY(), $area->getMinZ(), $area->getMaxX(), $area->getMaxY(), $area->getMaxZ()) as $a){
			if($a !== $area){
				$out[] = $a;
			}
		}
		return $out;
	}

	/**
	 * Áreas que se solapan con unos límites (inclusivos, se normalizan si vienen invertidos).
	 *
	 * @return list<Area>
	 */
	public function getAreasIntersectingBounds(string $world, int $x1, int $y1, int $z1, int $x2, int $y2, int $z2) : array{
		$minX = \min($x1, $x2);
		$maxX = \max($x1, $x2);
		$minZ = \min($z1, $z2);
		$maxZ = \max($z1, $z2);
		$cx0 = $minX >> 4;
		$cx1 = $maxX >> 4;
		$cz0 = $minZ >> 4;
		$cz1 = $maxZ >> 4;
		$found = [];
		if((($cx1 - $cx0 + 1) * ($cz1 - $cz0 + 1)) <= $this->index->getLargeThreshold()){
			for($cx = $cx0; $cx <= $cx1; ++$cx){
				for($cz = $cz0; $cz <= $cz1; ++$cz){
					foreach($this->index->candidatesForChunk($world, $cx, $cz) as $a){
						if(!isset($found[$a->getSeq()]) && $a->intersectsBounds($world, $x1, $y1, $z1, $x2, $y2, $z2)){
							$found[$a->getSeq()] = $a;
						}
					}
				}
			}
		}else{
			foreach($this->areas as $a){
				if($a->intersectsBounds($world, $x1, $y1, $z1, $x2, $y2, $z2)){
					$found[$a->getSeq()] = $a;
				}
			}
		}
		$out = array_values($found);
		\usort($out, SpatialIndex::compare(...));
		return $out;
	}

	/** ¿Un área con estos límites chocaría con alguna existente? ($ignoreId permite excluir una, útil al redimensionar) */
	public function wouldOverlap(string $world, int $x1, int $y1, int $z1, int $x2, int $y2, int $z2, ?string $ignoreId = null) : bool{
		foreach($this->getAreasIntersectingBounds($world, $x1, $y1, $z1, $x2, $y2, $z2) as $a){
			if($a->getId() !== $ignoreId){
				return true;
			}
		}
		return false;
	}

	// ------------------------------------------------------------------ búsquedas por dato (O(n) salvo propiedades)

	/**
	 * @return list<Area>
	 */
	public function getAreasByOwner(Player|string $owner) : array{
		$id = $this->subjectId($owner);
		$out = [];
		foreach($this->areas as $a){
			if($a->isOwner($id)){
				$out[] = $a;
			}
		}
		return $out;
	}

	/**
	 * @return list<Area>
	 */
	public function getAreasByMember(Player|string $member) : array{
		$id = $this->subjectId($member);
		$out = [];
		foreach($this->areas as $a){
			if($a->isMember($id)){
				$out[] = $a;
			}
		}
		return $out;
	}

	/**
	 * @return list<Area> todas las áreas de un mundo (recorrido O(n))
	 */
	public function getAreasByWorld(string $world) : array{
		$out = [];
		foreach($this->areas as $a){
			if($a->getWorld() === $world){
				$out[] = $a;
			}
		}
		return $out;
	}

	/**
	 * Búsqueda INDEXADA por propiedad: O(1) para localizar la clave/valor. Con $value = null devuelve las áreas que
	 * tengan la propiedad con cualquier valor. La comparación es estricta (1 y "1" son valores distintos).
	 *
	 * @return list<Area>
	 */
	public function getAreasByProperty(string $key, mixed $value = null) : array{
		if(!isset($this->propIndex[$key])){
			return [];
		}
		if($value === null){
			$out = [];
			foreach($this->propIndex[$key] as $byId){
				foreach($byId as $a){
					$out[] = $a;
				}
			}
			return $out;
		}
		return array_values($this->propIndex[$key][serialize($value)] ?? []);
	}

	private function indexProperties(Area $area) : void{
		$snap = [];
		foreach($area->getProperties() as $k => $v){
			$vk = serialize($v);
			$this->propIndex[(string) $k][$vk][$area->getId()] = $area;
			$snap[(string) $k] = $vk;
		}
		$this->propSnapshot[$area->getId()] = $snap;
	}

	private function unindexProperties(Area $area) : void{
		$id = $area->getId();
		foreach($this->propSnapshot[$id] ?? [] as $k => $vk){
			unset($this->propIndex[$k][$vk][$id]);
			if(($this->propIndex[$k][$vk] ?? null) === []){
				unset($this->propIndex[$k][$vk]);
			}
			if(($this->propIndex[$k] ?? null) === []){
				unset($this->propIndex[$k]);
			}
		}
		unset($this->propSnapshot[$id]);
	}

	// ------------------------------------------------------------------ permisos: can / getEffectiveValue

	/**
	 * ¿Puede $subject ejecutar $permission en esa posición? Solo lectura: no modifica nada.
	 * Prioridad: bypass global -> áreas por prioridad (miembro, propietario, general, herencia del padre) -> valor por defecto.
	 *
	 * @throws UnknownPermissionException si el permiso no está registrado
	 */
	public function can(Player|string $subject, Position $pos, string $permission) : bool{
		return $this->canXYZ($subject, $pos->getWorld()->getFolderName(), $pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ(), $permission);
	}

	public function canXYZ(Player|string $subject, string $world, int $x, int $y, int $z, string $permission) : bool{
		$default = $this->permDefaults[$permission] ?? null;
		if($default === null){
			$this->assertPermissionRegistered($permission);
		}
		if(!$this->index->hasWorld($world)){
			return $default || $this->isBypassing($subject);
		}
		$areas = $this->index->getAreasAt($world, $x, $y, $z);
		if($areas === []){
			return $default || $this->isBypassing($subject);
		}
		if($this->isBypassing($subject)){
			return true;
		}
		$r = PermissionResolver::resolve($areas, $this->subjectId($subject), $subject instanceof Player ? $subject : null, $permission, $this->ownerBypass, $this->parentLookup);
		return match($r->state){
			PermissionState::ALLOW => true,
			PermissionState::DENY => false,
			PermissionState::INHERIT => $default,
		};
	}

	/**
	 * Como can(), pero devuelve el estado final y el área que decidió (null si fue el valor por defecto o el bypass).
	 */
	public function getEffectiveValue(Player|string $subject, Position $pos, string $permission) : Resolution{
		return $this->getEffectiveValueXYZ($subject, $pos->getWorld()->getFolderName(), $pos->getFloorX(), $pos->getFloorY(), $pos->getFloorZ(), $permission);
	}

	public function getEffectiveValueXYZ(Player|string $subject, string $world, int $x, int $y, int $z, string $permission) : Resolution{
		$this->assertPermissionRegistered($permission);
		$default = PermissionState::fromBool($this->permDefaults[$permission]);
		if($this->isBypassing($subject)){
			return new Resolution(PermissionState::ALLOW, null);
		}
		$areas = $this->index->hasWorld($world) ? $this->index->getAreasAt($world, $x, $y, $z) : [];
		if($areas === []){
			return new Resolution($default, null);
		}
		$r = PermissionResolver::resolve($areas, $this->subjectId($subject), $subject instanceof Player ? $subject : null, $permission, $this->ownerBypass, $this->parentLookup);
		return $r->state === PermissionState::INHERIT ? new Resolution($default, null) : $r;
	}

	private function isBypassing(Player|string $subject) : bool{
		return $this->bypass !== null && $subject instanceof Player && ($this->bypass)($subject) === true;
	}

	/** Identificador persistente del jugador: por defecto su UUID (o lo que devuelva el resolvedor configurado). */
	public function subjectId(Player|string $subject) : string{
		if(!($subject instanceof Player)){
			return $subject;
		}
		return $this->idResolver !== null ? (string) ($this->idResolver)($subject) : $subject->getUniqueId()->toString();
	}

	// ------------------------------------------------------------------ hooks

	/** @param (Closure(Throwable): void)|null $hook si la carga inicial (o un reload sin su propio onFail) falla */
	public function onLoadFail(?Closure $hook) : void{ if($hook !== null){ $this->onLoadFail = $hook; } }

	/** @param (Closure(Area): void)|null $hook Se ejecuta DESPUÉS de crear un área (no al cargar). */
	public function onAreaCreate(?Closure $hook) : void{ if($hook !== null){ $this->onAreaCreate = $hook; } }

	/** @param (Closure(Area): void)|null $hook */
	public function onAreaRemove(?Closure $hook) : void{ if($hook !== null){ $this->onAreaRemove = $hook; } }

	/** @param (Closure(Area, string): void)|null $hook Recibe el área y el campo cambiado (name, bounds, priority, owner, members, permissions, properties, parent...). */
	public function onAreaUpdate(?Closure $hook) : void{ if($hook !== null){ $this->onAreaUpdate = $hook; } }

	/** Excepciones dentro de un hook se capturan y se loguean: un hook defectuoso no rompe al servicio. */
	private function safeCall(?Closure $fn, mixed ...$args) : void{
		if($fn === null){
			return;
		}
		try{
			$fn(...$args);
		}catch(Throwable $e){
			$this->plugin->getLogger()->error("JisanAreas: error en un hook: " . $e->getMessage());
		}
	}

	// ------------------------------------------------------------------ protección y modo creación

	/**
	 * Activa los listeners de protección ya hechos (ver ProtectionListener). Sin llamar a este método la librería no
	 * registra ningún evento. Devuelve el ProtectionListener para sobrescribir manejadores con lambdas.
	 *
	 * @param list<string>|null $permissions null = todos los que tienen evento asociado
	 */
	public function enableListener(?array $permissions = null) : ProtectionListener{
		$this->protection ??= new ProtectionListener($this, $this->plugin);
		$this->protection->register($permissions);
		return $this->protection;
	}

	/**
	 * Activa el modo de creación para un jugador: el siguiente bloque que ROMPA es pos1 y el siguiente es pos2 (el evento
	 * de romper se cancela, el bloque no se destruye). Al elegir pos2 se crea el área con los datos de $data más esos
	 * límites, o se ejecuta la lambda de onCreate() si se definió.
	 *
	 * @param bool $fullHeight true = las Y se fijan al mínimo y máximo del mundo (ignora la Y de los bloques elegidos)
	 * @param AreaBuilder|null $data datos del área (id, nombre, prioridad, dueño, permisos...) sin límites
	 */
	public function enableCreationMode(Player $player, bool $fullHeight = false, ?AreaBuilder $data = null) : CreationMode{
		$this->ensureCreationListener();
		$mode = new CreationMode($this, $player, $fullHeight, $data ?? new AreaBuilder());
		$this->creationSessions[$player->getUniqueId()->toString()] = $mode;
		return $mode;
	}

	public function disableCreationMode(Player $player) : void{
		unset($this->creationSessions[$player->getUniqueId()->toString()]);
	}

	public function getCreationMode(Player $player) : ?CreationMode{
		return $this->creationSessions[$player->getUniqueId()->toString()] ?? null;
	}

	/** @internal */
	public function endCreationSession(CreationMode $mode) : void{
		$key = $mode->getPlayer()->getUniqueId()->toString();
		if(($this->creationSessions[$key] ?? null) === $mode){
			unset($this->creationSessions[$key]);
		}
	}

	private function ensureCreationListener() : void{
		if($this->creationListenerRegistered){
			return;
		}
		$this->creationListenerRegistered = true;
		$pm = Server::getInstance()->getPluginManager();
		// LOWEST: toma el golpe antes que cualquier protección y lo cancela para que el bloque no se rompa.
		$pm->registerEvent(BlockBreakEvent::class, function(BlockBreakEvent $e) : void{
			$mode = $this->creationSessions[$e->getPlayer()->getUniqueId()->toString()] ?? null;
			if($mode === null){
				return;
			}
			$e->cancel();
			$b = $e->getBlock()->getPosition();
			$mode->handleBreak(new Location($b->x, $b->y, $b->z, $b->getWorld(), 0.0, 0.0));
		}, EventPriority::LOWEST, $this->plugin, false);
		$pm->registerEvent(PlayerQuitEvent::class, function(PlayerQuitEvent $e) : void{
			unset($this->creationSessions[$e->getPlayer()->getUniqueId()->toString()]);
		}, EventPriority::MONITOR, $this->plugin);
	}

	// ------------------------------------------------------------------ persistencia

	private function touch() : void{
		$this->lastChange = microtime(true);
		$this->firstDirty ??= $this->lastChange;
	}

	private function markDirty(Area $area) : void{
		$id = $area->getId();
		$this->dirty[$id] = $area;
		unset($this->removed[$id]);
		$this->touch();
	}

	/** Tarea única del servicio (cada 20 ticks): guarda un lote si pasó el tiempo de espera desde el último cambio. */
	private function tick() : void{
		if($this->closed || !$this->ready || $this->inFlight > 0 || ($this->dirty === [] && $this->removed === [])){
			return;
		}
		$now = microtime(true);
		$quiet = ($now - $this->lastChange) >= $this->saveDebounce;
		$tooOld = $this->firstDirty !== null && ($now - $this->firstDirty) >= $this->saveDebounce * 6;
		if($quiet || $tooOld){
			$this->dispatch(false, null, null);
		}
	}

	/**
	 * Guarda lo pendiente SIN esperar (con base de datos termina más tarde).
	 *
	 * @param (Closure(): void)|null            $onSuccess cuando TODO lo pendiente quedó escrito
	 * @param (Closure(Throwable): void)|null   $onFail    si la escritura falla (los cambios se reintentan solos)
	 */
	public function saveAsync(?Closure $onSuccess = null, ?Closure $onFail = null) : void{
		if($this->dirty === [] && $this->removed === []){
			$this->safeCall($onSuccess);
			return;
		}
		$this->dispatch(true, $onSuccess, $onFail);
	}

	/**
	 * Guarda todo lo pendiente y ESPERA a que termine (bloquea el hilo con base de datos). Para uso manual o al apagar;
	 * no lo llames en el camino caliente.
	 */
	public function save() : void{
		if($this->dirty !== [] || $this->removed !== []){
			$this->dispatch(true, null, null);
		}
		$this->storage->flush();
	}

	/** Igual que save(); es lo que se ejecuta al desactivar el plugin dueño. */
	public function flush() : void{
		$this->save();
	}

	/**
	 * @param (Closure(): void)|null          $onSuccess
	 * @param (Closure(Throwable): void)|null $onError
	 */
	private function dispatch(bool $all, ?Closure $onSuccess, ?Closure $onFail) : void{
		if($this->loadFailed){
			return;
		}
		$unlimited = $all || !$this->storage->isAsync();
		$budget = $unlimited ? PHP_INT_MAX : $this->batchSize;
		$removedIds = [];
		$dirty = [];
		foreach(array_keys($this->removed) as $id){
			if($budget <= 0){
				break;
			}
			$removedIds[] = (string) $id;
			unset($this->removed[$id]);
			--$budget;
		}
		foreach($this->dirty as $id => $area){
			if($budget <= 0){
				break;
			}
			$dirty[(string) $id] = $area;
			unset($this->dirty[$id]);
			--$budget;
		}
		$this->firstDirty = ($this->dirty !== [] || $this->removed !== []) ? microtime(true) : null;
		if($dirty === [] && $removedIds === []){
			$this->safeCall($onSuccess);
			return;
		}
		++$this->inFlight;
		$this->storage->save($dirty, $removedIds, $this->areas, function() use ($onSuccess) : void{
			--$this->inFlight;
			$this->safeCall($onSuccess);
		}, function(Throwable $e) use ($dirty, $removedIds, $onFail) : void{
			--$this->inFlight;
			$this->plugin->getLogger()->error("JisanAreas: error guardando áreas (se reintentará): " . $e->getMessage());
			foreach($dirty as $id => $area){
				if(($this->areas[$id] ?? null) === $area){
					$this->markDirty($area);
				}
			}
			foreach($removedIds as $id){
				if(!isset($this->areas[$id])){
					$this->removed[$id] = true;
				}
			}
			$this->touch();
			$this->safeCall($onFail, $e);
		});
	}

	/**
	 * @return array{chunkEntries: int, indexedAreas: int, largeAreas: int, cacheEntries: int}
	 */
	public function getIndexStats() : array{
		return $this->index->getStats();
	}
}
