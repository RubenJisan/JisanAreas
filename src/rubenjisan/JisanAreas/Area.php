<?php

declare(strict_types=1);

namespace rubenjisan\JisanAreas;

use Closure;
use InvalidArgumentException;
use pocketmine\player\Player;
use pocketmine\world\Position;
use rubenjisan\JisanAreas\Exception\InvalidAreaException;
use rubenjisan\JisanAreas\Exception\InvalidPropertyException;
use rubenjisan\JisanAreas\Exception\UnknownPermissionException;
use function array_key_exists;
use function count;
use function floor;
use function is_array;
use function is_bool;
use function is_float;
use function is_int;
use function is_numeric;
use function is_string;
use function max;
use function min;
use function preg_match;
use function time;
use const PHP_INT_MAX;
use const PHP_INT_MIN;

/**
 * Una región 3D de un mundo, con propietario, miembros, permisos, propiedades y prioridad.
 *
 * Los límites son enteros de bloque e INCLUSIVOS. Un Area se muta directamente: si ya está registrada
 * en un AreaService, cada cambio avisa al servicio (reindexa y marca el área como "sucia" para guardar).
 *
 * REGLA DE ARGUMENTOS VACÍOS: un setter que recibe null o "" no hace nada y conserva el valor anterior.
 * 0, 0.0, false y [] son valores válidos. Un valor presente pero inválido lanza InvalidArgumentException.
 * Para quitar un valor existen métodos explícitos (clearOwner, removeMember, removePermission, ...).
 */
final class Area{

	/**
	 * Altura que se asume para un área con ignoreY SOLO al calcular el volumen (desempate y getVolume()).
	 * No afecta a la contención, que ignora el eje Y por completo.
	 */
	public const IGNORE_Y_HEIGHT = 1024;

	private string $id;
	private ?string $name = null;
	private string $world;
	private int $minX = 0;
	private int $minY = 0;
	private int $minZ = 0;
	private int $maxX = 0;
	private int $maxY = 0;
	private int $maxZ = 0;
	private bool $ignoreY;
	private bool $worldWide;
	private int $priority = 0;
	private ?string $owner = null;
	private ?string $parent = null;
	private int $createdAt;
	/** Orden de inserción en el servicio (desempate final). */
	private int $seq = 0;
	private ?AreaChangeListener $listener = null;

	/** @var array<string, array<string, bool>> idJugador => [permiso => bool] */
	private array $members = [];
	/** @var array<string, bool> */
	private array $permissions = [];
	/** @var array<string, mixed> */
	private array $properties = [];
	/** @var array<string, Closure> */
	private array $conditions = [];

	/**
	 * Normalmente se crea con Area::builder(). Si los límites vienen invertidos se normalizan.
	 *
	 * @param bool $ignoreY el área cubre todo el alto (se ignoran $y1 y $y2)
	 * @param bool $worldWide cubre TODO el mundo (se ignoran los límites). Nunca se indexa por chunk.
	 */
	public function __construct(string $id, string $world, int $x1 = 0, int $y1 = 0, int $z1 = 0, int $x2 = 0, int $y2 = 0, int $z2 = 0, bool $ignoreY = false, bool $worldWide = false, ?int $createdAt = null){
		if($id === ""){
			throw new InvalidAreaException("El id del área no puede estar vacío");
		}
		if($world === ""){
			throw new InvalidAreaException("El área '$id' necesita un mundo");
		}
		$this->id = $id;
		$this->world = $world;
		$this->ignoreY = $ignoreY;
		$this->worldWide = $worldWide;
		$this->createdAt = $createdAt ?? time();
		$this->applyBounds($x1, $y1, $z1, $x2, $y2, $z2);
	}

	public static function builder() : AreaBuilder{
		return new AreaBuilder();
	}

	private function applyBounds(int $x1, int $y1, int $z1, int $x2, int $y2, int $z2) : void{
		if($this->worldWide){
			$this->minX = $this->minY = $this->minZ = PHP_INT_MIN;
			$this->maxX = $this->maxY = $this->maxZ = PHP_INT_MAX;
			return;
		}
		$this->minX = min($x1, $x2);
		$this->maxX = max($x1, $x2);
		$this->minZ = min($z1, $z2);
		$this->maxZ = max($z1, $z2);
		if($this->ignoreY){
			$this->minY = PHP_INT_MIN;
			$this->maxY = PHP_INT_MAX;
		}else{
			$this->minY = min($y1, $y2);
			$this->maxY = max($y1, $y2);
		}
	}

	// ------------------------------------------------------------------ lectura

	public function getId() : string{ return $this->id; }

	public function getName() : ?string{ return $this->name; }

	public function getWorld() : string{ return $this->world; }

	public function getMinX() : int{ return $this->minX; }

	public function getMinY() : int{ return $this->minY; }

	public function getMinZ() : int{ return $this->minZ; }

	public function getMaxX() : int{ return $this->maxX; }

	public function getMaxY() : int{ return $this->maxY; }

	public function getMaxZ() : int{ return $this->maxZ; }

	/** @return array{int, int, int} [x, y, z] mínimos (con ignoreY, Y es PHP_INT_MIN). */
	public function getMin() : array{ return [$this->minX, $this->minY, $this->minZ]; }

	/** @return array{int, int, int} [x, y, z] máximos (con ignoreY, Y es PHP_INT_MAX). */
	public function getMax() : array{ return [$this->maxX, $this->maxY, $this->maxZ]; }

	public function isIgnoreY() : bool{ return $this->ignoreY; }

	/** Área de mundo completo (sin límites). */
	public function isWorldWide() : bool{ return $this->worldWide; }

	public function getPriority() : int{ return $this->priority; }

	public function getOwner() : ?string{ return $this->owner; }

	public function isOwner(string $playerId) : bool{ return $this->owner !== null && $this->owner === $playerId; }

	/** Id del área padre (herencia explícita) o null. */
	public function getParent() : ?string{ return $this->parent; }

	public function getCreatedAt() : int{ return $this->createdAt; }

	/** @internal Orden de inserción asignado por el servicio. */
	public function getSeq() : int{ return $this->seq; }

	public function isMember(string $playerId) : bool{ return isset($this->members[$playerId]); }

	/** @return array<string, array<string, bool>> idJugador => [permiso => bool] */
	public function getMembers() : array{ return $this->members; }

	/** Permiso general del área: ALLOW, DENY o INHERIT (no definido). */
	public function getPermission(string $permission) : PermissionState{
		return isset($this->permissions[$permission]) ? PermissionState::fromBool($this->permissions[$permission]) : PermissionState::INHERIT;
	}

	/** @return array<string, bool> */
	public function getPermissions() : array{ return $this->permissions; }

	/** Permiso propio de un miembro: ALLOW, DENY o INHERIT (sin entrada explícita o no es miembro). */
	public function getMemberPermission(string $playerId, string $permission) : PermissionState{
		$m = $this->members[$playerId][$permission] ?? null;
		return $m === null ? PermissionState::INHERIT : PermissionState::fromBool($m);
	}

	public function getProperty(string $key, mixed $default = null) : mixed{
		return array_key_exists($key, $this->properties) ? $this->properties[$key] : $default;
	}

	public function hasProperty(string $key) : bool{ return array_key_exists($key, $this->properties); }

	/** @return array<string, mixed> */
	public function getProperties() : array{ return $this->properties; }

	/** Condición (lambda) asociada a un permiso o null. Ver setPermissionCondition(). */
	public function getPermissionCondition(string $permission) : ?Closure{ return $this->conditions[$permission] ?? null; }

	public function hasPermissionCondition(string $permission) : bool{ return isset($this->conditions[$permission]); }

	/** @return list<string> permisos que tienen una condición asociada */
	public function getConditionPermissions() : array{ return \array_keys($this->conditions); }

	/**
	 * Contención exacta sin asignaciones. Es la prueba que usa el índice espacial.
	 * Con ignoreY el eje Y siempre pasa (los límites Y son PHP_INT_MIN/MAX); con worldWide solo se compara el mundo.
	 * Complejidad: O(1).
	 */
	public function containsXYZ(string $world, int $x, int $y, int $z) : bool{
		return $world === $this->world
			&& $x >= $this->minX && $x <= $this->maxX
			&& $z >= $this->minZ && $z <= $this->maxZ
			&& $y >= $this->minY && $y <= $this->maxY;
	}

	/**
	 * @param Player|Position $target Un Player usa su posición actual y su mundo (Location es una Position).
	 * Las coordenadas se convierten a entero con floor().
	 */
	public function contains(Player|Position $target) : bool{
		$pos = $target instanceof Player ? $target->getPosition() : $target;
		return $this->containsXYZ($pos->getWorld()->getFolderName(), (int) floor($pos->x), (int) floor($pos->y), (int) floor($pos->z));
	}

	/** ¿Se solapan los volúmenes de ambas áreas (mismo mundo)? */
	public function intersects(Area $other) : bool{
		return $this->intersectsBounds($other->world, $other->minX, $other->minY, $other->minZ, $other->maxX, $other->maxY, $other->maxZ);
	}

	/** ¿Se solapa con estos límites? Si vienen invertidos se normalizan. */
	public function intersectsBounds(string $world, int $x1, int $y1, int $z1, int $x2, int $y2, int $z2) : bool{
		if($world !== $this->world){
			return false;
		}
		return min($x1, $x2) <= $this->maxX && max($x1, $x2) >= $this->minX
			&& min($z1, $z2) <= $this->maxZ && max($z1, $z2) >= $this->minZ
			&& min($y1, $y2) <= $this->maxY && max($y1, $y2) >= $this->minY;
	}

	/**
	 * Volumen en bloques. Un área ignoreY usa IGNORE_Y_HEIGHT como alto; un área de mundo completo devuelve PHP_INT_MAX.
	 * Puede devolver float si el entero se desborda (solo importa para comparar).
	 */
	public function getVolume() : int|float{
		if($this->worldWide){
			return PHP_INT_MAX;
		}
		$h = $this->ignoreY ? self::IGNORE_Y_HEIGHT : ($this->maxY - $this->minY + 1);
		return ($this->maxX - $this->minX + 1) * ($this->maxZ - $this->minZ + 1) * $h;
	}

	/** Cantidad de chunks (columnas 16x16) que toca el área. Un área de mundo completo devuelve PHP_INT_MAX. */
	public function getChunkCount() : int|float{
		if($this->worldWide){
			return PHP_INT_MAX;
		}
		return (($this->maxX >> 4) - ($this->minX >> 4) + 1) * (($this->maxZ >> 4) - ($this->minZ >> 4) + 1);
	}

	// ------------------------------------------------------------------ mutación

	public function setName(?string $name) : self{
		if($name === null || $name === ""){
			return $this;
		}
		$this->name = $name;
		$this->changed("name");
		return $this;
	}

	public function clearName() : self{
		if($this->name !== null){
			$this->name = null;
			$this->changed("name");
		}
		return $this;
	}

	public function setWorld(?string $world) : self{
		if($world === null || $world === ""){
			return $this;
		}
		$this->world = $world;
		$this->changed("world");
		return $this;
	}

	/**
	 * Redefine los límites (se normalizan si vienen invertidos). Con ignoreY o worldWide los valores Y / todos se ignoran.
	 */
	public function setBounds(int $x1, int $y1, int $z1, int $x2, int $y2, int $z2) : self{
		$this->applyBounds($x1, $y1, $z1, $x2, $y2, $z2);
		$this->changed("bounds");
		return $this;
	}

	/**
	 * @param int|string|null $priority mayor número = mayor prioridad; puede ser negativa.
	 * @throws InvalidArgumentException si es un string no numérico.
	 */
	public function setPriority(int|string|null $priority) : self{
		if($priority === null || $priority === ""){
			return $this;
		}
		if(is_string($priority)){
			if(!is_numeric($priority) || (string) (int) $priority !== \trim($priority, " +")){
				throw new InvalidArgumentException("La prioridad debe ser un entero, se recibió '$priority'");
			}
			$priority = (int) $priority;
		}
		$this->priority = $priority;
		$this->changed("priority");
		return $this;
	}

	/** Identificador del propietario (UUID del jugador, ver README). */
	public function setOwner(?string $owner) : self{
		if($owner === null || $owner === ""){
			return $this;
		}
		$this->owner = $owner;
		$this->changed("owner");
		return $this;
	}

	public function clearOwner() : self{
		if($this->owner !== null){
			$this->owner = null;
			$this->changed("owner");
		}
		return $this;
	}

	/**
	 * Agrega un miembro (o reemplaza sus permisos si ya existía).
	 *
	 * @param array<string, bool|PermissionState> $permissions permiso => estado propio; INHERIT equivale a no definirlo.
	 */
	public function addMember(?string $playerId, array $permissions = []) : self{
		if($playerId === null || $playerId === ""){
			return $this;
		}
		$clean = [];
		foreach($permissions as $perm => $state){
			$perm = (string) $perm;
			$this->assertPermissionId($perm);
			$bool = self::stateToBool($state);
			if($bool !== null){
				$clean[$perm] = $bool;
			}
		}
		$this->members[$playerId] = $clean;
		$this->changed("members");
		return $this;
	}

	public function removeMember(string $playerId) : self{
		if(isset($this->members[$playerId])){
			unset($this->members[$playerId]);
			$this->changed("members");
		}
		return $this;
	}

	/**
	 * Define un permiso propio de un miembro (lo agrega como miembro si no lo era).
	 * Con INHERIT se quita la entrada explícita.
	 */
	public function setMemberPermission(?string $playerId, ?string $permission, bool|PermissionState|null $state) : self{
		if($playerId === null || $playerId === "" || $permission === null || $permission === "" || $state === null){
			return $this;
		}
		$this->assertPermissionId($permission);
		$bool = self::stateToBool($state);
		$this->members[$playerId] ??= [];
		if($bool === null){
			unset($this->members[$playerId][$permission]);
		}else{
			$this->members[$playerId][$permission] = $bool;
		}
		$this->changed("members");
		return $this;
	}

	/**
	 * Define un permiso general del área. INHERIT quita la definición. null/"" no hacen nada.
	 */
	public function setPermission(?string $permission, bool|PermissionState|null $state) : self{
		if($permission === null || $permission === "" || $state === null){
			return $this;
		}
		$this->assertPermissionId($permission);
		$bool = self::stateToBool($state);
		if($bool === null){
			unset($this->permissions[$permission]);
		}else{
			$this->permissions[$permission] = $bool;
		}
		$this->changed("permissions");
		return $this;
	}

	public function removePermission(string $permission) : self{
		if(isset($this->permissions[$permission])){
			unset($this->permissions[$permission]);
			$this->changed("permissions");
		}
		return $this;
	}

	/**
	 * Propiedad libre del plugin dueño (la librería no la interpreta). Valores serializables: string, int, float, bool
	 * y arrays de esos. null/"" como clave o null como valor no hacen nada.
	 *
	 * @throws InvalidPropertyException si el valor no es serializable.
	 */
	public function setProperty(?string $key, mixed $value) : self{
		if($key === null || $key === "" || $value === null){
			return $this;
		}
		self::assertSerializable($value, $key);
		$this->properties[$key] = $value;
		$this->changed("properties");
		return $this;
	}

	public function removeProperty(string $key) : self{
		if(array_key_exists($key, $this->properties)){
			unset($this->properties[$key]);
			$this->changed("properties");
		}
		return $this;
	}

	/**
	 * Define el área padre (herencia explícita): cuando esta área no define un permiso (INHERIT), se consulta
	 * primero su padre (y el padre del padre) antes de pasar al área de menor prioridad. Ver README.
	 * El servicio valida que el padre exista y que no haya ciclos.
	 */
	public function setParent(?string $parentId) : self{
		if($parentId === null || $parentId === ""){
			return $this;
		}
		if($parentId === $this->id){
			throw new InvalidAreaException("El área '{$this->id}' no puede ser su propio padre");
		}
		$this->listener?->assertParentValid($this, $parentId);
		$this->parent = $parentId;
		$this->changed("parent");
		return $this;
	}

	public function clearParent() : self{
		if($this->parent !== null){
			$this->parent = null;
			$this->changed("parent");
		}
		return $this;
	}

	/**
	 * Condición opcional para las reglas EXPLÍCITAS de este permiso en esta área (entrada de miembro y permiso general).
	 * Si la lambda devuelve false, esas reglas se saltan (cuenta como INHERIT). El bypass del propietario no se ve afectado.
	 *
	 * Firma: fn(?Player $player, string $subjectId, Area $area, string $permission): bool
	 * ($player es null si se consultó con un id de jugador en vez de un Player).
	 *
	 * Las lambdas NO se persisten (no son serializables): hay que volver a asignarlas al cargar las áreas.
	 */
	public function setPermissionCondition(?string $permission, ?Closure $condition) : self{
		if($permission === null || $permission === "" || $condition === null){
			return $this;
		}
		$this->assertPermissionId($permission);
		$this->conditions[$permission] = $condition;
		return $this;
	}

	public function removePermissionCondition(string $permission) : self{
		unset($this->conditions[$permission]);
		return $this;
	}

	// ------------------------------------------------------------------ interno

	/** @internal */
	public function attach(AreaChangeListener $listener, int $seq) : void{
		$this->listener = $listener;
		$this->seq = $seq;
	}

	/** @internal */
	public function detach() : void{
		$this->listener = null;
		$this->seq = 0;
	}

	/** @internal Usado por el servicio al borrar un padre. No notifica. */
	public function forgetParent() : void{
		$this->parent = null;
	}

	/** @internal Usado al cargar desde almacenamiento (sin notificar ni validar contra el servicio). */
	public function loadParent(?string $parentId) : void{
		$this->parent = ($parentId === "" ? null : $parentId);
	}

	private function changed(string $field) : void{
		$this->listener?->onAreaChanged($this, $field);
	}

	private function assertPermissionId(string $permission) : void{
		if(preg_match(AreaPermission::FORMAT, $permission) !== 1){
			throw new UnknownPermissionException("Id de permiso inválido '$permission' (usa minúsculas, dígitos, _ y puntos)");
		}
		$this->listener?->assertPermissionRegistered($permission);
	}

	private static function stateToBool(bool|PermissionState $state) : ?bool{
		return $state instanceof PermissionState ? $state->toBool() : $state;
	}

	/**
	 * @throws InvalidPropertyException
	 */
	public static function assertSerializable(mixed $value, string $path = "valor") : void{
		if(is_string($value) || is_int($value) || is_float($value) || is_bool($value)){
			return;
		}
		if(is_array($value)){
			foreach($value as $k => $v){
				if(!is_string($k) && !is_int($k)){
					throw new InvalidPropertyException("La propiedad '$path' tiene una clave inválida");
				}
				self::assertSerializable($v, $path . "." . $k);
			}
			return;
		}
		$type = \get_debug_type($value);
		throw new InvalidPropertyException("La propiedad '$path' no es serializable (tipo $type). Solo string, int, float, bool y arrays de esos.");
	}
}
