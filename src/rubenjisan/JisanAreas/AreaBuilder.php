<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas;

use Closure;
use InvalidArgumentException;
use pocketmine\entity\Location;
use rubenjisan\JisanAreas\Exception\AreaException;
use rubenjisan\JisanAreas\Exception\InvalidAreaException;
use function bin2hex;
use function floor;
use function random_bytes;

/**
 * Builder fluido de Area. Aplica la regla de argumentos vacíos: null o "" no ejecutan nada y se conserva el valor anterior;
 * 0, 0.0, false y [] son válidos.
 *
 * Los límites se definen con DOS Location (pos1 y pos2 en cualquier orden): la librería calcula min y max de cada eje
 * y toma el mundo de las Location. También se aceptan seis enteros con setBounds() (más setWorld()).
 */
final class AreaBuilder{

	/** Prefijo de los ids generados automáticamente (ver setId()). */
	public const AUTO_ID_PREFIX = "area_";

	private ?string $id = null;
	private ?string $name = null;
	private ?string $world = null;
	/** @var array{string, int, int, int}|null [mundo, x, y, z] */
	private ?array $pos1 = null;
	/** @var array{string, int, int, int}|null */
	private ?array $pos2 = null;
	/** @var array{int, int, int, int, int, int}|null */
	private ?array $bounds = null;
	private bool $ignoreY = false;
	private bool $worldWide = false;
	private bool $denyOverlap = false;
	private int $priority = 0;
	private ?string $owner = null;
	private ?string $parent = null;
	/** @var array<string, array<string, bool>> */
	private array $members = [];
	/** @var array<string, bool|PermissionState> */
	private array $permissions = [];
	/** @var array<string, mixed> */
	private array $properties = [];
	/** @var array<string, Closure> */
	private array $conditions = [];

	/**
	 * Id del área. OPCIONAL: si no se define (o se pasa null / ""), al construir el área se genera uno automáticamente con el
	 * formato "area_" + 16 caracteres hexadecimales aleatorios (ej: "area_9f3a1c7be2d04a68"). El id generado se obtiene del
	 * Area devuelta (getId()), del $onSuccess de register() o del $onSuccess del modo creación.
	 */
	public function setId(?string $id) : self{
		if($id !== null && $id !== ""){
			$this->id = $id;
		}
		return $this;
	}

	public function setName(?string $name) : self{
		if($name !== null && $name !== ""){
			$this->name = $name;
		}
		return $this;
	}

	/** Mundo (nombre de carpeta). Solo hace falta con setBounds() o setWorldWide(); con Location se toma de ellas. */
	public function setWorld(?string $world) : self{
		if($world !== null && $world !== ""){
			$this->world = $world;
		}
		return $this;
	}

	/** Define pos1 y pos2 a la vez (cualquier orden, floor de cada coordenada, ambas inclusivas). */
	public function setPositions(Location $pos1, Location $pos2) : self{
		return $this->setPos1($pos1)->setPos2($pos2);
	}

	public function setPos1(Location $pos) : self{
		$this->pos1 = self::fromLocation($pos);
		return $this;
	}

	public function setPos2(Location $pos) : self{
		$this->pos2 = self::fromLocation($pos);
		return $this;
	}

	/** Alternativa con enteros (se normalizan si vienen invertidos). Requiere setWorld(). */
	public function setBounds(int $x1, int $y1, int $z1, int $x2, int $y2, int $z2) : self{
		$this->bounds = [$x1, $y1, $z1, $x2, $y2, $z2];
		return $this;
	}

	/** El área cubre todo el alto del mundo (se ignoran las Y). */
	public function setIgnoreY(?bool $ignoreY) : self{
		if($ignoreY !== null){
			$this->ignoreY = $ignoreY;
		}
		return $this;
	}

	/** Área de mundo completo: sin límites, no se indexa por chunk. Requiere setWorld() (o una Location). */
	public function setWorldWide(?bool $worldWide) : self{
		if($worldWide !== null){
			$this->worldWide = $worldWide;
		}
		return $this;
	}

	/**
	 * Área CUADRADA de radio $radius centrada en $center: cubre de (x - N) a (x + N) y de (z - N) a (z + N), es decir
	 * 2N+1 bloques de lado (el bloque del centro incluido; floor de las coordenadas del Location). N = 0 es una sola columna.
	 * Toma el mundo del Location y reemplaza cualquier pos1/pos2/límites definidos antes.
	 *
	 * @param int|null $verticalRadius null (por defecto) = todo el alto (equivale a setIgnoreY(true)); un entero N crea un
	 *                                 cubo: de (y - N) a (y + N)
	 * @throws InvalidArgumentException si algún radio es negativo
	 */
	public function setSquare(?Location $center, ?int $radius, ?int $verticalRadius = null) : self{
		if($center === null || $radius === null){
			return $this;
		}
		if($radius < 0 || ($verticalRadius !== null && $verticalRadius < 0)){
			throw new InvalidArgumentException("El radio no puede ser negativo (radio=$radius, vertical=" . ($verticalRadius ?? "todo el alto") . ")");
		}
		[$world, $x, $y, $z] = self::fromLocation($center);
		$this->pos1 = $this->pos2 = null;
		$this->world = $world;
		$this->ignoreY = $verticalRadius === null;
		$this->bounds = [$x - $radius, $verticalRadius === null ? 0 : $y - $verticalRadius, $z - $radius, $x + $radius, $verticalRadius === null ? 0 : $y + $verticalRadius, $z + $radius];
		return $this;
	}

	/**
	 * Si es true, al registrar el área se rechaza cuando se solapa con otra ya existente (ver AreaService::addArea()).
	 * Por defecto false. null no hace nada.
	 */
	public function setDenyOverlap(?bool $denyOverlap) : self{
		if($denyOverlap !== null){
			$this->denyOverlap = $denyOverlap;
		}
		return $this;
	}

	public function isDenyOverlap() : bool{ return $this->denyOverlap; }

	/**
	 * @throws InvalidArgumentException si es un string no numérico
	 */
	public function setPriority(int|string|null $priority) : self{
		if($priority === null || $priority === ""){
			return $this;
		}
		// Se valida igual que Area::setPriority().
		$probe = new Area("probe", "probe");
		$probe->setPriority($priority);
		$this->priority = $probe->getPriority();
		return $this;
	}

	public function setOwner(?string $owner) : self{
		if($owner !== null && $owner !== ""){
			$this->owner = $owner;
		}
		return $this;
	}

	public function setParent(?string $parentId) : self{
		if($parentId !== null && $parentId !== ""){
			$this->parent = $parentId;
		}
		return $this;
	}

	/**
	 * @param array<string, bool|PermissionState> $permissions permiso => estado propio
	 */
	public function addMember(?string $playerId, array $permissions = []) : self{
		if($playerId === null || $playerId === ""){
			return $this;
		}
		$probe = new Area("probe", "probe");
		$probe->addMember($playerId, $permissions);
		$this->members[$playerId] = $probe->getMembers()[$playerId];
		return $this;
	}

	public function setPermission(?string $permission, bool|PermissionState|null $state) : self{
		if($permission !== null && $permission !== "" && $state !== null){
			$this->permissions[$permission] = $state;
		}
		return $this;
	}

	public function setProperty(?string $key, mixed $value) : self{
		if($key !== null && $key !== "" && $value !== null){
			Area::assertSerializable($value, $key);
			$this->properties[$key] = $value;
		}
		return $this;
	}

	/** @param array<string, mixed> $properties */
	public function setProperties(array $properties) : self{
		foreach($properties as $k => $v){
			$this->setProperty((string) $k, $v);
		}
		return $this;
	}

	/** Ver Area::setPermissionCondition(). */
	public function setPermissionCondition(?string $permission, ?Closure $condition) : self{
		if($permission !== null && $permission !== "" && $condition !== null){
			$this->conditions[$permission] = $condition;
		}
		return $this;
	}

	/**
	 * Valida y construye el Area. NO la registra en ningún servicio.
	 *
	 * Si no se definió id (setId), se genera uno automático. Con $service se garantiza además que no coincida con ningún
	 * área ya cargada en ese servicio; sin $service (build() a secas) se confía en que el id aleatorio de 64 bits no
	 * colisiona (si aun así se registra uno repetido, AreaService::addArea() lo rechaza con DuplicateAreaException).
	 * Cada llamada a build() sin id genera un id NUEVO.
	 *
	 * @param AreaService|null $service servicio contra el que comprobar la unicidad del id generado (register() lo pasa solo)
	 * @throws InvalidAreaException si falta el mundo o los límites, o si las Location son de mundos distintos.
	 */
	public function build(?AreaService $service = null) : Area{
		// Solo para mensajes de error: el id automático se genera al final, cuando ya se sabe que el área es válida.
		$label = $this->id ?? "(id automático)";
		$world = $this->world;
		$b = [0, 0, 0, 0, 0, 0];

		if($this->pos1 !== null || $this->pos2 !== null){
			if($this->pos1 === null || $this->pos2 === null){
				throw new InvalidAreaException("Área '$label': faltan pos1 o pos2");
			}
			if($this->pos1[0] !== $this->pos2[0]){
				throw new InvalidArgumentException("Área '$label': pos1 y pos2 están en mundos distintos ({$this->pos1[0]} / {$this->pos2[0]})");
			}
			$world = $this->pos1[0];
			$b = [$this->pos1[1], $this->pos1[2], $this->pos1[3], $this->pos2[1], $this->pos2[2], $this->pos2[3]];
		}elseif($this->bounds !== null){
			$b = $this->bounds;
		}elseif(!$this->worldWide){
			throw new InvalidAreaException("Área '$label': faltan los límites (setPositions o setBounds)");
		}
		if($world === null){
			throw new InvalidAreaException("Área '$label': falta el mundo (setWorld o Location)");
		}

		$id = $this->id ?? self::generateId($service);
		$area = new Area($id, $world, $b[0], $b[1], $b[2], $b[3], $b[4], $b[5], $this->ignoreY, $this->worldWide);
		if($this->name !== null){
			$area->setName($this->name);
		}
		$area->setPriority($this->priority);
		if($this->owner !== null){
			$area->setOwner($this->owner);
		}
		if($this->parent !== null){
			$area->setParent($this->parent);
		}
		foreach($this->members as $pid => $perms){
			$area->addMember((string) $pid, $perms);
		}
		foreach($this->permissions as $perm => $state){
			$area->setPermission($perm, $state);
		}
		foreach($this->properties as $k => $v){
			$area->setProperty($k, $v);
		}
		foreach($this->conditions as $perm => $cond){
			$area->setPermissionCondition($perm, $cond);
		}
		return $area;
	}

	/**
	 * Construye el área y la agrega al servicio, respetando setDenyOverlap().
	 *
	 * Sin $onFail, cualquier fallo lanza una AreaException (con denyOverlap: AreaOverlapException) y no se guarda nada.
	 * Con $onFail no se lanza: se llama $onFail(AreaException $motivo, Area $area) y se devuelve null.
	 * Con éxito se llama $onSuccess(Area $area) y se devuelve el área.
	 *
	 * @param (Closure(Area): void)|null                $onSuccess
	 * @param (Closure(AreaException, Area): void)|null $onFail
	 * @throws AreaException
	 */
	public function register(AreaService $service, ?Closure $onSuccess = null, ?Closure $onFail = null) : ?Area{
		$area = $this->build($service);
		return $service->addArea($area, $this->denyOverlap, $onSuccess, $onFail) ? $area : null;
	}

	/**
	 * Id automático: "area_" + 16 hex aleatorios (random_bytes, 64 bits). Con $service se repite hasta que no exista ya en
	 * memoria; el azar de 64 bits cubre además lo que aún no se cargó desde una base de datos asíncrona.
	 */
	private static function generateId(?AreaService $service) : string{
		do{
			$id = self::AUTO_ID_PREFIX . bin2hex(random_bytes(8));
		}while($service !== null && $service->hasArea($id));
		return $id;
	}

	/**
	 * @return array{string, int, int, int}
	 */
	private static function fromLocation(Location $loc) : array{
		return [$loc->getWorld()->getFolderName(), (int) floor($loc->x), (int) floor($loc->y), (int) floor($loc->z)];
	}
}
